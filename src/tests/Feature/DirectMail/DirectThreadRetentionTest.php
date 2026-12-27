<?php

namespace Tests\Feature\DirectMail;

use App\Jobs\SendEmailJob;
use App\Models\ContactList;
use App\Models\DirectThread;
use App\Models\DirectThreadMessage;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Mail\DirectMail\DirectMailService;
use App\Services\Mail\MailProviderService;
use App\Services\PlaceholderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\RecordsSentMail;
use Tests\TestCase;

class DirectThreadRetentionTest extends TestCase
{
    use RecordsSentMail;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->recordSentMail();

        $this->user = User::factory()->create();
        Mailbox::create([
            'user_id' => $this->user->id,
            'name' => 'Sales',
            'provider' => 'smtp',
            'from_email' => 'sales@firma.pl',
            'from_name' => 'Firma',
            'is_default' => true,
            'is_active' => true,
            'allowed_types' => ['broadcast', 'autoresponder', 'system'],
            'credentials' => ['host' => 'localhost', 'port' => 1025],
        ]);
    }

    private function subscriber(string $email): Subscriber
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $this->user->id, 'email' => $email]);
        $list = ContactList::factory()->create(['user_id' => $this->user->id]);
        $subscriber->contactLists()->attach($list->id, ['status' => 'active']);

        return $subscriber;
    }

    /**
     * A mail sent to the person and delivered, as the queue worker would.
     */
    private function sentMailTo(Subscriber $subscriber): DirectThreadMessage
    {
        $sent = app(DirectMailService::class)->send($subscriber, 'Offer', 'Hello');
        $entry = $sent->message->queueEntries()->firstOrFail();

        (new SendEmailJob($sent->message->fresh(), $subscriber, null, $entry->id))
            ->handle(app(MailProviderService::class), app(PlaceholderService::class));

        return $sent->fresh();
    }

    public function test_deleting_a_person_removes_the_threads_and_the_sent_messages(): void
    {
        $s = $this->subscriber('anna@example.com');
        $tm = $this->sentMailTo($s);
        $id = $tm->message_id;
        $this->assertNotNull(Message::find($id));

        $s->delete();

        $this->assertSame(0, DirectThread::count());
        $this->assertSame(0, DirectThreadMessage::count());
        $this->assertNull(Message::withTrashed()->find($id));
    }

    public function test_erasing_a_person_removes_the_threads(): void
    {
        $s = $this->subscriber('anna@example.com');
        $id = $this->sentMailTo($s)->message_id;
        // A message already deleted in the panel still holds the text
        Message::findOrFail($id)->delete();

        $s->forceDelete();

        $this->assertSame(0, DirectThreadMessage::count());
        $this->assertSame(0, DirectThread::count());
        $this->assertNull(Message::withTrashed()->find($id));
    }

    public function test_prune_removes_threads_silent_for_12_months_and_keeps_newer(): void
    {
        $this->travelTo(now()->subMonths(12)->subDay());
        $a = $this->sentMailTo($this->subscriber('anna@example.com'));
        $this->travelBack();

        // Started long ago, last message 11 months ago: the latest date counts
        $this->travelTo(now()->subMonths(24));
        $jan = $this->subscriber('jan@example.com');
        $b = $this->sentMailTo($jan);
        $this->travelBack();
        $b->thread->update(['last_outbound_at' => now()->subMonths(11)]);

        $this->artisan('direct-mail:prune')->assertSuccessful();

        $this->assertSame([$b->direct_thread_id], DirectThread::pluck('id')->all());
        $this->assertNull(Message::withTrashed()->find($a->message_id));
        $this->assertNotNull(Message::find($b->message_id));
    }

    public function test_prune_keeps_an_old_thread_with_a_fresh_message(): void
    {
        $this->travelTo(now()->subMonths(13));
        $s = $this->subscriber('anna@example.com');
        $old = $this->sentMailTo($s);
        $this->travelBack();

        // Queued, not delivered: the thread's dates are all still old
        $fresh = app(DirectMailService::class)->send($s, 'x', 'Still here?', thread: $old->thread);

        $this->artisan('direct-mail:prune')->assertSuccessful();

        $this->assertSame([$old->direct_thread_id], DirectThread::pluck('id')->all());
        $this->assertNotNull(DirectThreadMessage::find($fresh->id));
        $this->assertNotNull(Message::find($fresh->message_id));
    }

    public function test_prune_removes_threads_of_people_deleted_in_bulk(): void
    {
        $s = $this->subscriber('anna@example.com');
        $id = $this->sentMailTo($s)->message_id;
        // As the bulk delete paths do: no model events
        Subscriber::whereKey($s->id)->delete();
        $this->assertSame(1, DirectThread::count());

        $this->artisan('direct-mail:prune')->assertSuccessful();

        $this->assertSame(0, DirectThread::count());
        $this->assertNull(Message::withTrashed()->find($id));
    }

    public function test_another_persons_threads_survive(): void
    {
        $x = $this->subscriber('anna@example.com');
        $this->sentMailTo($x);
        $y = $this->sentMailTo($this->subscriber('jan@example.com'));

        $x->delete();

        $this->assertSame([$y->direct_thread_id], DirectThread::pluck('id')->all());
        $this->assertSame([$y->id], DirectThreadMessage::pluck('id')->all());
        $this->assertNotNull(Message::find($y->message_id));
    }
}

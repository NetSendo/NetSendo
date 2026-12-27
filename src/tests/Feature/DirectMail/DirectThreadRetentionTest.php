<?php

namespace Tests\Feature\DirectMail;

use App\Jobs\SendEmailJob;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\DirectThread;
use App\Models\DirectThreadMessage;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Lists\ListHygieneService;
use App\Services\Mail\DirectMail\DirectMailService;
use App\Services\Mail\MailProviderService;
use App\Services\PlaceholderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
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
        $second = app(DirectMailService::class)->send($s, 'x', 'And again', thread: $tm->thread);
        $id = $tm->message_id;
        $this->assertNotNull(Message::find($id));

        $s->delete();

        $this->assertSame(0, DirectThread::count());
        $this->assertSame(0, DirectThreadMessage::count());
        $this->assertNull(Message::withTrashed()->find($id));
        $this->assertNull(Message::withTrashed()->find($second->message_id));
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

    public function test_prune_without_a_retention_period_only_removes_deleted_people(): void
    {
        config(['netsendo.direct_mail.retention_months' => 0]);

        $this->travelTo(now()->subYears(3));
        $kept = $this->sentMailTo($this->subscriber('anna@example.com'));
        $gone = $this->subscriber('jan@example.com');
        $removed = $this->sentMailTo($gone);
        $this->travelBack();
        Subscriber::whereKey($gone->id)->delete();

        $this->artisan('direct-mail:prune')->assertSuccessful();

        $this->assertSame([$kept->direct_thread_id], DirectThread::pluck('id')->all());
        $this->assertNull(Message::withTrashed()->find($removed->message_id));
    }

    public function test_prune_carries_on_past_a_thread_that_cannot_be_removed(): void
    {
        $this->travelTo(now()->subMonths(13));
        $stuck = $this->sentMailTo($this->subscriber('anna@example.com'));
        $expired = $this->sentMailTo($this->subscriber('jan@example.com'));
        $this->travelBack();
        $gone = $this->subscriber('ewa@example.com');
        $this->sentMailTo($gone);
        Subscriber::whereKey($gone->id)->delete();

        DirectThread::deleting(function (DirectThread $thread) use ($stuck) {
            if ($thread->id === $stuck->direct_thread_id) {
                throw new RuntimeException('boom');
            }
        });

        $this->artisan('direct-mail:prune')->assertFailed();

        $this->assertSame([$stuck->direct_thread_id], DirectThread::pluck('id')->all());
        // Rolled back as a whole: the mail is still there for the next run
        $this->assertNotNull(Message::find($stuck->message_id));
        $this->assertNull(Message::withTrashed()->find($expired->message_id));
    }

    public function test_merging_duplicates_keeps_the_correspondence(): void
    {
        $primary = $this->subscriber('anna@example.com');
        $primary->forceFill(['created_at' => now()->subYear()])->save();
        $duplicate = $this->subscriber('anna+shop@example.com');
        $list = $duplicate->contactLists()->first();
        $primary->contactLists()->attach($list->id, ['status' => 'active']);

        $sent = $this->sentMailTo($duplicate);
        // Still queued at the moment of the merge
        $queued = app(DirectMailService::class)->send($duplicate, 'x', 'More', thread: $sent->thread);
        $entryId = $queued->message->queueEntries()->firstOrFail()->id;

        $result = app(ListHygieneService::class)->dedupe($list, ['dry_run' => false]);

        $this->assertSame(1, $result['merged']);
        $this->assertSoftDeleted($duplicate);
        $this->assertSame($primary->id, $sent->thread->fresh()->subscriber_id);
        $this->assertSame(2, DirectThreadMessage::count());
        $this->assertNotNull(Message::find($sent->message_id));

        // The mail queued for the merged record does not leave
        $before = count($this->sentMail);
        (new SendEmailJob($queued->message->fresh(), Subscriber::withTrashed()->findOrFail($duplicate->id), null, $entryId))
            ->handle(app(MailProviderService::class), app(PlaceholderService::class));

        $this->assertCount($before, $this->sentMail);
        $this->assertSame('blocked', $queued->fresh()->status);
        $this->assertSame('deleted', $queued->fresh()->error);
    }

    public function test_a_merged_thread_takes_the_kept_persons_contact(): void
    {
        foreach (['anna' => true, 'jan' => false] as $name => $primaryHasContact) {
            $primary = $this->subscriber("{$name}@example.com");
            $primary->forceFill(['created_at' => now()->subYear()])->save();
            $duplicate = $this->subscriber("{$name}+shop@example.com");
            $list = $duplicate->contactLists()->first();
            $primary->contactLists()->attach($list->id, ['status' => 'active']);
            $kept = $primaryHasContact ? CrmContact::createFromSubscriber($primary) : null;
            $merged = CrmContact::createFromSubscriber($duplicate);
            $thread = app(DirectMailService::class)->send($duplicate, 'Offer', 'Hello', contact: $merged)->thread;
            $this->assertSame($merged->id, $thread->crm_contact_id);

            app(ListHygieneService::class)->dedupe($list, ['dry_run' => false]);

            $thread->refresh();
            $this->assertSame($primary->id, $thread->subscriber_id);
            $this->assertSame($kept?->id, $thread->crm_contact_id);
        }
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

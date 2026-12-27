<?php

namespace Tests\Feature\DirectMail;

use App\Jobs\SendEmailJob;
use App\Models\ApiKey;
use App\Models\ContactList;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\DirectThread;
use App\Models\DirectThreadMessage;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\Mail\DirectMail\DirectMailRefused;
use App\Services\Mail\DirectMail\DirectMailService;
use App\Services\Mail\GmailOAuthService;
use App\Services\Mail\MailProviderInterface;
use App\Services\Mail\MailProviderService;
use App\Services\PlaceholderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\Feature\Concerns\RecordsSentMail;
use Tests\TestCase;

class DirectMailServiceTest extends TestCase
{
    use RecordsSentMail;
    use RefreshDatabase;

    private User $user;
    private Mailbox $mailbox;
    private Subscriber $subscriber;
    private DirectMailService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->recordSentMail();

        $this->user = User::factory()->create();
        $this->mailbox = $this->mailbox('sales@firma.pl', default: true);
        $this->subscriber = $this->subscriber('anna@example.com');
        $this->service = app(DirectMailService::class);
    }

    private function mailbox(string $from, array $types = ['broadcast', 'autoresponder', 'system'], bool $default = false): Mailbox
    {
        return Mailbox::create([
            'user_id' => $this->user->id,
            'name' => $from,
            'provider' => 'smtp',
            'from_email' => $from,
            'from_name' => 'Firma',
            'is_default' => $default,
            'is_active' => true,
            'allowed_types' => $types,
            'credentials' => ['host' => 'localhost', 'port' => 1025],
        ]);
    }

    private function subscriber(string $email, array $attributes = []): Subscriber
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $this->user->id, 'email' => $email] + $attributes);
        $list = ContactList::factory()->create(['user_id' => $this->user->id]);
        $subscriber->contactLists()->attach($list->id, ['status' => 'active']);

        return $subscriber;
    }

    /**
     * Run the send job for the message's only entry, as the queue worker would:
     * it re-loads the subscriber, soft-deleted ones included.
     */
    private function deliver(Message $message): ?array
    {
        $entry = $message->queueEntries()->firstOrFail();
        $before = count($this->sentMail);

        (new SendEmailJob($message->fresh(), Subscriber::withTrashed()->findOrFail($entry->subscriber_id), null, $entry->id))
            ->handle(app(MailProviderService::class), app(PlaceholderService::class));

        return count($this->sentMail) > $before ? end($this->sentMail) : null;
    }

    private function assertRefused(string $reasonCode, callable $send): DirectMailRefused
    {
        try {
            $send();
        } catch (DirectMailRefused $e) {
            $this->assertSame($reasonCode, $e->reasonCode);

            return $e;
        }

        $this->fail("The send was not refused with {$reasonCode}");
    }

    public function test_send_creates_an_individual_message_with_a_thread(): void
    {
        $contact = CrmContact::createFromSubscriber($this->subscriber);

        $tm = $this->service->send($this->subscriber, 'Offer', "Hello\nAnna", contact: $contact, sentById: $this->user->id);

        $this->assertTrue($tm->message->is_individual);
        $this->assertFalse($tm->message->tracking_enabled);
        $this->assertSame("Hello<br />\nAnna", $tm->message->content);
        $this->assertSame("Hello\nAnna", $tm->message->plain_text);
        $this->assertSame($this->mailbox->id, $tm->message->mailbox_id);
        $this->assertSame('queued', $tm->message->queueEntries()->first()->status);
        $this->assertSame('<' . $tm->rfc_message_id . '>', $tm->message->custom_headers['Message-ID']);
        $this->assertStringEndsWith('@firma.pl', $tm->rfc_message_id);
        $this->assertSame('Offer', $tm->thread->subject);
        $this->assertSame($contact->id, $tm->thread->crm_contact_id);
        $this->assertSame($this->user->id, $tm->created_by_id);
        $this->assertSame('queued', $tm->status);
        Queue::assertPushed(SendEmailJob::class, 1);
        $this->assertSame(0, Message::withoutDirectMail()->count());
        $this->assertSame('Offer', DirectThread::baseSubject('RE: Odp: aw:Offer'));
    }

    public function test_delivery_marks_the_message_sent_and_logs_a_crm_activity(): void
    {
        $contact = CrmContact::createFromSubscriber($this->subscriber);
        $tm = $this->service->send($this->subscriber, 'Offer', 'Hello', contact: $contact, sentById: $this->user->id);

        $mail = $this->deliver($tm->message);

        $this->assertSame($this->subscriber->email, $mail['to']);
        $this->assertSame('Offer', $mail['subject']);
        $this->assertFalse($mail['tracking']);
        $this->assertSame('<' . $tm->rfc_message_id . '>', $mail['headers']['Message-ID'] ?? null);
        $this->assertSame('sent', $tm->fresh()->status);
        $this->assertNotNull($tm->fresh()->sent_at);
        $this->assertNotNull($tm->thread->fresh()->last_outbound_at);

        $activity = CrmActivity::where('type', 'email')->first();
        $this->assertSame($tm->id, $activity->metadata['direct_thread_message_id']);
        $this->assertSame('Email sent: Offer', $activity->content);
        $this->assertSame($this->user->id, $activity->created_by_id);
    }

    public function test_a_second_message_in_the_thread_replies_to_the_first(): void
    {
        $tm = $this->service->send($this->subscriber, 'Offer', 'Hello');

        $second = $this->service->send($this->subscriber, 'ignored', 'More', thread: $tm->thread);

        $this->assertSame('Re: Offer', $second->message->subject);
        $this->assertSame('<' . $tm->rfc_message_id . '>', $second->message->custom_headers['In-Reply-To']);
        $this->assertStringContainsString($tm->rfc_message_id, $second->message->custom_headers['References']);
        $this->assertSame($tm->direct_thread_id, $second->direct_thread_id);

        $other = $this->subscriber('jan@example.com');
        $this->assertRefused('thread_mismatch', fn () => $this->service->send($other, 'x', 'y', thread: $tm->thread));
    }

    public function test_a_bounced_recipient_is_refused_and_nothing_is_stored(): void
    {
        $bounced = $this->subscriber('bounced@example.com', ['status' => Subscriber::STATUS_BOUNCED]);

        $e = $this->assertRefused('recipient_blocked', fn () => $this->service->send($bounced, 'A', 'B'));

        $this->assertSame('bounced', $e->check->reason);
        $this->assertSame(0, Message::count());
        $this->assertSame(0, DirectThread::count());
        Queue::assertNotPushed(SendEmailJob::class);
    }

    public function test_a_warning_needs_confirmation(): void
    {
        $this->subscriber->setDoNotContact(true);

        $e = $this->assertRefused('warnings_not_confirmed', fn () => $this->service->send($this->subscriber, 'A', 'B'));

        $this->assertSame(['do_not_contact'], $e->check->warnings);
        $this->assertSame(0, Message::count());

        $tm = $this->service->send($this->subscriber, 'A', 'B', warningsConfirmed: true);

        $this->assertInstanceOf(DirectThreadMessage::class, $tm);
        // The warning was confirmed when queued: it does not stop the delivery
        $this->assertNotNull($this->deliver($tm->message));
    }

    public function test_a_recipient_suppressed_after_queueing_is_not_mailed(): void
    {
        $tm = $this->service->send($this->subscriber, 'Offer', 'Hello');
        SuppressionList::suppress($this->user->id, $this->subscriber->email);

        $this->assertNull($this->deliver($tm->message));

        $this->assertSame('blocked', $tm->fresh()->status);
        $this->assertSame('suppressed', $tm->fresh()->error);
        $entry = $tm->message->queueEntries()->first();
        $this->assertSame('skipped', $entry->status);
        $this->assertSame('Recipient blocked: suppressed', $entry->error_message);
    }

    public function test_a_recipient_deleted_after_queueing_is_not_mailed(): void
    {
        $tm = $this->service->send($this->subscriber, 'Offer', 'Hello');
        // As the bulk delete paths do: no model events
        Subscriber::whereKey($this->subscriber->id)->delete();

        $this->assertNull($this->deliver($tm->message));

        $this->assertSame('blocked', $tm->fresh()->status);
        $this->assertSame('deleted', $tm->fresh()->error);
        $this->assertSame('skipped', $tm->message->queueEntries()->first()->status);
    }

    public function test_a_mailbox_that_cannot_send_individual_mail_is_refused(): void
    {
        $systemOnly = $this->mailbox('system@firma.pl', ['system']);

        $this->assertRefused('mailbox_not_allowed', fn () => $this->service->send($this->subscriber, 'A', 'B', mailbox: $systemOnly));

        $foreign = $this->mailbox('other@firma.pl');
        $foreign->update(['user_id' => User::factory()->create()->id]);
        $this->assertRefused('mailbox_not_allowed', fn () => $this->service->send($this->subscriber, 'A', 'B', mailbox: $foreign));

        $this->assertSame(0, Message::count());
    }

    public function test_the_reply_goes_from_the_mailbox_the_customer_wrote_to(): void
    {
        $b = $this->mailbox('support@firma.pl');
        $thread = DirectThread::create([
            'user_id' => $this->user->id,
            'subscriber_id' => $this->subscriber->id,
            'subject' => 'Question',
        ]);
        $thread->messages()->create([
            'direction' => 'inbound',
            'status' => 'received',
            'mailbox_id' => $b->id,
            'rfc_message_id' => 'in-1@mail.example.com',
            'subject' => 'Question',
            'body' => 'Hi',
        ]);

        $tm = $this->service->send($this->subscriber, 'x', 'y', thread: $thread);

        $this->assertSame($b->id, $tm->message->mailbox_id);
        $this->assertSame('<in-1@mail.example.com>', $tm->message->custom_headers['In-Reply-To']);
    }

    public function test_a_failed_delivery_is_shown_as_failed(): void
    {
        $tm = $this->service->send($this->subscriber, 'Offer', 'Hello');

        $failing = Mockery::mock(MailProviderInterface::class);
        $failing->shouldReceive('send')->andThrow(new RuntimeException('boom'));
        $providers = Mockery::mock(MailProviderService::class, [app(GmailOAuthService::class)])->makePartial();
        $providers->shouldReceive('getProvider')->andReturn($failing);
        $this->app->instance(MailProviderService::class, $providers);

        $this->assertNull($this->deliver($tm->message));

        $this->assertSame('failed', $tm->fresh()->status);
        $this->assertStringContainsString('boom', $tm->fresh()->error);

        // A job the worker gives up on never reaches the catch block
        $lost = $this->service->send($this->subscriber, 'Offer', 'Again');
        (new SendEmailJob($lost->message, $this->subscriber, null, $lost->message->queueEntries()->first()->id))
            ->failed(new RuntimeException(str_repeat('x', 600)));

        $this->assertSame('failed', $lost->fresh()->status);
        $this->assertSame(500, mb_strlen($lost->fresh()->error));
    }

    public function test_an_api_email_without_a_thread_is_untouched(): void
    {
        $key = ApiKey::generate($this->user->id, 'Test Key', ['email:write'])['key'];

        $id = $this->withHeaders(['Authorization' => 'Bearer ' . $key])
            ->postJson('/api/v1/email/send', [
                'email' => 'reader@example.com',
                'subject' => 'Hello',
                'content' => '<p>Body</p>',
                'headers' => ['Message-ID' => '<forged@example.com>'],
            ])
            ->assertStatus(202)
            ->json('data.id');

        $mail = $this->deliver(Message::findOrFail($id));

        $this->assertNotNull($mail);
        // An API caller still cannot choose the Message-ID
        $this->assertArrayNotHasKey('Message-ID', $mail['headers']);
        $this->assertSame(0, DirectThreadMessage::count());
    }
}

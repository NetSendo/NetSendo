<?php

namespace Tests\Feature\DirectMail;

use App\Jobs\SendEmailJob;
use App\Models\ApiKey;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\DirectThread;
use App\Models\DirectThreadMessage;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Services\DashboardStatsService;
use App\Services\Mail\DirectMail\DirectMailService;
use App\Services\Mail\MailProviderService;
use App\Services\PlaceholderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\RecordsSentMail;
use Tests\TestCase;

/**
 * The email form of the CRM contact card, on the shared one-to-one send.
 */
class CrmContactDirectMailTest extends TestCase
{
    use RecordsSentMail;
    use RefreshDatabase;

    private User $user;
    private Mailbox $mailbox;
    private Subscriber $subscriber;
    private CrmContact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->recordSentMail();

        $this->user = User::factory()->create();
        $this->mailbox = $this->mailbox('sales@firma.pl', default: true);
        $this->subscriber = $this->subscriber('anna@example.com');
        $this->contact = CrmContact::createFromSubscriber($this->subscriber);
        $this->actingAs($this->user);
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

    private function subscriber(string $email, ?User $owner = null): Subscriber
    {
        $owner ??= $this->user;
        $subscriber = Subscriber::factory()->create(['user_id' => $owner->id, 'email' => $email]);
        $list = ContactList::factory()->create(['user_id' => $owner->id]);
        $subscriber->contactLists()->attach($list->id, ['status' => 'active']);

        return $subscriber;
    }

    private function send(array $payload = [], ?CrmContact $contact = null): TestResponse
    {
        $contact ??= $this->contact;

        return $this->postJson("/crm/contacts/{$contact->id}/send-email", $payload + ['subject' => 'Hello', 'body' => 'Text']);
    }

    /**
     * Run the send job for the message's only entry, as the queue worker would.
     */
    private function deliver(Message $message): ?array
    {
        $entry = $message->queueEntries()->firstOrFail();
        $before = count($this->sentMail);

        (new SendEmailJob($message->fresh(), Subscriber::withTrashed()->findOrFail($entry->subscriber_id), null, $entry->id))
            ->handle(app(MailProviderService::class), app(PlaceholderService::class));

        return count($this->sentMail) > $before ? end($this->sentMail) : null;
    }

    private function assertNothingQueued(): void
    {
        $this->assertSame(0, Message::count());
        $this->assertSame(0, DirectThread::count());
        Queue::assertNotPushed(SendEmailJob::class);
    }

    public function test_a_contact_email_is_queued_and_delivered(): void
    {
        $response = $this->send()
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'queued');

        $threadMessage = DirectThreadMessage::sole();
        $response->assertJsonPath('thread_id', $threadMessage->direct_thread_id)
            ->assertJsonPath('thread_message_id', $threadMessage->id);
        $this->assertSame($this->contact->id, $threadMessage->thread->crm_contact_id);
        $this->assertSame($this->user->id, $threadMessage->created_by_id);

        $mail = $this->deliver(Message::sole());
        $this->assertSame('Hello', $mail['subject']);
        $this->assertSame('anna@example.com', $mail['to']);
    }

    public function test_a_bounced_contact_gets_422_and_nothing_is_queued(): void
    {
        $this->subscriber->update(['status' => Subscriber::STATUS_BOUNCED]);

        $this->send()
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'recipient_blocked')
            ->assertJsonPath('reason', 'bounced')
            ->assertJsonPath('message', __('crm.direct_mail.blocked.bounced'));

        $this->assertNothingQueued();
    }

    public function test_a_suppressed_contact_gets_422(): void
    {
        SuppressionList::suppress($this->user->id, $this->subscriber->email);

        $this->send()
            ->assertStatus(422)
            ->assertJsonPath('code', 'recipient_blocked')
            ->assertJsonPath('reason', 'suppressed');

        $this->assertNothingQueued();
    }

    public function test_an_unsubscribed_contact_needs_confirmation(): void
    {
        $this->subscriber->contactLists()->updateExistingPivot(
            $this->subscriber->contactLists()->first()->id,
            ['status' => 'unsubscribed'],
        );

        $response = $this->send()
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'warnings_not_confirmed');
        $this->assertContains('no_active_subscription', $response->json('warnings'));
        $this->assertNothingQueued();

        $this->send(['confirm_warnings' => true])->assertOk();
        $this->assertSame(1, Message::count());
    }

    public function test_a_team_member_sends_for_the_account(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->user->id]);

        $this->actingAs($member);
        $this->send()->assertOk();

        $this->assertSame($this->user->id, DirectThread::sole()->user_id);
        $this->assertSame($member->id, DirectThreadMessage::sole()->created_by_id);
    }

    public function test_another_accounts_contact_is_forbidden(): void
    {
        $this->actingAs(User::factory()->create());

        $this->send()->assertForbidden();

        $this->assertNothingQueued();
    }

    public function test_a_thread_of_another_person_is_404(): void
    {
        $service = app(DirectMailService::class);
        $foreignThread = $service->send($this->subscriber('jan@example.com'), 'Theirs', 'Text')->thread;
        $ownThread = $service->send($this->subscriber, 'Ours', 'Text')->thread;

        $this->send(['thread_id' => $foreignThread->id])->assertNotFound();
        $this->assertSame(2, Message::count());

        // A reply in the person's own thread needs no subject
        $this->postJson("/crm/contacts/{$this->contact->id}/send-email", ['body' => 'More', 'thread_id' => $ownThread->id])
            ->assertOk()
            ->assertJsonPath('thread_id', $ownThread->id);
        $this->assertSame('Re: Ours', Message::latest('id')->first()->subject);
    }

    public function test_a_zero_thread_id_is_a_validation_error(): void
    {
        $this->postJson("/crm/contacts/{$this->contact->id}/send-email", ['body' => 'Text', 'thread_id' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('thread_id');

        $this->assertNothingQueued();
    }

    public function test_a_thread_of_another_account_is_404(): void
    {
        $stranger = User::factory()->create();
        $thread = DirectThread::create([
            'user_id' => $stranger->id,
            'subscriber_id' => $this->subscriber($this->subscriber->email, $stranger)->id,
            'subject' => 'Theirs',
        ]);

        $this->send(['thread_id' => $thread->id])->assertNotFound();

        $this->assertSame(0, Message::count());
        $this->assertSame(0, DirectThreadMessage::count());
        Queue::assertNotPushed(SendEmailJob::class);
    }

    public function test_a_mailbox_of_another_account_is_422(): void
    {
        $theirs = $this->mailbox('sales@obca.pl');
        $theirs->update(['user_id' => User::factory()->create()->id]);

        $this->send(['mailbox_id' => $theirs->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'mailbox_not_allowed');

        $this->assertNothingQueued();
    }

    public function test_a_missing_address_or_mailbox_is_422(): void
    {
        $systemOnly = $this->mailbox('system@firma.pl', ['system']);

        $this->send(['mailbox_id' => $systemOnly->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'mailbox_not_allowed');

        Mailbox::query()->update(['is_active' => false]);
        $this->send()->assertStatus(422)->assertJsonPath('code', 'no_mailbox');

        // A contact must not reach the person of another account
        $stranger = User::factory()->create();
        $this->contact->update(['subscriber_id' => $this->subscriber('obcy@example.com', $stranger)->id]);
        $this->send()->assertStatus(422)->assertJsonPath('code', 'no_email');

        $this->assertNothingQueued();
    }

    public function test_one_to_one_mails_stay_out_of_the_campaign_list(): void
    {
        $this->withoutVite();

        $this->send()->assertOk();
        $threadMessageId = Message::sole()->id;

        $apiKey = ApiKey::generate($this->user->id, 'Test Key', ['email:read', 'email:write'])['key'];
        $headers = ['Authorization' => 'Bearer ' . $apiKey];
        $apiMessageId = $this->withHeaders($headers)->postJson('/api/v1/email/send', [
            'email' => 'reader@example.com',
            'subject' => 'From the API',
            'content' => '<p>Hi</p>',
        ])->assertStatus(202)->json('data.id');

        $this->get('/messages')->assertInertia(fn ($page) => $page
            ->where('messages.data', fn ($messages) => collect($messages)->pluck('id')->all() === [$apiMessageId])
            // The tab totals follow the list: the API mail counts, the thread mail does not
            ->where('counts', ['all' => 1, 'draft' => 0, 'scheduled' => 1, 'sent' => 0, 'autoresponder' => 0]));

        $listed = $this->withHeaders($headers)->getJson('/api/v1/messages')->assertOk()->assertJsonPath('meta.total', 1)->json('data');
        $this->assertSame([$apiMessageId], array_column($listed, 'id'));

        // The dashboard's two campaign lists: recent, and waiting for their time
        Message::whereKey([$threadMessageId, $apiMessageId])->update(['scheduled_at' => now()->addHour()]);
        $stats = app(DashboardStatsService::class)->forUser($this->user);
        $this->assertSame([$apiMessageId], $stats['recent_campaigns']->pluck('id')->all());
        $this->assertSame([$apiMessageId], $stats['scheduled']->pluck('id')->all());
    }

    public function test_one_to_one_mails_stay_out_of_message_search(): void
    {
        $this->send(['subject' => 'Spring offer'])->assertOk();
        $campaign = Message::create([
            'user_id' => $this->user->id,
            'type' => 'broadcast',
            'channel' => 'email',
            'subject' => 'Spring offer',
            'content' => '<p>Hi</p>',
            'status' => 'sent',
        ]);
        Message::query()->update(['status' => 'sent']);

        $found = $this->getJson('/api/search?query=Spring&category=messages')->assertOk()->json('results.messages');
        $this->assertSame([$campaign->id], array_column($found, 'id'));

        $offered = $this->postJson(route('messages.search-sent'), ['search' => 'Spring'])->assertOk()->json();
        $this->assertSame([$campaign->id], array_column($offered, 'id'));
    }

    public function test_the_contact_page_carries_threads_and_the_recipient_check(): void
    {
        $this->withoutVite();
        $this->mailbox('system@firma.pl', ['system']);
        $this->send()->assertOk();

        $this->get("/crm/contacts/{$this->contact->id}")->assertInertia(fn ($page) => $page
            ->has('threads', 1)
            ->where('emailCheck.blocked', false)
            ->where('emailCheck.reason', null)
            ->where('emailCheck.warnings', [])
            ->has('mailboxes', 1)
            ->where('mailboxes.0.id', $this->mailbox->id));
    }

    public function test_the_contact_page_says_which_mailboxes_have_a_reply_inbox(): void
    {
        $this->withoutVite();
        $inbox = [
            'reply_enabled' => true,
            'reply_imap_host' => 'imap.firma.pl',
            'reply_imap_credentials' => ['username' => 'office@firma.pl', 'password' => 'x'],
        ];
        $read = $this->mailbox('office@firma.pl');
        $read->update($inbox);
        // Switched on, but without a login nothing reads it
        $unfinished = $this->mailbox('shop@firma.pl');
        $unfinished->update(['reply_imap_credentials' => null] + $inbox);

        $this->get("/crm/contacts/{$this->contact->id}")->assertInertia(fn ($page) => $page
            // By id: the list has no fixed order
            ->where('mailboxes', fn ($mailboxes) => collect($mailboxes)->pluck('reply_enabled', 'id')->sortKeys()->all() === [
                $this->mailbox->id => false,
                $read->id => true,
                $unfinished->id => false,
            ])
            // Nothing else about the inbox leaves the server
            ->where('mailboxes', fn ($mailboxes) => collect($mailboxes)->every(
                fn ($mailbox) => array_keys($mailbox) === ['id', 'name', 'from_email', 'is_default', 'reply_enabled'],
            )));
    }

    public function test_threads_carry_the_agreed_shape(): void
    {
        $this->user->update(['name' => 'Grzegorz']);
        $this->send(['body' => "Typed\ntext"])->assertOk();
        $this->deliver(Message::sole());

        $thread = DirectThread::sole();
        $this->travel(1)->minutes();
        $thread->messages()->create([
            'direction' => DirectThreadMessage::DIRECTION_INBOUND,
            'status' => DirectThreadMessage::STATUS_RECEIVED,
            'mailbox_id' => $this->mailbox->id,
            'subject' => 'Re: Hello',
            'body' => 'Reply text',
        ]);
        $thread->update(['last_inbound_at' => now()]);

        $threads = app(DirectMailService::class)->threadsFor($this->subscriber);

        $this->assertCount(1, $threads);
        $this->assertSame(['id', 'subject', 'last_message_at', 'messages'], array_keys($threads[0]));
        $this->assertSame($thread->fresh()->last_inbound_at->toIso8601String(), $threads[0]['last_message_at']);

        [$outbound, $inbound] = $threads[0]['messages'];
        $this->assertSame(
            ['id', 'direction', 'subject', 'body', 'status', 'error', 'at', 'mailbox', 'author', 'has_full_body', 'body_full'],
            array_keys($outbound),
        );
        $this->assertSame('outbound', $outbound['direction']);
        $this->assertSame("Typed\ntext", $outbound['body']);
        $this->assertSame('sent', $outbound['status']);
        $this->assertNull($outbound['error']);
        $this->assertSame(DirectThreadMessage::find($outbound['id'])->sent_at->toIso8601String(), $outbound['at']);
        $this->assertSame(['id' => $this->mailbox->id, 'name' => 'sales@firma.pl', 'from_email' => 'sales@firma.pl'], $outbound['mailbox']);
        $this->assertSame('Grzegorz', $outbound['author']);

        $this->assertSame('inbound', $inbound['direction']);
        $this->assertSame('Reply text', $inbound['body']);
        $this->assertSame('received', $inbound['status']);
        $this->assertNull($inbound['author']);

        Message::sole()->forceDelete();

        $this->assertNull(app(DirectMailService::class)->threadsFor($this->subscriber)[0]['messages'][0]['body']);
    }
}

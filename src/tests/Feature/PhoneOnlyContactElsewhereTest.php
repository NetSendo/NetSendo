<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Jobs\SendEmailJob;
use App\Listeners\CreateAutoresponderQueueEntries;
use App\Models\ApiKey;
use App\Models\CardIntelScan;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\MessageQueueEntry;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\CardIntel\CardIntelService;
use App\Services\CronScheduleService;
use App\Services\Mail\MailProviderService;
use App\Services\PlaceholderService;
use App\Services\Mail\DirectMail\RecipientCheck;
use App\Services\Mail\DirectMail\RecipientPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The places outside the contact form that meet a contact without an e-mail
 * address: the other ways such a contact is added (API, imports, the card
 * scanner) and the code that used to take an address for granted (the CRM
 * card, autoresponders, the erasure).
 */
class PhoneOnlyContactElsewhereTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private ContactList $smsList;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Queue::fake();

        $this->user = User::factory()->create();
        $this->smsList = ContactList::factory()->sms()->create(['user_id' => $this->user->id]);
    }

    private function phoneOnlyContact(string $phone = '+48600100200', ?ContactList $list = null): Subscriber
    {
        $subscriber = Subscriber::factory()->create([
            'user_id' => $this->user->id,
            'email' => null,
            'first_name' => null,
            'last_name' => null,
            'phone' => $phone,
        ]);
        $subscriber->contactLists()->attach(($list ?? $this->smsList)->id, [
            'status' => 'active',
            'subscribed_at' => now(),
        ]);

        return $subscriber;
    }

    private function api(array $permissions)
    {
        $key = ApiKey::generate($this->user->id, 'Test Key', $permissions)['key'];

        return $this->withHeaders(['Authorization' => 'Bearer ' . $key]);
    }

    private function contacts(): array
    {
        return Subscriber::where('user_id', $this->user->id)
            ->orderBy('phone')
            ->get(['email', 'phone'])
            ->map(fn (Subscriber $subscriber) => [$subscriber->email, $subscriber->phone])
            ->all();
    }

    // ---- Other ways in -----------------------------------------------------

    public function test_the_api_adds_a_contact_to_an_sms_list_without_an_e_mail(): void
    {
        $this->api(['subscribers:write'])->postJson('/api/v1/subscribers', [
            'contact_list_id' => $this->smsList->id,
            'phone' => '+48600100200',
            'first_name' => 'Anna',
        ])->assertCreated();

        $this->assertSame([[null, '+48600100200']], $this->contacts());
        $this->assertSame(1, $this->smsList->subscribers()->count());
    }

    public function test_the_api_changes_a_phone_only_contact(): void
    {
        $subscriber = $this->phoneOnlyContact('+48600100200');

        $this->api(['subscribers:write'])
            ->putJson("/api/v1/subscribers/{$subscriber->id}", ['first_name' => 'Anna', 'phone' => '+48600100299'])
            ->assertOk();

        $this->assertSame([[null, '+48600100299']], $this->contacts());
    }

    public function test_the_api_does_not_take_the_phone_number_from_a_contact_without_an_e_mail(): void
    {
        // The number is all that identifies such a contact
        $subscriber = $this->phoneOnlyContact('+48600100200');

        $this->api(['subscribers:write'])
            ->putJson("/api/v1/subscribers/{$subscriber->id}", ['phone' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertSame('+48600100200', $subscriber->refresh()->phone);
    }

    public function test_the_api_adds_several_phone_only_contacts_in_one_batch(): void
    {
        $response = $this->api(['subscribers:write'])->postJson('/api/v1/subscribers/batch', [
            'subscribers' => [
                ['contact_list_id' => $this->smsList->id, 'phone' => '+48600100201'],
                ['contact_list_id' => $this->smsList->id, 'phone' => '+48600100202'],
            ],
        ]);

        $response->assertSuccessful();
        $this->assertSame([[null, '+48600100201'], [null, '+48600100202']], $this->contacts());
    }

    public function test_the_list_key_endpoint_signs_up_a_phone_number(): void
    {
        $this->smsList->update(['api_key' => 'list-key']);

        $this->withHeaders(['Authorization' => 'Bearer list-key'])
            ->postJson("/api/v1/lists/{$this->smsList->id}/subscribe", ['phone' => '+48600100200'])
            ->assertSuccessful();

        $this->assertSame([[null, '+48600100200']], $this->contacts());
    }

    public function test_a_file_with_phone_numbers_only_imports_into_an_sms_list(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        File::put($path, "phone,first_name\n+48600100201,Anna\n+48600100202,Jan\n");

        $this->actingAs($this->user)->post(route('subscribers.import.store'), [
            'file' => new UploadedFile($path, 'numbers.csv', 'text/csv', null, true),
            'contact_list_id' => $this->smsList->id,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame([[null, '+48600100201'], [null, '+48600100202']], $this->contacts());
        $this->assertSame(2, $this->smsList->subscribers()->count());
    }

    public function test_the_api_import_takes_rows_with_phone_numbers_only(): void
    {
        $response = $this->api(['lists:read', 'lists:write', 'subscribers:write'])
            ->postJson("/api/v1/lists/{$this->smsList->id}/import", [
                'format' => 'csv',
                'data' => "phone,first_name\n+48600100201,Anna\n+48600100202,Jan\n",
            ]);

        $response->assertSuccessful();
        $this->assertSame([[null, '+48600100201'], [null, '+48600100202']], $this->contacts());
    }

    // ---- The business-card scanner ----------------------------------------

    private function scannedCard(array $fields): CardIntelScan
    {
        $scan = CardIntelScan::create(['user_id' => $this->user->id, 'file_path' => 'cards/card.jpg']);
        $scan->extraction()->create([
            'fields_json' => $fields + [
                'email' => null,
                'first_name' => null,
                'last_name' => null,
                'phone' => null,
                'position' => null,
            ],
            'confidence_json' => [],
        ]);

        return $scan->fresh();
    }

    public function test_a_card_with_only_a_phone_number_becomes_its_own_contact(): void
    {
        // Looking the card up by "e-mail is empty" would hand it to this one
        $earlier = $this->phoneOnlyContact('+48600100100');

        $contact = app(CardIntelService::class)->addToCrm(
            $this->scannedCard(['first_name' => 'Jan', 'phone' => '+48600100200'])
        );

        $this->assertNotNull($contact);
        $this->assertNotSame($earlier->id, $contact->subscriber_id);
        $this->assertSame([[null, '+48600100100'], [null, '+48600100200']], $this->contacts());
        $this->assertNull($earlier->fresh()->first_name);
    }

    public function test_a_second_card_with_the_same_phone_number_reuses_the_contact(): void
    {
        $known = $this->phoneOnlyContact('+48600100200');

        $contact = app(CardIntelService::class)->addToCrm(
            $this->scannedCard(['first_name' => 'Jan', 'phone' => '+48600100200'])
        );

        $this->assertSame($known->id, $contact?->subscriber_id);
        $this->assertSame([[null, '+48600100200']], $this->contacts());
    }

    // ---- The CRM card and one-to-one mail ----------------------------------

    public function test_the_crm_card_opens_for_a_contact_without_an_e_mail(): void
    {
        $this->withoutExceptionHandling();
        $contact = CrmContact::createFromSubscriber($this->phoneOnlyContact());

        $this->actingAs($this->user)
            ->get(route('crm.contacts.show', $contact))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('emailCheck.blocked', true)
                ->where('emailCheck.reason', RecipientCheck::NO_ADDRESS));
    }

    public function test_nobody_is_written_to_one_to_one_without_an_address(): void
    {
        $subscriber = $this->phoneOnlyContact();

        foreach ([RecipientPolicy::MODE_MANUAL, RecipientPolicy::MODE_AGENT] as $mode) {
            $check = app(RecipientPolicy::class)->check($subscriber, $mode);

            $this->assertTrue($check->blocked, $mode);
            $this->assertSame(RecipientCheck::NO_ADDRESS, $check->reason, $mode);
        }
    }

    public function test_the_reason_is_worded_in_every_language_of_the_panel(): void
    {
        foreach (['pl', 'en', 'de', 'es'] as $locale) {
            $texts = json_decode(File::get(resource_path("js/locales/{$locale}.json")), true);

            $this->assertNotEmpty($texts['crm']['direct_mail']['blocked']['no_address'] ?? null, $locale);
            $this->assertNotEmpty($texts['crm']['direct_mail']['reason']['no_address'] ?? null, $locale);
        }
    }

    public function test_a_crm_contact_is_made_from_a_contact_without_an_e_mail(): void
    {
        $subscriber = $this->phoneOnlyContact();

        // The form posts every field; the e-mail of the chosen contact is empty
        $this->actingAs($this->user)->post(route('crm.contacts.store'), [
            'subscriber_id' => $subscriber->id,
            'email' => null,
            'status' => 'lead',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, CrmContact::where('subscriber_id', $subscriber->id)->count());
    }

    // ---- Where the panel names a contact -----------------------------------

    public function test_the_global_search_finds_a_contact_by_its_phone_number(): void
    {
        $subscriber = $this->phoneOnlyContact('+48600100200');

        $this->actingAs($this->user)
            ->getJson(route('api.search', ['query' => '600100', 'category' => 'subscribers']))
            ->assertOk()
            ->assertJsonPath('results.subscribers.0.id', $subscriber->id)
            ->assertJsonPath('results.subscribers.0.title', '+48600100200');
    }

    public function test_the_statistics_of_a_message_list_each_recipient_without_an_e_mail(): void
    {
        // The list keeps one row per person; "per e-mail" made one row of
        // everybody who has none
        $message = Message::create([
            'user_id' => $this->user->id,
            'channel' => 'sms',
            'type' => 'broadcast',
            'subject' => 'SMS',
            'content' => 'Hi',
            'status' => 'sent',
        ]);
        $message->contactLists()->attach($this->smsList->id);
        foreach (['+48600100201', '+48600100202'] as $phone) {
            $message->queueEntries()->create([
                'subscriber_id' => $this->phoneOnlyContact($phone)->id,
                'status' => MessageQueueEntry::STATUS_SENT,
                'planned_at' => now(),
                'sent_at' => now(),
            ]);
        }

        $this->actingAs($this->user)
            ->get(route('messages.stats', $message))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where(
                'recipients.data',
                fn ($rows) => collect($rows)->pluck('email')->sort()->values()->all() === ['+48600100201', '+48600100202']
            ));
    }

    // ---- Autoresponders ----------------------------------------------------

    private function autoresponder(string $channel, ContactList $list): Message
    {
        $message = Message::create([
            'user_id' => $this->user->id,
            'channel' => $channel,
            'type' => 'autoresponder',
            'subject' => 'Welcome',
            'content' => 'Body',
            'status' => 'scheduled',
            'day' => 0,
            'is_active' => true,
        ]);
        $message->contactLists()->attach($list->id);

        return $message;
    }

    private function mailbox(): Mailbox
    {
        return Mailbox::create([
            'user_id' => $this->user->id,
            'name' => 'Test Mailbox',
            'provider' => 'smtp',
            'from_email' => 'hello@example.com',
            'from_name' => 'Tester',
            'is_default' => true,
            'is_active' => true,
            'allowed_types' => ['broadcast', 'autoresponder', 'system'],
            'credentials' => ['host' => 'localhost', 'port' => 1025],
        ]);
    }

    private function signUp(Subscriber $subscriber, ContactList $list): void
    {
        app(CreateAutoresponderQueueEntries::class)->handle(new SubscriberSignedUp($subscriber, $list, null, 'manual'));
    }

    public function test_no_e_mail_of_a_sequence_is_planned_for_a_contact_without_an_address(): void
    {
        // Bulk actions and automations attach by id, so such a contact can end
        // up on an e-mail list
        $emailList = ContactList::factory()->create(['user_id' => $this->user->id]);
        $email = $this->autoresponder('email', $emailList);
        $subscriber = $this->phoneOnlyContact('+48600100200', $emailList);

        $this->signUp($subscriber, $emailList);

        $this->assertSame(0, $email->queueEntries()->count());
    }

    public function test_the_sms_of_a_sequence_is_planned_for_a_contact_without_an_e_mail(): void
    {
        $sms = $this->autoresponder('sms', $this->smsList);
        $subscriber = $this->phoneOnlyContact();

        $this->signUp($subscriber, $this->smsList);

        $this->assertSame([$subscriber->id], $sms->queueEntries()->pluck('subscriber_id')->all());
    }

    public function test_the_cron_does_not_dispatch_an_e_mail_to_a_contact_without_an_address(): void
    {
        // An entry planned while the contact still had an address
        $emailList = ContactList::factory()->create(['user_id' => $this->user->id]);
        $this->mailbox();
        $message = $this->autoresponder('email', $emailList);
        $subscriber = $this->phoneOnlyContact('+48600100200', $emailList);
        $entry = $message->queueEntries()->create([
            'subscriber_id' => $subscriber->id,
            'status' => MessageQueueEntry::STATUS_QUEUED,
            'planned_at' => now()->subHour(),
            'scheduled_for' => now()->subMinute(),
        ]);

        app(CronScheduleService::class)->processQueue();

        Queue::assertNotPushed(SendEmailJob::class);
        $entry->refresh();
        $this->assertSame(MessageQueueEntry::STATUS_SKIPPED, $entry->status);
        // Brain's PerformanceTracker counts a skip whose reason says
        // "unsubscri…" as an unsubscribe
        $this->assertStringNotContainsStringIgnoringCase('unsubscri', (string) $entry->error_message);
    }

    public function test_the_cron_skips_an_e_mail_addressed_straight_to_a_contact_without_an_address(): void
    {
        // A broadcast without lists (the API addresses mail that way) is not
        // synced against an audience, so the send gate is what stops it
        $this->mailbox();
        $message = Message::create([
            'user_id' => $this->user->id,
            'channel' => 'email',
            'type' => 'broadcast',
            'subject' => 'Hello',
            'content' => 'Body',
            'status' => 'scheduled',
            'scheduled_at' => now()->subMinute(),
        ]);
        $entry = $message->queueEntries()->create([
            'subscriber_id' => $this->phoneOnlyContact()->id,
            'status' => MessageQueueEntry::STATUS_PLANNED,
            'planned_at' => now()->subMinute(),
        ]);

        app(CronScheduleService::class)->processQueue();

        Queue::assertNotPushed(SendEmailJob::class);
        $this->assertSame(
            [MessageQueueEntry::STATUS_SKIPPED, Subscriber::NO_EMAIL_REASON],
            [$entry->refresh()->status, $entry->error_message]
        );
    }

    public function test_the_e_mail_job_sends_nothing_to_a_contact_without_an_address(): void
    {
        // Dispatched directly, past every gate
        $this->mailbox();
        $message = $this->autoresponder('email', ContactList::factory()->create(['user_id' => $this->user->id]));
        $subscriber = $this->phoneOnlyContact();
        $entry = $message->queueEntries()->create([
            'subscriber_id' => $subscriber->id,
            'status' => MessageQueueEntry::STATUS_QUEUED,
            'planned_at' => now(),
        ]);
        $providers = $this->mock(MailProviderService::class);
        $providers->shouldNotReceive('getProvider');

        (new SendEmailJob($message, $subscriber, null, $entry->id))
            ->handle($providers, app(PlaceholderService::class));

        $this->assertSame(
            [MessageQueueEntry::STATUS_SKIPPED, Subscriber::NO_EMAIL_REASON],
            [$entry->refresh()->status, $entry->error_message]
        );
    }

    // ---- Erasure -----------------------------------------------------------

    public function test_the_erasure_says_why_it_cannot_remove_a_contact_without_an_address(): void
    {
        // The erasure register, the blocklist and the cleanup all go by e-mail
        // address. Until they can go by phone number, nothing is half-erased.
        $subscriber = $this->phoneOnlyContact();

        $this->actingAs($this->user)
            ->from(route('subscribers.index'))
            ->post(route('subscribers.advanced-delete', $subscriber), ['gdpr_forget' => true])
            ->assertRedirect(route('subscribers.index'))
            ->assertSessionHas('error', fn (string $text) => str_contains($text, 'e-mail'));

        $this->assertNotNull($subscriber->fresh());
        $this->assertSame(1, $subscriber->contactLists()->count());
    }
}

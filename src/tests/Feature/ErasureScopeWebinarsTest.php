<?php

namespace Tests\Feature;

use App\Jobs\SendSmsJob;
use App\Models\ApiKey;
use App\Models\AutoWebinarChatScript;
use App\Models\CalendlyEvent;
use App\Models\CalendlyIntegration;
use App\Models\ContactList;
use App\Models\CrmContact;
use App\Models\ErasureRequest;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\MessageQueueEntry;
use App\Models\SmsProvider;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\Webinar;
use App\Models\WebinarAnalytic;
use App\Models\WebinarChatMessage;
use App\Models\WebinarChatReaction;
use App\Models\WebinarRegistration;
use App\Services\ErasureRequestService;
use App\Services\SubscriberErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Erasing a person removes their webinar data, Calendly bookings and the messages written to
 * them alone, and leaves other people and other accounts alone.
 */
class ErasureScopeWebinarsTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private const PHONE = '+48500100200';

    private User $other;

    private Subscriber $theirs;

    private User $owner;

    private User $member;

    private Subscriber $owners;

    private Subscriber $members;

    private Subscriber $jan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->theirs = $this->person($this->other, self::EMAIL);

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->owners = $this->person($this->owner, self::EMAIL);
        $this->members = $this->person($this->member, self::EMAIL);
        $this->jan = $this->person($this->owner, 'jan@example.com');
    }

    private function person(User $user, string $email): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email, 'phone' => self::PHONE]);
    }

    /** @return array<string, int> */
    private function erase(): array
    {
        return app(SubscriberErasureService::class)->eraseAddress($this->owner->id, self::EMAIL)['removed'];
    }

    private function webinar(User $user): Webinar
    {
        return Webinar::create(['user_id' => $user->id, 'name' => 'Demo', 'slug' => Str::random(20), 'type' => 'auto']);
    }

    private function registration(Webinar $webinar, ?Subscriber $subscriber, string $email): WebinarRegistration
    {
        return WebinarRegistration::create([
            'webinar_id' => $webinar->id,
            'subscriber_id' => $subscriber?->id,
            'email' => $email,
        ]);
    }

    private function chat(WebinarRegistration $registration, string $name, string $text, ?WebinarChatMessage $parent = null): WebinarChatMessage
    {
        return WebinarChatMessage::create([
            'webinar_id' => $registration->webinar_id,
            'registration_id' => $parent ? null : $registration->id,
            'sender_type' => $parent ? 'host' : 'attendee',
            'sender_name' => $name,
            'message' => $text,
            'parent_id' => $parent?->id,
        ]);
    }

    private function script(Webinar $webinar, string $name, string $text, ?WebinarChatMessage $source = null): AutoWebinarChatScript
    {
        return AutoWebinarChatScript::create([
            'webinar_id' => $webinar->id,
            'show_at_seconds' => 10,
            'sender_name' => $name,
            'message_text' => $text,
            'source_message_id' => $source?->id,
        ]);
    }

    private function booking(User $user, string $email, ?Subscriber $subscriber = null, ?CrmContact $contact = null): CalendlyEvent
    {
        $integration = CalendlyIntegration::create(['user_id' => $user->id, 'client_id' => 'id', 'client_secret' => 'secret']);

        return CalendlyEvent::create([
            'calendly_integration_id' => $integration->id,
            'user_id' => $user->id,
            'calendly_event_uri' => 'https://api.calendly.com/scheduled_events/' . Str::random(20),
            'invitee_email' => $email,
            'start_time' => now(),
            'end_time' => now()->addHour(),
            'subscriber_id' => $subscriber?->id,
            'crm_contact_id' => $contact?->id,
        ]);
    }

    private function message(User $user, bool $individual, Subscriber ...$recipients): Message
    {
        $message = Message::factory()->create(['user_id' => $user->id, 'is_individual' => $individual]);

        foreach ($recipients as $recipient) {
            $message->queueEntries()->create(['subscriber_id' => $recipient->id, 'status' => MessageQueueEntry::STATUS_SENT]);
        }

        return $message;
    }

    private function attachment(Message $message): MessageAttachment
    {
        $path = 'attachments/' . Str::random(20) . '.pdf';
        Storage::disk('local')->put($path, 'pdf');

        return MessageAttachment::create([
            'message_id' => $message->id,
            'user_id' => $message->user_id,
            'original_name' => 'offer.pdf',
            'stored_path' => $path,
            'size' => 3,
        ]);
    }

    private function assertStored(object ...$rows): void
    {
        foreach ($rows as $row) {
            $this->assertDatabaseHas($row->getTable(), ['id' => $row->getKey()]);
        }
    }

    private function assertGone(object ...$rows): void
    {
        foreach ($rows as $row) {
            $this->assertDatabaseMissing($row->getTable(), ['id' => $row->getKey()]);
        }
    }

    public function test_registrations_go_by_link_and_by_address(): void
    {
        $theirRegistration = $this->registration($this->webinar($this->other), $this->theirs, self::EMAIL);
        $theirUnlinked = $this->registration($this->webinar($this->other), null, self::EMAIL);
        $webinar = $this->webinar($this->owner);
        $jans = $this->registration($webinar, $this->jan, 'jan@example.com');
        $lookalike = $this->registration($webinar, null, 'ánna@example.com');
        $unlinked = $this->registration($webinar, null, ' Anna@Example.com ');
        $linked = $this->registration($this->webinar($this->member), $this->members, 'other-address@example.com');

        $removed = $this->erase();

        $this->assertSame(2, $removed['webinars']);
        $this->assertGone($unlinked, $linked);
        $this->assertStored($theirRegistration, $theirUnlinked, $jans, $lookalike);
    }

    public function test_chat_reactions_and_statistics_go_with_the_registration(): void
    {
        $webinar = $this->webinar($this->owner);
        $annas = $this->registration($webinar, $this->owners, self::EMAIL);
        $jans = $this->registration($webinar, $this->jan, 'jan@example.com');

        $rows = [];
        foreach ([$annas, $jans] as $registration) {
            $question = $this->chat($registration, 'Guest', 'When is the next one?');
            $rows[$registration->id] = [
                $question,
                $this->chat($registration, 'Host', 'On Monday', $question),
                WebinarChatReaction::create(['webinar_id' => $webinar->id, 'registration_id' => $registration->id]),
                WebinarAnalytic::create([
                    'webinar_id' => $webinar->id,
                    'registration_id' => $registration->id,
                    'event_type' => 'join',
                    'ip_address' => '10.0.0.1',
                ]),
            ];
        }

        $removed = $this->erase();

        $this->assertSame(1, $removed['webinars'], 'what the database removes by itself is not counted');
        $this->assertGone($annas, ...$rows[$annas->id]);
        $this->assertStored($jans, ...$rows[$jans->id]);
    }

    public function test_copies_of_the_chat_in_an_automatic_webinar_go_too(): void
    {
        $theirWebinar = $this->webinar($this->other);
        $theirScript = $this->script($theirWebinar, 'Anna', 'Great talk');
        $live = $this->webinar($this->owner);
        $auto = $this->webinar($this->member);
        $annas = $this->chat($this->registration($live, $this->owners, self::EMAIL), 'Anna', 'Great talk');
        $jans = $this->chat($this->registration($live, $this->jan, 'jan@example.com'), 'Jan', 'Great talk');

        $linked = $this->script($auto, 'Renamed', 'Edited', $annas);
        $copy = $this->script($auto, 'Anna', 'Great talk');
        $jansLinked = $this->script($auto, 'Anna', 'Great talk', $jans);
        $jansCopy = $this->script($auto, 'Jan', 'Great talk');
        $otherWords = $this->script($auto, 'Anna', 'great talk');

        $removed = $this->erase();

        // 1 registration, 2 scripts
        $this->assertSame(3, $removed['webinars']);
        $this->assertGone($linked, $copy);
        $this->assertStored($theirScript, $jansLinked, $jansCopy, $otherWords);
    }

    public function test_calendly_bookings_go_by_link_and_by_address(): void
    {
        $theirBooking = $this->booking($this->other, self::EMAIL, $this->theirs);
        $jans = $this->booking($this->owner, 'jan@example.com', $this->jan, CrmContact::createFromSubscriber($this->jan));
        $lookalike = $this->booking($this->owner, 'ánna@example.com');
        $contact = CrmContact::createFromSubscriber($this->owners);
        $contact->delete();

        $rows = [
            $this->booking($this->owner, 'ANNA@example.com'),
            $this->booking($this->member, 'work@example.com', $this->members),
            $this->booking($this->owner, 'private@example.com', contact: $contact),
            // Found all three ways, counted once
            $this->booking($this->owner, self::EMAIL, $this->owners, $contact),
        ];

        $removed = $this->erase();

        $this->assertSame(4, $removed['calendly']);
        $this->assertGone(...$rows);
        $this->assertStored($theirBooking, $jans, $lookalike);
    }

    public function test_an_email_sent_to_this_one_person_goes_with_its_attachment_rows(): void
    {
        Storage::fake('local');

        $theirMessage = $this->message($this->other, true, $this->theirs);
        $jans = $this->message($this->owner, true, $this->jan);
        $campaign = $this->message($this->owner, false, $this->owners, $this->jan);
        $onlyHerSoFar = $this->message($this->owner, false, $this->owners);
        $duplicate = $this->message($this->owner, true, $this->owners, $this->jan);
        $owners = $this->message($this->owner, true, $this->owners);
        $trashed = $this->message($this->member, true, $this->members);
        $trashed->delete();
        $attached = $this->attachment($owners);
        $kept = $this->attachment($campaign);

        $removed = $this->erase();

        $this->assertSame(2, $removed['messages']);
        $this->assertGone($owners, $trashed, $attached);
        $this->assertStored($theirMessage, $jans, $campaign, $onlyHerSoFar, $duplicate, $kept);
        // Files are not for the database transaction to remove
        Storage::disk('local')->assertExists($attached->stored_path);
    }

    public function test_a_message_with_an_audience_of_its_own_stays(): void
    {
        $listed = $this->message($this->owner, true, $this->owners);
        $listed->contactLists()->attach(ContactList::factory()->create(['user_id' => $this->owner->id]));

        $trashedList = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $onTrashedList = $this->message($this->owner, true, $this->owners);
        $onTrashedList->contactLists()->attach($trashedList);
        $trashedList->delete();

        $contact = CrmContact::createFromSubscriber($this->jan);
        $toContact = $this->message($this->owner, true, $this->owners);
        $toContact->crmContacts()->attach($contact);

        $trashedContact = CrmContact::createFromSubscriber($this->person($this->owner, 'ewa@example.com'));
        $toTrashedContact = $this->message($this->owner, true, $this->owners);
        $toTrashedContact->crmContacts()->attach($trashedContact);
        $trashedContact->delete();

        $removed = $this->erase();

        $this->assertSame(0, $removed['messages']);
        $this->assertStored($listed, $onTrashedList, $toContact, $toTrashedContact);
    }

    public function test_a_copy_made_after_the_script_was_edited_goes_too(): void
    {
        $auto = $this->webinar($this->owner);
        $annas = $this->chat($this->registration($auto, $this->owners, self::EMAIL), 'Anna', 'Great talk');

        $edited = $this->script($auto, 'Anna K.', 'Great talk, thank you', $annas);
        $copy = $this->script($auto, 'Anna K.', 'Great talk, thank you');
        $unrelated = $this->script($auto, 'Anna K.', 'Great talk');

        $this->erase();

        $this->assertGone($edited, $copy);
        $this->assertStored($unrelated);
    }

    public function test_a_person_known_only_by_address_is_erased(): void
    {
        $webinar = $this->webinar($this->owner);
        $registration = $this->registration($webinar, null, 'guest@example.com');
        $booking = $this->booking($this->owner, 'guest@example.com');
        $jans = $this->message($this->owner, true, $this->jan);

        $removed = app(SubscriberErasureService::class)->eraseAddress($this->owner->id, 'guest@example.com')['removed'];

        $this->assertSame(0, $removed['subscribers']);
        $this->assertSame(0, $removed['messages']);
        $this->assertGone($registration, $booking);
        $this->assertStored($jans, $this->jan);
    }

    private function smsKey(User $user): string
    {
        SmsProvider::create([
            'user_id' => $user->id,
            'name' => 'SMSAPI',
            'provider' => 'smsapi',
            'credentials' => Crypt::encryptString('{"token":"test"}'),
            'is_active' => true,
            'is_default' => true,
        ]);

        return ApiKey::generate($user->id, 'SMS', ['sms:read', 'sms:write'])['key'];
    }

    private function sendSms(string $key, Subscriber $subscriber): Message
    {
        $id = $this->withHeaders(['Authorization' => "Bearer {$key}"])
            ->postJson('/api/v1/sms/send', ['subscriber_id' => $subscriber->id, 'message' => 'Your code is 1234'])
            ->assertStatus(202)
            ->json('data.id');

        return Message::findOrFail($id);
    }

    public function test_a_single_sms_from_the_api_can_be_erased(): void
    {
        Http::fake(['*' => Http::response(['count' => 1, 'list' => [['id' => 'sms-1', 'points' => 0.16]]])]);

        $theirs = $this->sendSms($this->smsKey($this->other), $this->theirs);
        $key = $this->smsKey($this->owner);
        $jans = $this->sendSms($key, $this->jan);
        $annas = $this->sendSms($key, $this->owners);

        $this->withHeaders(['Authorization' => "Bearer {$key}"])
            ->getJson("/api/v1/sms/status/{$annas->id}")
            ->assertJsonPath('data.stats.sent', 1)
            ->assertJsonPath('data.stats.pending', 0);

        $removed = $this->erase();

        $this->assertSame(1, $removed['messages']);
        $this->assertGone($annas);
        $this->assertStored($theirs, $jans);
    }

    public function test_a_single_sms_from_the_api_is_sent_once(): void
    {
        Queue::fake();

        $message = $this->sendSms($this->smsKey($this->owner), $this->owners);
        $entry = $message->queueEntries()->sole();

        $this->travel(config('netsendo.email.stuck_queued_minutes') + 1)->minutes();
        $this->artisan('cron:process-sms-queue')->assertSuccessful();

        Queue::assertPushed(SendSmsJob::class, 1);
        Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job) => $job->queueEntryId === $entry->id);
        $this->assertSame(MessageQueueEntry::STATUS_QUEUED, $entry->fresh()->status);
    }

    public function test_the_preview_counts_what_the_erasure_then_removes(): void
    {
        $webinar = $this->webinar($this->owner);
        $question = $this->chat($this->registration($webinar, $this->owners, self::EMAIL), 'Anna', 'Hello');
        $this->script($webinar, 'Anna', 'Hello', $question);
        $this->script($webinar, 'Anna', 'Hello');
        $this->booking($this->owner, self::EMAIL);
        $this->message($this->member, true, $this->members)->delete();
        $request = ErasureRequest::create([
            'user_id' => $this->owner->id,
            'email' => self::EMAIL,
            'source' => ErasureRequest::SOURCE_MANUAL,
            'status' => ErasureRequest::STATUS_OPEN,
            'requested_at' => now(),
        ]);

        $counted = app(ErasureRequestService::class)->preview($request)['counts'];

        $this->assertSame(
            ['subscribers' => 2, 'crm' => 0, 'messages' => 1, 'forms' => 0, 'webinars' => 3,
                'calendly' => 1, 'tracking' => 0, 'automations' => 0, 'cards' => 0],
            $counted,
        );
        $this->assertSame($counted, $this->erase());
    }
}

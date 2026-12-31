<?php

namespace Tests\Feature;

use App\Models\AutomationRule;
use App\Models\CalendlyEvent;
use App\Models\CalendlyIntegration;
use App\Models\CardIntelAction;
use App\Models\CardIntelExtraction;
use App\Models\CardIntelScan;
use App\Models\ContactIntelligenceRecord;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\CrmStage;
use App\Models\CrmTask;
use App\Models\GoogleIntegration;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\MessageQueueEntry;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\UserCalendarConnection;
use App\Models\UserZoomConnection;
use App\Models\Webinar;
use App\Models\WebinarRegistration;
use App\Services\Automation\AutomationService;
use App\Services\Erasure\ErasureScope;
use App\Services\SubscriberErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Erasing a person removes their CRM tasks and scanned business cards, and names what has to
 * be removed outside the database afterwards.
 */
class ErasureScopeCrmTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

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

    private function person(User $user, string $email, ?string $phone = null): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => $email, 'phone' => $phone]);
    }

    /** @return array<string, int> */
    private function erase(): array
    {
        return app(SubscriberErasureService::class)->eraseAddress($this->owner->id, self::EMAIL)['removed'];
    }

    /** @return array<string, mixed> */
    private function leftovers(): array
    {
        return ErasureScope::forPerson($this->owner->id, self::EMAIL)->leftovers();
    }

    private function task(User $user, ?CrmContact $contact, array $attributes = []): CrmTask
    {
        return CrmTask::create($attributes + [
            'user_id' => $user->id,
            'crm_contact_id' => $contact?->id,
            'title' => 'Call',
        ]);
    }

    private function deal(CrmContact $contact): CrmDeal
    {
        $pipeline = CrmPipeline::create(['user_id' => $contact->user_id, 'name' => 'Sales']);

        return CrmDeal::create([
            'user_id' => $contact->user_id,
            'crm_pipeline_id' => $pipeline->id,
            'crm_stage_id' => CrmStage::create(['crm_pipeline_id' => $pipeline->id, 'name' => 'New'])->id,
            'crm_contact_id' => $contact->id,
            'name' => 'Licence',
        ]);
    }

    private function booking(User $user, string $email, CrmTask $task): CalendlyEvent
    {
        $integration = CalendlyIntegration::create(['user_id' => $user->id, 'client_id' => 'id', 'client_secret' => 'secret']);

        return CalendlyEvent::create([
            'calendly_integration_id' => $integration->id,
            'user_id' => $user->id,
            'calendly_event_uri' => 'https://api.calendly.com/scheduled_events/'.Str::random(20),
            'invitee_email' => $email,
            'start_time' => now(),
            'end_time' => now()->addHour(),
            'crm_task_id' => $task->id,
        ]);
    }

    /** A scan as the OCR leaves it; without fields it has no reading at all. */
    private function scan(User $user, ?array $fields): CardIntelScan
    {
        $path = "cardintel/{$user->id}/".Str::random(20).'.jpg';
        Storage::disk('public')->put($path, 'photo');
        $scan = CardIntelScan::create(['user_id' => $user->id, 'file_path' => $path]);

        if ($fields !== null) {
            CardIntelExtraction::create(['scan_id' => $scan->id, 'fields_json' => $fields, 'confidence_json' => []]);
        }

        return $scan;
    }

    private function record(User $user, string $key, array $profile, CardIntelScan ...$scans): ContactIntelligenceRecord
    {
        $latest = array_pop($scans);

        return ContactIntelligenceRecord::create([
            'user_id' => $user->id,
            'contact_key' => $key,
            'latest_scan_id' => $latest?->id,
            'merged_profile_json' => $profile,
            'timeline_json' => array_map(
                fn (CardIntelScan $scan) => ['type' => 'scan_added', 'data' => ['scan_id' => $scan->id]],
                $scans,
            ),
        ]);
    }

    /** The task an automation rule creates for a subscriber, logged as the rule engine logs it. */
    private function automatedTask(Subscriber $subscriber): CrmTask
    {
        $rule = AutomationRule::factory()->create([
            'user_id' => $subscriber->user_id,
            'actions' => [['type' => 'crm_create_task', 'config' => ['title' => 'Call '.$subscriber->email]]],
        ]);

        app(AutomationService::class)->executeRule($rule, $subscriber, ['user_id' => $subscriber->user_id], 'tag_added');

        return CrmTask::latest('id')->firstOrFail();
    }

    private function connectServices(User $user): void
    {
        $integration = GoogleIntegration::create(['user_id' => $user->id, 'name' => 'App', 'client_id' => 'id', 'client_secret' => 'secret']);

        UserCalendarConnection::create([
            'user_id' => $user->id,
            'google_integration_id' => $integration->id,
            'access_token' => 'token',
            'refresh_token' => 'token',
            'token_expires_at' => now()->addHour(),
            'is_active' => true,
        ]);
        UserZoomConnection::create([
            'user_id' => $user->id,
            'access_token' => Crypt::encryptString('token'),
            'token_expires_at' => now()->addHour(),
            'is_active' => true,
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

    public function test_tasks_of_the_contact_go_and_deals_stay(): void
    {
        $theirContact = CrmContact::createFromSubscriber($this->theirs);
        $theirTask = $this->task($this->other, $theirContact);
        $contact = CrmContact::createFromSubscriber($this->owners);
        $deal = $this->deal($contact);
        $annas = $this->task($this->owner, $contact, ['crm_deal_id' => $deal->id]);
        $members = $this->task($this->member, CrmContact::createFromSubscriber($this->members));
        $jans = $this->task($this->owner, CrmContact::createFromSubscriber($this->jan));
        $dealOnly = $this->task($this->owner, null, ['crm_deal_id' => $deal->id]);

        $removed = $this->erase();

        $this->assertSame(2, $removed['crm']);
        $this->assertGone($annas, $members);
        $this->assertStored($theirTask, $jans, $dealOnly, $deal);
        $this->assertNull($deal->fresh()->crm_contact_id);
        $this->assertSame($theirContact->id, $theirTask->fresh()->crm_contact_id);
    }

    public function test_a_task_created_from_the_persons_booking_goes_without_a_contact(): void
    {
        $theirTask = $this->task($this->other, null);
        $this->booking($this->other, self::EMAIL, $theirTask);
        $annas = $this->task($this->owner, null);
        $this->booking($this->owner, 'ANNA@example.com', $annas);
        $jans = $this->task($this->owner, null);
        $this->booking($this->owner, 'jan@example.com', $jans);

        $removed = $this->erase();

        $this->assertSame(1, $removed['crm']);
        $this->assertGone($annas);
        $this->assertStored($theirTask, $jans);
    }

    public function test_another_accounts_task_on_the_persons_contact_stays(): void
    {
        $contact = CrmContact::createFromSubscriber($this->owners);
        // The task form accepts the id of any contact
        $theirTask = $this->task($this->other, $contact, ['zoom_meeting_id' => '999']);

        $left = $this->leftovers();
        $removed = $this->erase();

        $this->assertSame([], $left['task_ids']);
        $this->assertSame([], $left['outside']);
        $this->assertSame(0, $removed['crm']);
        $this->assertStored($theirTask);
        $this->assertNull($theirTask->fresh()->crm_contact_id);
    }

    public function test_a_booked_task_moved_to_another_person_stays(): void
    {
        $moved = $this->task($this->owner, CrmContact::createFromSubscriber($this->jan));
        $this->booking($this->owner, self::EMAIL, $moved);

        $left = $this->leftovers();
        $removed = $this->erase();

        $this->assertSame([], $left['task_ids']);
        $this->assertSame(0, $removed['crm']);
        $this->assertStored($moved);
    }

    public function test_a_task_an_automation_made_for_the_person_goes_without_a_contact(): void
    {
        $theirTask = $this->automatedTask($this->theirs);
        $annas = $this->automatedTask($this->owners);
        $members = $this->automatedTask($this->members);
        $jans = $this->automatedTask($this->jan);
        $moved = $this->automatedTask($this->owners);
        $moved->update(['crm_contact_id' => CrmContact::createFromSubscriber($this->jan)->id]);

        $left = $this->leftovers();
        $removed = $this->erase();

        $this->assertEqualsCanonicalizing([$annas->id, $members->id], $left['task_ids']);
        $this->assertSame(2, $removed['crm']);
        $this->assertGone($annas, $members);
        $this->assertStored($theirTask, $jans, $moved);
    }

    public function test_a_record_under_a_misread_address_goes_when_all_its_scans_are_the_persons(): void
    {
        Storage::fake('public');
        $misread = 'email:'.md5('anna@examp1e.com');

        $first = $this->scan($this->owner, ['email' => self::EMAIL]);
        $second = $this->scan($this->owner, ['email' => self::EMAIL]);
        $record = $this->record($this->owner, $misread, ['email' => 'anna@examp1e.com'], $first, $second);

        $shared = $this->scan($this->member, ['email' => self::EMAIL]);
        $jans = $this->scan($this->member, ['email' => 'jan@example.com']);
        $mixed = $this->record($this->member, $misread, [], $jans, $shared);

        $linkedScan = $this->scan($this->owner, ['email' => self::EMAIL]);
        $linked = $this->record($this->owner, 'phone:'.md5('1'), [], $linkedScan);
        $linked->update(['crm_contact_id' => CrmContact::createFromSubscriber($this->jan)->id]);

        $this->erase();

        $this->assertGone($record, $first, $second, $shared, $linkedScan);
        $this->assertStored($mixed, $jans, $linked);
    }

    public function test_no_outside_service_is_called_inside_the_erasure(): void
    {
        Http::fake();
        $this->connectServices($this->owner);
        $task = $this->task($this->owner, CrmContact::createFromSubscriber($this->owners), [
            'google_calendar_event_id' => 'event-1',
            'zoom_meeting_id' => '555',
        ]);

        app(SubscriberErasureService::class)->eraseAddress($this->owner->id, self::EMAIL);

        $this->assertGone($task);
        Http::assertNothingSent();
    }

    public function test_the_leftovers_name_the_events_meetings_and_files(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $this->task($this->other, CrmContact::createFromSubscriber($this->theirs), ['zoom_meeting_id' => '999']);
        $this->scan($this->other, ['email' => self::EMAIL]);
        $contact = CrmContact::createFromSubscriber($this->owners);
        $contact->delete();
        $synced = $this->task($this->owner, $contact, ['google_calendar_event_id' => 'event-1']);
        $meeting = $this->task($this->member, null, ['zoom_meeting_id' => '555']);
        $this->booking($this->member, self::EMAIL, $meeting);
        $plain = $this->task($this->owner, $contact);
        $this->members->delete();
        $card = $this->scan($this->owner, ['email' => self::EMAIL]);
        $message = Message::factory()->create(['user_id' => $this->owner->id, 'is_individual' => true]);
        $message->queueEntries()->create(['subscriber_id' => $this->owners->id, 'status' => MessageQueueEntry::STATUS_SENT]);
        MessageAttachment::create([
            'message_id' => $message->id,
            'user_id' => $this->owner->id,
            'original_name' => 'offer.pdf',
            'stored_path' => 'attachments/offer.pdf',
            'size' => 3,
        ]);

        $left = $this->leftovers();

        $this->assertSame(
            ['subscriber_ids', 'contact_ids', 'task_ids', 'message_ids', 'registration_ids', 'reaction_item_ids', 'phones', 'outside', 'files'],
            array_keys($left),
        );
        $this->assertEqualsCanonicalizing([$this->owners->id, $this->members->id], $left['subscriber_ids']);
        $this->assertSame([$contact->id], $left['contact_ids']);
        $this->assertEqualsCanonicalizing([$synced->id, $meeting->id, $plain->id], $left['task_ids']);
        $this->assertSame([$message->id], $left['message_ids']);
        $this->assertEqualsCanonicalizing([
            ['task_id' => $synced->id, 'user_id' => $this->owner->id, 'calendar_event_id' => 'event-1', 'calendar_id' => null, 'zoom_meeting_id' => null],
            ['task_id' => $meeting->id, 'user_id' => $this->member->id, 'calendar_event_id' => null, 'calendar_id' => null, 'zoom_meeting_id' => '555'],
        ], $left['outside']);
        $this->assertEqualsCanonicalizing([
            ['disk' => 'public', 'path' => $card->file_path],
            ['disk' => 'local', 'path' => 'attachments/offer.pdf'],
        ], $left['files']);
        // Stored as JSON for the job that runs after the erasure
        $this->assertSame($left, json_decode(json_encode($left), true));
    }

    public function test_the_leftovers_give_the_persons_phone_numbers_as_digits(): void
    {
        $this->theirs->update(['phone' => '+48 111 111 111']);
        $this->jan->update(['phone' => '+48 222 222 222']);
        $this->owners->update(['phone' => '+48 500-100-200']);
        $this->members->update(['phone' => '48500100200']);
        // One webinar each: an address registers once
        foreach (['(600) 700 800', '12345', null] as $phone) {
            $webinar = Webinar::create(['user_id' => $this->owner->id, 'name' => 'Demo', 'slug' => Str::random(20), 'type' => 'auto']);
            WebinarRegistration::create(['webinar_id' => $webinar->id, 'email' => self::EMAIL, 'phone' => $phone]);
        }

        $this->assertEqualsCanonicalizing(['48500100200', '600700800'], $this->leftovers()['phones']);
    }

    public function test_card_scans_go_with_their_rows_and_a_scan_of_another_person_stays(): void
    {
        Storage::fake('public');

        $theirScan = $this->scan($this->other, ['email' => self::EMAIL]);
        $theirRecord = $this->record($this->other, 'email:'.md5(self::EMAIL), ['email' => self::EMAIL], $theirScan);

        $loose = $this->scan($this->owner, ['email' => ' Anna@Example.com ']);
        $action = CardIntelAction::createForScan($loose, CardIntelAction::TYPE_ADD_CRM);
        $unread = $this->scan($this->owner, null);
        $nameOnly = $this->scan($this->owner, ['first_name' => 'Anna', 'email' => null]);
        $jansOnHerRecord = $this->scan($this->owner, ['email' => 'jan@example.com']);
        $byKey = $this->record($this->owner, 'email:'.md5(self::EMAIL), [], $unread, $jansOnHerRecord, $nameOnly);

        $byContact = $this->record(
            $this->owner,
            'phone:'.md5('48500100200'),
            ['phone' => '+48500100200'],
            $this->scan($this->owner, ['phone' => '+48500100200']),
        );
        $byContact->update(['crm_contact_id' => CrmContact::createFromSubscriber($this->owners)->id]);
        $byProfile = $this->record($this->member, 'phone:'.md5('1'), ['email' => 'ANNA@example.com']);

        $jans = $this->scan($this->owner, ['phone' => '+48222222222']);
        $jansRecord = $this->record($this->owner, 'email:'.md5('jan@example.com'), ['email' => 'jan@example.com'], $jans);
        $lookalike = $this->scan($this->owner, ['email' => 'ánna@example.com']);
        $lookalikeRecord = $this->record($this->owner, 'email:'.md5('ánna@example.com'), ['email' => 'ánna@example.com'], $lookalike);
        $unreadOfNobody = $this->scan($this->owner, null);

        $contactScan = $byContact->latestScan;
        $files = [$loose->file_path, $unread->file_path];

        $removed = $this->erase();

        // 4 scans and 3 records
        $this->assertSame(7, $removed['cards']);
        $this->assertGone($loose, $unread, $nameOnly, $contactScan, $byKey, $byContact, $byProfile, $action);
        $this->assertDatabaseMissing('cardintel_extractions', ['scan_id' => $loose->id]);
        $this->assertStored($theirScan, $theirRecord, $jansOnHerRecord, $jans, $jansRecord, $lookalike, $lookalikeRecord, $unreadOfNobody);
        $this->assertDatabaseHas('cardintel_extractions', ['scan_id' => $theirScan->id]);
        // Files are not for the database transaction to remove
        Storage::disk('public')->assertExists($files);
    }

    public function test_the_preview_counts_the_tasks_and_cards_the_erasure_then_removes(): void
    {
        Storage::fake('public');
        $contact = CrmContact::createFromSubscriber($this->owners);
        $contact->logActivity('note', 'Met at a fair');
        $this->booking($this->owner, self::EMAIL, $this->task($this->owner, $contact));
        $this->record($this->owner, 'email:'.md5(self::EMAIL), [], $this->scan($this->owner, ['email' => self::EMAIL]));

        $counted = ErasureScope::forPerson($this->owner->id, self::EMAIL)->counts();

        $this->assertSame(2, $counted['crm']);
        $this->assertSame(2, $counted['cards']);
        $this->assertSame($counted, $this->erase());
    }
}

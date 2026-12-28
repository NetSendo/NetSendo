<?php

namespace Tests\Feature;

use App\Jobs\SweepErasedPerson;
use App\Models\AutoWebinarChatScript;
use App\Models\CalendlyEvent;
use App\Models\CalendlyIntegration;
use App\Models\CardIntelScan;
use App\Models\ContactIntelligenceRecord;
use App\Models\CrmTask;
use App\Models\ErasureRequest;
use App\Models\GoogleIntegration;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Models\UserCalendarConnection;
use App\Models\Webinar;
use App\Models\WebinarChatMessage;
use App\Models\WebinarRegistration;
use App\Services\Erasure\ContentSweep;
use App\Services\ErasureRequestService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * People erased before the register existed are entered into it by a migration, and the
 * background clean-up removes what can still be matched by their address. Another account
 * holds the same person, blocked the same way.
 */
class EarlierErasuresTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private const PHONE = '600100200';

    private User $other;

    private User $owner;

    private User $member;

    /** When the person was erased, before there was a register */
    private CarbonInterface $erased;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Http::fake();

        $this->other = User::factory()->create();
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->erased = now()->toImmutable()->subMonths(2)->startOfSecond();
    }

    private function blocked(User $user, ?CarbonInterface $at = null, string $reason = 'gdpr_erasure', string $email = self::EMAIL): void
    {
        SuppressionList::create([
            'user_id' => $user->id,
            'email' => $email,
            'reason' => $reason,
            'suppressed_at' => $at ?? $this->erased,
        ]);
    }

    private function register(): void
    {
        (require database_path('migrations/2026_12_28_130000_register_earlier_erasures.php'))->up();
    }

    /** What the scheduler does a few minutes later */
    private function resume(): void
    {
        $this->travel(6)->minutes();
        $this->artisan('gdpr:resume-sweeps')->assertSuccessful();
    }

    private function entry(): ErasureRequest
    {
        return ErasureRequest::where('user_id', $this->owner->id)->sole();
    }

    private function subscriber(User $user): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => self::EMAIL, 'phone' => self::PHONE]);
    }

    /** @template T of object @return T */
    private function at(CarbonInterface $time, \Closure $make): mixed
    {
        $now = now();
        $this->travelTo($time);
        $made = $make();
        $this->travelTo($now);

        return $made;
    }

    private function webinar(User $user): Webinar
    {
        return Webinar::create(['user_id' => $user->id, 'name' => 'Demo', 'slug' => Str::random(20), 'type' => 'auto']);
    }

    private function registration(User $user): WebinarRegistration
    {
        return WebinarRegistration::create([
            'webinar_id' => $this->webinar($user)->id, 'email' => self::EMAIL, 'phone' => self::PHONE,
        ]);
    }

    /** A script made from what the person said in the chat */
    private function script(WebinarRegistration $registration): AutoWebinarChatScript
    {
        $message = WebinarChatMessage::create([
            'webinar_id' => $registration->webinar_id,
            'registration_id' => $registration->id,
            'sender_type' => 'attendee',
            'sender_name' => 'Anna',
            'message' => 'Hello',
        ]);

        return AutoWebinarChatScript::create([
            'webinar_id' => $registration->webinar_id,
            'show_at_seconds' => 10,
            'sender_name' => 'Anna',
            'message_text' => 'Hello',
            'source_message_id' => $message->id,
        ]);
    }

    private function booking(User $user, ?CrmTask $task = null): CalendlyEvent
    {
        $integration = CalendlyIntegration::create(['user_id' => $user->id, 'client_id' => 'id', 'client_secret' => 'secret']);

        return CalendlyEvent::create([
            'calendly_integration_id' => $integration->id,
            'user_id' => $user->id,
            'calendly_event_uri' => 'https://api.calendly.com/scheduled_events/'.Str::random(20),
            'invitee_email' => self::EMAIL,
            'start_time' => now(),
            'end_time' => now()->addHour(),
            'crm_task_id' => $task?->id,
        ]);
    }

    /** The task a booking made, with no contact and an event in the calendar */
    private function task(User $user): CrmTask
    {
        return CrmTask::create([
            'user_id' => $user->id,
            'owner_id' => $user->id,
            'title' => 'Meeting',
            'google_calendar_event_id' => 'event-'.$user->id,
            'google_calendar_id' => 'work',
        ]);
    }

    private function connectCalendar(User $user): void
    {
        $integration = GoogleIntegration::create(['user_id' => $user->id, 'name' => 'App', 'client_id' => 'id', 'client_secret' => 'secret']);

        UserCalendarConnection::create([
            'user_id' => $user->id,
            'google_integration_id' => $integration->id,
            'access_token' => 'token',
            'refresh_token' => 'token',
            'token_expires_at' => now()->addDay(),
            'calendar_id' => 'primary',
            'is_active' => true,
            'auto_sync_tasks' => true,
        ]);
    }

    private function scan(User $user): CardIntelScan
    {
        $path = 'cards/'.Str::random(20).'.jpg';
        Storage::disk('public')->put($path, 'scan');
        $scan = CardIntelScan::create(['user_id' => $user->id, 'file_path' => $path]);
        $scan->extraction()->create(['fields_json' => ['email' => self::EMAIL], 'confidence_json' => []]);

        return $scan;
    }

    private function card(User $user, CardIntelScan $scan): ContactIntelligenceRecord
    {
        return ContactIntelligenceRecord::create([
            'user_id' => $user->id,
            'contact_key' => ContactIntelligenceRecord::createContactKey(self::EMAIL, null),
            'latest_scan_id' => $scan->id,
            'merged_profile_json' => ['email' => self::EMAIL],
        ]);
    }

    private function notification(User $user): int
    {
        return DB::table('notifications')->insertGetId([
            'user_id' => $user->id, 'title' => 'Note', 'message' => self::EMAIL, 'created_at' => now(),
        ]);
    }

    /** @return array<int, object> one row of each kind the address still finds */
    private function traces(User $user): array
    {
        $registration = $this->registration($user);
        $task = $this->task($user);
        $scan = $this->scan($user);

        return [
            $registration,
            $this->script($registration),
            $task,
            $this->booking($user, $task),
            $scan,
            $this->card($user, $scan),
        ];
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

    public function test_an_earlier_erasure_is_registered_as_done_and_its_traces_go(): void
    {
        $before = $this->erased->subDay();
        $theirs = $this->at($before, fn () => $this->traces($this->other));
        $theirNote = $this->at($before, fn () => $this->notification($this->other));
        $mine = $this->at($before, fn () => $this->traces($this->member));
        $note = $this->at($before, fn () => $this->notification($this->owner));
        $this->blocked($this->owner);
        $this->connectCalendar($this->member);

        $this->register();

        $entry = $this->entry();
        $this->assertSame(['completed', 'earlier', self::EMAIL], [$entry->status, $entry->source, $entry->email]);
        foreach ([$entry->requested_at, $entry->completed_at, $entry->cutoff_at] as $date) {
            $this->assertEquals($this->erased, $date);
        }

        $this->resume();
        // The event of the booking's task is found by this run; with a queue it queues the next
        // one itself, without it the command does
        $this->resume();

        $this->assertGone(...$mine);
        $this->assertDatabaseMissing('notifications', ['id' => $note]);
        $this->assertStored(...$theirs);
        $this->assertDatabaseHas('notifications', ['id' => $theirNote]);
        Storage::disk('public')->assertMissing($mine[4]->file_path);
        Storage::disk('public')->assertExists($theirs[4]->file_path);

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/events/event-'.$this->member->id));
        $entry = $this->entry();
        $this->assertSame('completed', $entry->status);
        $this->assertNotNull($entry->logs_cleaned_at);
        $this->assertEquals(
            ['subscribers' => 0, 'crm' => 1, 'webinars' => 2, 'calendly' => 1, 'cards' => 2, 'logs' => 1],
            array_filter($entry->removed_counts) + ['subscribers' => 0],
        );
    }

    public function test_what_came_after_the_earlier_erasure_stays(): void
    {
        $after = $this->erased->addDay();
        $later = $this->at($after, fn () => $this->traces($this->owner));
        $note = $this->at($after, fn () => $this->notification($this->owner));
        // A card saved before, which has taken a newer scan since
        $old = $this->at($this->erased->subDay(), fn () => $this->scan($this->owner));
        $card = $this->at($this->erased->subDay(), fn () => $this->card($this->member, $old));
        $new = $this->at($after, fn () => $this->scan($this->member));
        $card->update(['latest_scan_id' => $new->id]);
        $this->blocked($this->owner);
        $this->register();

        $this->resume();

        $this->assertStored(...$later);
        $this->assertStored($card, $new);
        $this->assertGone($old);
        $this->assertDatabaseHas('notifications', ['id' => $note]);
        $this->assertNotNull($this->entry()->logs_cleaned_at);
    }

    public function test_a_person_still_in_the_account_waits_for_the_owner_and_loses_nothing(): void
    {
        $this->travelTo(now()->startOfSecond());
        $subscriber = $this->subscriber($this->member);
        $subscriber->delete();
        $traces = $this->at($this->erased->subDay(), fn () => $this->traces($this->owner));
        $this->blocked($this->owner);

        $this->register();

        $entry = $this->entry();
        $this->assertSame(['open', 'earlier'], [$entry->status, $entry->source]);
        $this->assertNull($entry->completed_at);
        $this->assertEquals($this->erased, $entry->cutoff_at);
        $this->assertEquals(now()->addMonthNoOverflow(), $entry->dueAt());

        $this->resume();
        SweepErasedPerson::dispatchSync($entry->id, 0);

        $this->assertStored(...$traces);
        $this->assertSame('open', $this->entry()->status);
    }

    public function test_a_person_found_only_by_the_full_check_goes_back_to_open(): void
    {
        $subscriber = $this->subscriber($this->member);
        DB::table('subscribers')->where('id', $subscriber->id)->update(['email' => ' Anna@example.com']);
        $traces = $this->at($this->erased->subDay(), fn () => $this->traces($this->owner));
        $this->blocked($this->owner);
        $this->register();
        $this->assertSame('completed', $this->entry()->status);

        $this->travelTo(now()->addDay()->startOfSecond());
        $expected = now()->addMinutes(6);
        $this->resume();

        $entry = $this->entry();
        $this->assertSame(['open', 'earlier'], [$entry->status, $entry->source]);
        $this->assertNull($entry->completed_at);
        $this->assertNull($entry->removed_counts);
        $this->assertEquals($expected, $entry->requested_at);
        $this->assertEquals($this->erased, $entry->cutoff_at);
        $this->assertStored(...$traces);
    }

    public function test_an_earlier_entry_waits_while_another_request_for_the_address_is_open(): void
    {
        $traces = $this->at($this->erased->subDay(), fn () => $this->traces($this->owner));
        $this->blocked($this->owner);
        $this->register();
        // The person has signed up again and asked to be erased before the clean-up began
        app(ErasureRequestService::class)->recordRequest($this->subscriber($this->owner));

        $this->resume();

        $this->assertStored(...$traces);
        $this->assertSame(
            ['awaiting_confirmation', 'completed'],
            ErasureRequest::where('user_id', $this->owner->id)->orderBy('status')->pluck('status')->all(),
        );
    }

    public function test_an_address_blocked_for_the_owner_and_a_member_is_one_entry_with_the_first_date(): void
    {
        $this->blocked($this->member, $this->erased->addWeek());
        $this->blocked($this->owner, $this->erased->addMonth(), email: ' Anna@Example.com ');
        $this->blocked($this->other, $this->erased->subYear());

        $this->register();

        $this->assertEquals($this->erased->addWeek(), $this->entry()->cutoff_at);
        $this->assertSame(self::EMAIL, $this->entry()->email);
        $this->assertSame(2, ErasureRequest::count());
    }

    public function test_another_reason_on_the_blocklist_registers_nothing(): void
    {
        $this->blocked($this->owner, reason: 'unsubscribed');

        $this->register();

        $this->assertSame(0, ErasureRequest::count());
    }

    public function test_an_address_already_in_the_register_is_left_as_it_is(): void
    {
        app(ErasureRequestService::class)->addManual($this->owner, self::EMAIL);
        $this->blocked($this->member);

        $this->register();

        $this->assertSame(['manual', null], [$this->entry()->source, $this->entry()->cutoff_at]);
    }

    public function test_the_migration_deletes_nothing_and_can_run_twice(): void
    {
        Queue::fake();
        $this->subscriber($this->other);
        $this->at($this->erased->subDay(), fn () => $this->traces($this->owner));
        $this->blocked($this->owner);
        $this->blocked($this->owner, email: 'jan@example.com');
        $this->blocked($this->other);
        $count = fn () => collect([
            'subscribers', 'suppression_list', 'webinar_registrations', 'calendly_events', 'crm_tasks',
            'cardintel_scans', 'contact_intelligence_records', 'jobs',
        ])->map(fn (string $table) => DB::table($table)->count())->all();
        $before = $count();

        $this->register();
        $entries = ErasureRequest::orderBy('id')->get()->toArray();
        $this->register();

        $this->assertSame($before, $count());
        $this->assertSame($entries, ErasureRequest::orderBy('id')->get()->toArray());
        $this->assertCount(3, $entries);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_erasing_an_open_earlier_entry_forgets_the_old_date(): void
    {
        $this->subscriber($this->owner);
        $this->blocked($this->owner);
        $this->register();
        $between = $this->at($this->erased->addDay(), fn () => $this->notification($this->owner));
        config(['queue.default' => 'database']);

        app(ErasureRequestService::class)->erase($this->entry(), $this->owner);

        $this->assertSame(['completed', null], [$this->entry()->status, $this->entry()->cutoff_at]);

        // Signing up again now is their right: the entry does not go back to the owner
        $this->travel(1)->minutes();
        $again = $this->subscriber($this->owner);
        SweepErasedPerson::dispatchSync($this->entry()->id, $this->entry()->sweep_run);

        $this->assertSame('completed', $this->entry()->status);
        $this->assertNotNull($this->entry()->logs_cleaned_at);
        $this->assertStored($again);
        $this->assertDatabaseMissing('notifications', ['id' => $between]);
    }

    public function test_a_confirmation_by_the_person_forgets_the_old_date(): void
    {
        $this->subscriber($this->owner);
        $this->blocked($this->owner);
        $this->register();
        config(['queue.default' => 'database']);

        app(ErasureRequestService::class)->completeByPerson($this->entry());

        $this->assertSame(['completed', null], [$this->entry()->status, $this->entry()->cutoff_at]);
    }

    public function test_what_slipped_in_before_an_erasure_goes_once_and_what_came_after_stays(): void
    {
        $subscriber = $this->subscriber($this->owner);
        config(['queue.default' => 'database']);
        $request = app(ErasureRequestService::class)->completeFromPanel($subscriber, $this->owner);
        // Saved in the moment the erasure took its lock: the subscriber was not found by it
        $slipped = $this->at($request->completed_at, fn () => $this->traces($this->member));
        $this->travel(1)->minutes();
        $again = [$this->subscriber($this->owner), ...$this->traces($this->owner)];

        SweepErasedPerson::dispatchSync($request->id, (int) $request->fresh()->sweep_run);

        $this->assertGone(...$slipped);
        $this->assertStored(...$again);
        $entry = $this->entry();
        $this->assertSame('completed', $entry->status);
        $this->assertSame([1, 2, 1, 1, 2], array_map(
            fn (string $area) => $entry->removed_counts[$area],
            ['subscribers', 'webinars', 'calendly', 'crm', 'cards'],
        ));
    }

    public function test_what_the_address_alone_finds_is_saved_for_the_rest_of_the_clean_up(): void
    {
        $this->blocked($this->owner);
        [, , $task, , $scan] = $this->at($this->erased->subDay(), fn () => $this->traces($this->owner));
        $this->register();
        $entry = $this->entry();
        $state = [
            'outside' => [], 'refused' => [], 'files' => [], 'cursor' => [], 'attempts' => 2,
            'retry_at' => now()->addHour()->getTimestamp(), 'phones' => ['700800900'],
        ];
        $entry->update(['sweep_state' => $state]);

        // One batch: the address-only step, before any table
        $after = app(ContentSweep::class)->run($entry, $state, 0);

        $this->assertSame(['step' => 'notifications'], $after['cursor']);
        $this->assertSame([$task->id], $after['task_ids']);
        $this->assertSame(['700800900', self::PHONE], $after['phones']);
        $this->assertSame([['disk' => 'public', 'path' => $scan->file_path]], $after['files']);
        $this->assertSame(['event-'.$this->owner->id], array_column($after['outside'], 'calendar_event_id'));
        $this->assertSame([0, 0], [$after['attempts'], $after['retry_at']]);
        $this->assertEquals($after, $this->entry()->sweep_state);
        $counts = $this->entry()->removed_counts;

        // A second copy with the old state does nothing
        app(ContentSweep::class)->run($entry->fresh(), $state, 0);

        $this->assertSame($counts, $this->entry()->removed_counts);
    }
}

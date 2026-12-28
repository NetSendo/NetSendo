<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Jobs\SendFunnelSmsJob;
use App\Jobs\SendSmsJob;
use App\Jobs\SendWebinarEmail;
use App\Jobs\SweepErasedPerson;
use App\Models\CardIntelScan;
use App\Models\CrmContact;
use App\Models\CrmTask;
use App\Models\ErasureRequest;
use App\Models\GoogleIntegration;
use App\Models\Message;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\UserCalendarConnection;
use App\Models\UserZoomConnection;
use App\Models\Webinar;
use App\Models\WebinarRegistration;
use App\Services\ErasureRequestService;
use App\Services\SubscriberErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What lies outside the database is removed after the erasure, in the background. Another
 * account holds the same person, with an event, a meeting and a file of its own.
 */
class SweepErasedPersonTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private const PHONE = '600100200';

    private const EVENT_URL = 'https://www.googleapis.com/calendar/v3/calendars/work/events/event-1';

    private const MEETING_URL = 'https://api.zoom.us/v2/meetings/555';

    private const SCAN = 'cards/anna.jpg';

    private User $other;

    private CrmTask $theirs;

    private User $owner;

    private User $member;

    private Subscriber $members;

    private CrmTask $task;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        $this->other = User::factory()->create();
        $this->theirs = $this->task($this->person($this->other), 'their-event', '999');
        $this->scan($this->other, 'cards/theirs.jpg');
        $this->connect($this->other, 'their-token');

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->members = $this->person($this->member);
        $this->task = $this->task($this->members, 'event-1', '555', $this->owner);
        $this->scan($this->owner, self::SCAN);
        $this->connect($this->owner, 'token');
    }

    private function person(User $user): Subscriber
    {
        return Subscriber::factory()->create(['user_id' => $user->id, 'email' => self::EMAIL, 'phone' => self::PHONE]);
    }

    private function task(Subscriber $subscriber, string $event, string $meeting, ?User $user = null): CrmTask
    {
        $userId = $user?->id ?? $subscriber->user_id;
        $contact = CrmContact::where('subscriber_id', $subscriber->id)->first()
            ?? CrmContact::createFromSubscriber($subscriber);

        return CrmTask::create([
            'user_id' => $userId,
            'owner_id' => $userId,
            'crm_contact_id' => $contact->id,
            'title' => 'Call Anna',
            'google_calendar_event_id' => $event,
            'google_calendar_id' => 'work',
            'zoom_meeting_id' => $meeting,
        ]);
    }

    private function scan(User $user, string $path): void
    {
        CardIntelScan::create([
            'user_id' => $user->id,
            'file_path' => $path,
        ])->extraction()->create(['fields_json' => ['email' => self::EMAIL], 'confidence_json' => []]);

        Storage::disk('public')->put($path, 'scan');
    }

    private function connect(User $user, string $token): void
    {
        $integration = GoogleIntegration::create(['user_id' => $user->id, 'name' => 'App', 'client_id' => 'id', 'client_secret' => 'secret']);

        UserCalendarConnection::create([
            'user_id' => $user->id,
            'google_integration_id' => $integration->id,
            'access_token' => $token,
            'refresh_token' => $token,
            'token_expires_at' => now()->addDay(),
            'calendar_id' => 'primary',
            'is_active' => true,
            'auto_sync_tasks' => true,
        ]);

        UserZoomConnection::create([
            'user_id' => $user->id,
            'access_token' => Crypt::encryptString($token),
            'token_expires_at' => now()->addDay(),
            'is_active' => true,
        ]);
    }

    private function erase(): ErasureRequest
    {
        return app(ErasureRequestService::class)->completeFromPanel($this->members, $this->owner);
    }

    /** The erasure leaves its job waiting in the database queue */
    private function eraseWithoutSweeping(): ErasureRequest
    {
        config(['queue.default' => 'database']);

        return $this->erase();
    }

    private function accept(): void
    {
        Http::fake(['*' => Http::response(null, 204)]);
    }

    private function resume(int $minutesLater = 6): void
    {
        $this->travel($minutesLater)->minutes();
        $this->artisan('gdpr:resume-sweeps')->assertSuccessful();
    }

    /** @return array<int, string> */
    private function sent(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0]->method().' '.$pair[0]->url())->all();
    }

    private function assertTheirsUntouched(): void
    {
        $this->assertNotNull($this->theirs->fresh());
        Storage::disk('public')->assertExists('cards/theirs.jpg');
        $this->assertSame([], array_values(array_filter(
            $this->sent(),
            fn (string $line) => str_contains($line, 'their-event') || str_contains($line, '/999'),
        )));
    }

    public function test_the_erasure_queues_the_cleanup_with_the_request_number_only(): void
    {
        $request = $this->eraseWithoutSweeping();

        $payload = DB::table('jobs')->sole()->payload;
        $job = unserialize(json_decode($payload, true)['data']['command']);

        $this->assertInstanceOf(SweepErasedPerson::class, $job);
        $this->assertSame($request->id, $job->erasureRequestId);
        $this->assertStringNotContainsString(self::EMAIL, $payload);
        $this->assertStringNotContainsString(self::PHONE, $payload);
    }

    public function test_the_state_is_stored_encrypted_and_never_leaves_the_model(): void
    {
        $request = $this->eraseWithoutSweeping()->fresh();

        $this->assertSame([self::PHONE], $request->sweep_state['phones']);
        $this->assertSame([], $request->sweep_state['cursor']);
        $this->assertSame(0, $request->sweep_state['attempts']);
        $this->assertStringNotContainsString(self::PHONE, DB::table('erasure_requests')->value('sweep_state'));
        $this->assertArrayNotHasKey('sweep_state', $request->toArray());
    }

    public function test_the_calendar_event_the_meeting_and_the_files_are_removed(): void
    {
        $this->accept();

        $this->erase();

        $this->assertEqualsCanonicalizing(['DELETE '.self::EVENT_URL, 'DELETE '.self::MEETING_URL], $this->sent());
        Storage::disk('public')->assertMissing(self::SCAN);
        $this->assertTheirsUntouched();
    }

    public function test_a_file_that_is_already_missing_counts_as_removed(): void
    {
        $this->accept();
        Storage::disk('public')->delete(self::SCAN);

        $request = $this->erase()->fresh();

        $this->assertNotNull($request->logs_cleaned_at);
    }

    public function test_a_file_that_cannot_be_deleted_stays_for_a_later_run(): void
    {
        $this->accept();
        $disk = Storage::disk('public');
        Storage::set('public', \Mockery::mock($disk)->shouldReceive('delete')->andReturn(false)->getMock());

        $request = $this->erase()->fresh();

        $this->assertNull($request->logs_cleaned_at);
        $this->assertSame([['disk' => 'public', 'path' => self::SCAN]], $request->sweep_state['files']);

        Storage::set('public', $disk);
        $this->resume();

        Storage::disk('public')->assertMissing(self::SCAN);
        $this->assertNotNull($request->fresh()->logs_cleaned_at);
    }

    public function test_a_service_that_refuses_three_times_is_counted_and_does_not_stop_the_rest(): void
    {
        Http::fake([
            'www.googleapis.com/*' => Http::response(null, 500),
            '*' => Http::response(null, 204),
        ]);

        $request = $this->erase();

        // The first run: the rest is done, the refused link waits
        Storage::disk('public')->assertMissing(self::SCAN);
        $this->assertNull($request->fresh()->logs_cleaned_at);
        $this->assertSame(0, $request->fresh()->external_failed);

        $this->resume();
        $this->assertNull($request->fresh()->logs_cleaned_at);
        $this->resume();

        $request->refresh();
        $this->assertSame(1, $request->external_failed);
        $this->assertNotNull($request->logs_cleaned_at);
        $this->assertNull($request->sweep_state);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertCount(3, array_keys($this->sent(), 'DELETE '.self::EVENT_URL, true));
    }

    public function test_a_refused_link_is_not_tried_again_within_a_minute(): void
    {
        Http::fake(['*' => Http::response(null, 500)]);
        $request = $this->erase();

        SweepErasedPerson::dispatchSync($request->id);

        $this->assertCount(2, $this->sent());
        $this->assertSame(1, $request->fresh()->sweep_state['attempts']);
    }

    public function test_a_refused_link_queues_the_next_try_a_minute_later(): void
    {
        $this->freezeSecond();
        Http::fake(['*' => Http::response(null, 500)]);
        $request = $this->eraseWithoutSweeping();
        DB::table('jobs')->delete();

        SweepErasedPerson::dispatchSync($request->id);

        $this->assertSame(now()->addSeconds(60)->getTimestamp(), DB::table('jobs')->sole()->available_at);
    }

    public function test_a_run_out_of_time_keeps_its_place_and_queues_itself_again(): void
    {
        $this->freezeSecond();
        $this->task($this->members, 'event-2', '556', $this->owner);
        Http::fake(['*' => function () {
            $this->travel(6)->seconds();

            return Http::response(null, 204);
        }]);
        $request = $this->eraseWithoutSweeping();
        DB::table('jobs')->delete();

        SweepErasedPerson::dispatchSync($request->id);

        // One link is gone and no longer in the state; the other one and the file wait
        $state = $request->fresh()->sweep_state;
        $this->assertCount(2, $this->sent());
        $this->assertSame(['event-2'], array_column($state['outside'], 'calendar_event_id'));
        $this->assertCount(1, $state['files']);
        $this->assertSame(now()->addSeconds(5)->getTimestamp(), DB::table('jobs')->sole()->available_at);

        SweepErasedPerson::dispatchSync($request->id);
        SweepErasedPerson::dispatchSync($request->id);

        $this->assertCount(4, array_unique($this->sent()));
        $this->assertCount(4, $this->sent());
        $this->assertNotNull($request->fresh()->logs_cleaned_at);
    }

    public function test_the_state_is_emptied_when_the_cleanup_ends(): void
    {
        $this->accept();

        $request = $this->erase()->fresh();

        $this->assertNull($request->sweep_state);
        $this->assertNotNull($request->logs_cleaned_at);
        $this->assertSame(0, $request->external_failed);
    }

    public function test_running_the_cleanup_twice_changes_nothing(): void
    {
        $this->accept();
        $request = $this->erase()->fresh();
        $before = $request->getRawOriginal();

        $this->travel(1)->minutes();
        SweepErasedPerson::dispatchSync($request->id);

        $this->assertSame($before, $request->fresh()->getRawOriginal());
        $this->assertCount(2, $this->sent());
    }

    public function test_a_second_copy_next_to_a_running_one_is_dropped(): void
    {
        $this->accept();
        $request = $this->eraseWithoutSweeping();
        $job = new SweepErasedPerson($request->id);
        $middleware = $job->middleware()[0];
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware);
        Cache::lock($middleware->getLockKey($job), 60)->get();

        dispatch_sync($job);

        $this->assertSame([], $this->sent());
        $this->assertNull($request->fresh()->logs_cleaned_at);
    }

    public function test_an_interrupted_cleanup_is_picked_up_by_the_command(): void
    {
        $this->accept();
        $request = $this->eraseWithoutSweeping();
        DB::table('jobs')->delete();
        config(['queue.default' => 'sync']);

        $this->resume(minutesLater: 4);
        $this->assertNull($request->fresh()->logs_cleaned_at);

        $this->resume(minutesLater: 2);
        $this->assertNotNull($request->fresh()->logs_cleaned_at);
        Storage::disk('public')->assertMissing(self::SCAN);
    }

    public function test_the_command_takes_the_ten_oldest_completed_entries(): void
    {
        $entry = fn (int $hoursAgo, array $attributes = []) => ErasureRequest::create($attributes + [
            'user_id' => $this->owner->id,
            'email' => "person{$hoursAgo}@example.com",
            'source' => ErasureRequest::SOURCE_PANEL,
            'status' => ErasureRequest::STATUS_COMPLETED,
            'requested_at' => now()->subHours($hoursAgo),
            'completed_at' => now()->subHours($hoursAgo),
        ]);
        $open = $entry(100, ['status' => ErasureRequest::STATUS_OPEN, 'completed_at' => null]);
        // Entries without a state, as the ones completed before this cleanup existed
        $entries = collect(range(1, 11))->map(fn (int $hoursAgo) => $entry($hoursAgo));

        $this->artisan('gdpr:resume-sweeps')->assertSuccessful();

        $this->assertNull($entries->first()->fresh()->logs_cleaned_at);
        $this->assertSame(10, ErasureRequest::whereNotNull('logs_cleaned_at')->count());
        $this->assertNull($open->fresh()->logs_cleaned_at);
    }

    public function test_the_cleanup_of_an_entry_that_is_gone_ends_quietly(): void
    {
        $this->accept();

        SweepErasedPerson::dispatchSync(987654);

        $this->assertSame([], $this->sent());
    }

    public function test_a_waiting_send_to_an_erased_person_disappears(): void
    {
        $this->accept();
        config(['queue.default' => 'database']);
        $message = Message::factory()->create(['user_id' => $this->member->id]);
        $webinar = Webinar::create(['user_id' => $this->member->id, 'name' => 'Demo', 'slug' => Str::random(20), 'type' => 'auto']);
        $registration = WebinarRegistration::create([
            'webinar_id' => $webinar->id,
            'subscriber_id' => $this->members->id,
            'email' => self::EMAIL,
        ]);
        DB::table('jobs')->delete();

        SendEmailJob::dispatch($message, $this->members);
        SendSmsJob::dispatch($message, $this->members);
        SendFunnelSmsJob::dispatch($this->members, 'Hello', $this->member->id);
        SendWebinarEmail::dispatch($registration, SendWebinarEmail::TYPE_STARTED, 1);
        $this->assertSame(4, DB::table('jobs')->count());

        $this->erase();
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 1024])->assertSuccessful();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_failed_erasure_queues_nothing(): void
    {
        config(['queue.default' => 'database']);
        ErasureRequest::creating(fn () => throw new \RuntimeException('Disk full'));

        try {
            $this->erase();
            $this->fail('The failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('Disk full', $e->getMessage());
        }

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNotNull(app(SubscriberErasureService::class)->findSubscribers($this->owner->id, self::EMAIL)->first());
    }

    public function test_an_erasure_stands_when_the_cleanup_cannot_be_queued(): void
    {
        Exceptions::fake();
        config(['queue.default' => 'missing']);

        $request = $this->erase();

        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->fresh()->status);
        Exceptions::assertReported(\InvalidArgumentException::class);
    }
}

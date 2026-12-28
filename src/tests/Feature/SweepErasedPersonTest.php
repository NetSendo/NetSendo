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
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

    /** One run of the job, as the queue would deliver it now */
    private function sweep(ErasureRequest $request): void
    {
        SweepErasedPerson::dispatchSync($request->id, $request->fresh()->sweep_run);
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 1024])->assertSuccessful();
    }

    /** A completed entry of the account, apart from the one the erasure of the person makes */
    private function entry(int $number, array $attributes = []): ErasureRequest
    {
        return ErasureRequest::create($attributes + [
            'user_id' => $this->owner->id,
            'email' => "person{$number}@example.com",
            'source' => ErasureRequest::SOURCE_PANEL,
            'status' => ErasureRequest::STATUS_COMPLETED,
            'requested_at' => now(),
            'completed_at' => now(),
        ]);
    }

    /** @return array<int, array<string, int|string|null>> calendar events of the owner */
    private function links(int $count): array
    {
        return array_map(fn (int $number) => [
            'task_id' => $number,
            'user_id' => $this->owner->id,
            'calendar_event_id' => "long-{$number}",
            'calendar_id' => 'work',
            'zoom_meeting_id' => null,
        ], range(1, $count));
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

    public function test_no_call_to_an_outside_service_waits_longer_than_ten_seconds(): void
    {
        UserCalendarConnection::query()->update(['token_expires_at' => now()->subHour()]);
        UserZoomConnection::query()->update([
            'token_expires_at' => now()->subHour(),
            'refresh_token' => Crypt::encryptString('token'),
        ]);
        config(['services.zoom.client_id' => 'id', 'services.zoom.client_secret' => 'secret']);
        $timeouts = [];
        Http::fake(['*' => function ($request, array $options) use (&$timeouts) {
            $timeouts[$request->method().' '.parse_url($request->url(), PHP_URL_HOST)] = $options['timeout'];

            return Http::response(['access_token' => 'fresh', 'refresh_token' => 'fresh', 'expires_in' => 3600]);
        }]);

        $this->erase();

        $this->assertEquals([
            'POST oauth2.googleapis.com' => 10,
            'DELETE www.googleapis.com' => 10,
            'POST zoom.us' => 10,
            'DELETE api.zoom.us' => 10,
        ], $timeouts);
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
        $this->scan($this->owner, 'cards/anna-back.jpg');
        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$warnings) {
            if (str_contains($line->message, 'could not be deleted')) {
                $warnings[] = $line->context;
            }
        });

        $request = $this->erase()->fresh();

        $this->assertSame([['erasure_request_id' => $request->id, 'files' => 2]], $warnings);

        $this->assertNull($request->logs_cleaned_at);
        $this->assertSame([self::SCAN, 'cards/anna-back.jpg'], array_column($request->sweep_state['files'], 'path'));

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

        $this->sweep($request);

        $this->assertCount(2, $this->sent());
        $this->assertSame(1, $request->fresh()->sweep_state['attempts']);
    }

    public function test_a_refused_link_queues_the_next_try_a_minute_later(): void
    {
        $this->freezeSecond();
        Http::fake(['*' => Http::response(null, 500)]);
        $request = $this->eraseWithoutSweeping();
        DB::table('jobs')->delete();

        $this->sweep($request);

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

        $this->sweep($request);

        // One link is gone and no longer in the state; the other one and the file wait
        $state = $request->fresh()->sweep_state;
        $this->assertCount(2, $this->sent());
        $this->assertSame(['event-2'], array_column($state['outside'], 'calendar_event_id'));
        $this->assertCount(1, $state['files']);
        $this->assertSame(now()->addSeconds(5)->getTimestamp(), DB::table('jobs')->sole()->available_at);

        $this->sweep($request);
        $this->sweep($request);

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
        $this->sweep($request);

        $this->assertSame($before, $request->fresh()->getRawOriginal());
        $this->assertCount(2, $this->sent());
    }

    public function test_two_copies_with_the_same_number_do_the_work_once(): void
    {
        $this->accept();
        $request = $this->eraseWithoutSweeping();
        SweepErasedPerson::dispatch($request->id, 0);
        $this->assertSame(2, DB::table('jobs')->count());

        $this->work();

        $this->assertCount(2, $this->sent());
        $this->assertSame(1, $request->fresh()->sweep_run);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_long_cleanup_keeps_one_waiting_job_while_the_command_runs(): void
    {
        $this->freezeSecond();
        // Every call takes longer than a run, so a run removes one link
        Http::fake(['*' => function () {
            $this->travel(11)->seconds();

            return Http::response(null, 204);
        }]);
        $request = $this->eraseWithoutSweeping();
        $request->update(['sweep_state' => ['outside' => $this->links(40)]]);

        $sinceCommand = now();

        for ($step = 0; $step < 100 && ! $request->fresh()->logs_cleaned_at; $step++) {
            $this->artisan('queue:work', ['--once' => true, '--memory' => 1024])->assertSuccessful();
            // The worker is busy with mail before it gets to the next run
            $this->travel(60)->seconds();

            if ($sinceCommand->diffInMinutes(now()) >= 5) {
                $this->artisan('gdpr:resume-sweeps')->assertSuccessful();
                $sinceCommand = now();
            }

            $this->assertLessThanOrEqual(1, DB::table('jobs')->count(), "after step {$step}");
        }

        $this->assertNotNull($request->fresh()->logs_cleaned_at);
        $this->assertCount(40, $this->sent());
    }

    public function test_copies_queued_during_a_backlog_collapse_into_one_chain(): void
    {
        $this->freezeSecond();
        Http::fake(['*' => function () {
            $this->travel(11)->seconds();

            return Http::response(null, 204);
        }]);
        $request = $this->eraseWithoutSweeping();
        $request->update(['sweep_state' => ['outside' => $this->links(3)]]);
        $this->resume();
        $this->resume();
        $this->assertSame(3, DB::table('jobs')->count());

        $this->work();

        // The first copy queued the next run, the others ended without work
        $this->assertCount(1, $this->sent());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_a_run_that_dies_before_it_saves_is_resumed_by_the_command(): void
    {
        Exceptions::fake();
        Http::fake([
            'www.googleapis.com/*' => Http::response(null, 500),
            '*' => Http::response(null, 204),
        ]);
        $die = false;
        ErasureRequest::updating(function () use (&$die) {
            if ($die) {
                $die = false;

                throw new \RuntimeException('Killed');
            }
        });
        $request = $this->eraseWithoutSweeping();
        $this->work();
        // The first run swept the logs too
        $removed = $request->fresh()->removed_counts;
        $this->travel(61)->seconds();
        $this->work();
        $this->travel(61)->seconds();

        // The third try is made, and the write that would count it is lost
        $die = true;
        $this->work();

        // The queue delivers the dead run again, after its own delay: it does no work
        $this->travel(61)->seconds();
        $this->work();
        $request->refresh();
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, $request->external_failed);
        $this->assertSame(2, $request->sweep_state['attempts']);
        $this->assertNull($request->logs_cleaned_at);

        $this->resume();
        $this->work();

        $request->refresh();
        $this->assertSame(1, $request->external_failed);
        $this->assertEquals($removed, $request->removed_counts);
        $this->assertNotNull($request->logs_cleaned_at);
        $this->assertCount(4, array_keys($this->sent(), 'DELETE '.self::EVENT_URL, true));
        Storage::disk('public')->assertMissing(self::SCAN);
    }

    public function test_five_entries_with_files_that_stay_do_not_block_a_newer_one(): void
    {
        Storage::set('public', \Mockery::mock(Storage::disk('public'))->shouldReceive('delete')->andReturn(false)->getMock());
        foreach (range(1, 5) as $number) {
            $this->entry($number, ['sweep_state' => ['files' => [['disk' => 'public', 'path' => "stuck/{$number}"]]]]);
            $this->travel(1)->seconds();
        }
        $clean = $this->entry(6);

        $this->resume();
        $this->assertNull($clean->fresh()->logs_cleaned_at);
        $this->resume();

        $this->assertNotNull($clean->fresh()->logs_cleaned_at);
    }

    public function test_five_entries_with_an_unreadable_state_do_not_block_a_newer_one(): void
    {
        Exceptions::fake();
        config(['queue.default' => 'database']);
        foreach (range(1, 5) as $number) {
            $this->entry($number);
            $this->travel(1)->seconds();
        }
        DB::table('erasure_requests')->update(['sweep_state' => 'not encrypted']);
        $clean = $this->entry(6);

        $this->resume();
        $this->work();
        $this->assertNull($clean->fresh()->logs_cleaned_at);
        $this->resume();
        $this->work();

        $this->assertNotNull($clean->fresh()->logs_cleaned_at);
        $this->assertSame(0, DB::table('jobs')->count());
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

    public function test_the_command_takes_the_five_entries_left_alone_the_longest(): void
    {
        config(['queue.default' => 'database']);
        $open = $this->entry(100, ['status' => ErasureRequest::STATUS_OPEN, 'completed_at' => null]);
        // Entries without a state, as the ones completed before this cleanup existed
        $entries = collect(range(1, 6))->map(function (int $number) {
            $this->travel(1)->seconds();

            return $this->entry($number);
        });
        $this->travel(6)->minutes();
        // Its run is alive: it saved something a moment ago
        $alive = $this->entry(12, ['completed_at' => now()->subDay()]);
        $entries->first()->touch();

        $this->artisan('gdpr:resume-sweeps')->assertSuccessful();
        $this->work();

        $left = [$open->id, $alive->id, $entries->first()->id];
        $this->assertEqualsCanonicalizing($left, ErasureRequest::whereNull('logs_cleaned_at')->pluck('id')->all());
    }

    /** An entry the migration made for an erasure from before the register */
    private function earlierEntry(int $number): ErasureRequest
    {
        return $this->entry($number, ['source' => ErasureRequest::SOURCE_EARLIER, 'cutoff_at' => now()]);
    }

    public function test_entries_from_before_the_register_do_not_hold_up_an_ordinary_one(): void
    {
        foreach (range(1, 20) as $number) {
            $this->earlierEntry($number);
        }
        $this->travel(1)->seconds();
        $ordinary = $this->entry(21);

        $this->resume();

        $this->assertNotNull($ordinary->fresh()->logs_cleaned_at);
        // One a run: the database of a large account takes most of a minute for each
        $this->assertSame(1, ErasureRequest::whereNotNull('cutoff_at')->whereNotNull('logs_cleaned_at')->count());
    }

    public function test_ordinary_entries_that_stay_stuck_do_not_hold_up_one_from_before_the_register(): void
    {
        Storage::set('public', \Mockery::mock(Storage::disk('public'))->shouldReceive('delete')->andReturn(false)->getMock());
        foreach (range(1, 5) as $number) {
            $this->entry($number, ['sweep_state' => ['files' => [['disk' => 'public', 'path' => "stuck/{$number}"]]]]);
        }
        $this->travel(1)->seconds();
        $earlier = $this->earlierEntry(6);

        $this->resume();

        $this->assertNotNull($earlier->fresh()->logs_cleaned_at);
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
        $this->work();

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

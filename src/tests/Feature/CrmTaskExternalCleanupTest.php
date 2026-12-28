<?php

namespace Tests\Feature;

use App\Models\CrmContact;
use App\Models\CrmTask;
use App\Models\GoogleIntegration;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\UserCalendarConnection;
use App\Models\UserZoomConnection;
use App\Services\Crm\CrmTaskExternalCleanup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Removing the Google Calendar event and the Zoom meeting of a task.
 */
class CrmTaskExternalCleanupTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT_URL = 'https://www.googleapis.com/calendar/v3/calendars/work/events/event-1';

    private const MEETING_URL = 'https://api.zoom.us/v2/meetings/555';

    private User $other;

    private CrmTask $theirs;

    private User $owner;

    private User $member;

    private CrmTask $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->theirs = $this->task($this->other);
        $this->connectCalendar($this->other, 'their-token');
        $this->connectZoom($this->other, 'their-token');

        $this->owner = User::factory()->create();
        $this->member = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->task = $this->task($this->owner);
    }

    private function task(User $user, array $attributes = []): CrmTask
    {
        $subscriber = Subscriber::factory()->create(['user_id' => $user->id, 'email' => 'anna@example.com']);

        return CrmTask::create($attributes + [
            'user_id' => $user->id,
            'owner_id' => $user->id,
            'crm_contact_id' => CrmContact::createFromSubscriber($subscriber)->id,
            'title' => 'Call Anna',
            'google_calendar_event_id' => 'event-1',
            'google_calendar_id' => 'work',
            'zoom_meeting_id' => '555',
        ]);
    }

    private function connectCalendar(User $user, string $token = 'token', bool $autoSync = true): void
    {
        $integration = GoogleIntegration::create(['user_id' => $user->id, 'name' => 'App', 'client_id' => 'id', 'client_secret' => 'secret']);

        UserCalendarConnection::create([
            'user_id' => $user->id,
            'google_integration_id' => $integration->id,
            'access_token' => $token,
            'refresh_token' => $token,
            'token_expires_at' => now()->addHour(),
            'calendar_id' => 'primary',
            'is_active' => true,
            'auto_sync_tasks' => $autoSync,
        ]);
    }

    private function connectZoom(User $user, string $token = 'token'): void
    {
        UserZoomConnection::create([
            'user_id' => $user->id,
            'access_token' => Crypt::encryptString($token),
            'token_expires_at' => now()->addHour(),
            'is_active' => true,
        ]);
    }

    private function remove(): bool
    {
        return app(CrmTaskExternalCleanup::class)->remove(CrmTaskExternalCleanup::linksOf($this->task));
    }

    private function deleteByHand(User $user): void
    {
        $this->actingAs($user)->deleteJson(route('crm.tasks.destroy', $this->task))->assertOk();

        $this->assertDatabaseMissing('crm_tasks', ['id' => $this->task->id]);
        $this->assertDatabaseHas('crm_tasks', ['id' => $this->theirs->id]);
    }

    /** @return array<int, string> */
    private function sent(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0]->method().' '.$pair[0]->url())->all();
    }

    public function test_the_links_are_plain_values(): void
    {
        $this->assertSame([
            'task_id' => $this->task->id,
            'user_id' => $this->owner->id,
            'calendar_event_id' => 'event-1',
            'calendar_id' => 'work',
            'zoom_meeting_id' => '555',
        ], CrmTaskExternalCleanup::linksOf($this->task->fresh()));
    }

    public function test_deleting_a_task_by_hand_still_removes_its_event_and_meeting(): void
    {
        Http::fake(['*' => Http::response(null, 204)]);
        $this->connectCalendar($this->owner);
        $this->connectZoom($this->owner);

        $this->deleteByHand($this->member);

        $this->assertEqualsCanonicalizing(['DELETE '.self::EVENT_URL, 'DELETE '.self::MEETING_URL], $this->sent());
        Http::assertNotSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer their-token'));
    }

    public function test_deleting_by_hand_leaves_the_event_when_automatic_sync_is_off(): void
    {
        Http::fake(['*' => Http::response(null, 204)]);
        $this->connectCalendar($this->owner, autoSync: false);
        $this->connectZoom($this->owner);

        $this->deleteByHand($this->owner);

        $this->assertSame(['DELETE '.self::MEETING_URL], $this->sent());
    }

    public function test_a_service_error_does_not_stop_deleting_by_hand(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);
        $this->connectCalendar($this->owner);
        $this->connectZoom($this->owner);

        $this->deleteByHand($this->owner);
    }

    public function test_an_erased_persons_event_goes_even_when_automatic_sync_is_off(): void
    {
        Http::fake(['*' => Http::response(null, 204)]);
        $this->connectCalendar($this->owner, autoSync: false);
        $this->connectZoom($this->owner);

        $this->assertTrue($this->remove());
        $this->assertEqualsCanonicalizing(['DELETE '.self::EVENT_URL, 'DELETE '.self::MEETING_URL], $this->sent());
    }

    public function test_the_connection_that_syncs_automatically_comes_first(): void
    {
        Http::fake(['*' => Http::response(null, 204)]);
        $this->connectCalendar($this->owner, 'manual-token', autoSync: false);
        $this->connectCalendar($this->owner, 'sync-token');
        $this->task->update(['zoom_meeting_id' => null]);

        $this->assertTrue($this->remove());
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sync-token'));
    }

    public function test_an_event_without_a_calendar_of_its_own_is_in_the_connections_calendar(): void
    {
        Http::fake(['*' => Http::response(null, 204)]);
        $this->connectCalendar($this->owner);
        $this->task->update(['google_calendar_id' => null, 'zoom_meeting_id' => null]);

        $this->assertTrue($this->remove());
        $this->assertSame(['DELETE https://www.googleapis.com/calendar/v3/calendars/primary/events/event-1'], $this->sent());
    }

    public function test_a_task_with_nothing_outside_needs_no_connection(): void
    {
        Http::fake();
        $this->task->update(['google_calendar_event_id' => null, 'zoom_meeting_id' => null]);

        $this->assertTrue($this->remove());
        Http::assertNothingSent();
    }

    public function test_a_missing_event_counts_as_removed(): void
    {
        $this->connectCalendar($this->owner);
        $this->connectZoom($this->owner);
        Http::fake([
            'www.googleapis.com/*' => Http::sequence()->push(null, 404)->push(null, 410),
            'api.zoom.us/*' => Http::response(null, 404),
        ]);

        $this->assertTrue($this->remove());
        $this->assertTrue($this->remove());
    }

    public function test_a_refusal_or_a_lost_connection_is_reported(): void
    {
        Http::fake(['*' => Http::response(null, 500)]);

        // Nothing is connected yet
        $this->assertFalse($this->remove());
        Http::assertNothingSent();

        $this->connectCalendar($this->owner);
        $this->connectZoom($this->owner);

        $this->assertFalse($this->remove());
        // The refusal of one service does not skip the other
        $this->assertEqualsCanonicalizing(['DELETE '.self::EVENT_URL, 'DELETE '.self::MEETING_URL], $this->sent());
    }

    public function test_a_service_that_does_not_answer_is_reported_and_the_other_still_asked(): void
    {
        $this->connectCalendar($this->owner);
        $this->connectZoom($this->owner);
        Http::fake([
            'www.googleapis.com/*' => fn () => throw new ConnectionException('timed out'),
            'api.zoom.us/*' => Http::response(null, 204),
        ]);
        Log::spy();

        $this->assertFalse($this->remove());

        Http::assertSent(fn (Request $request) => $request->url() === self::MEETING_URL);
        Log::shouldHaveReceived('warning')->once()->with(
            'Failed to delete the calendar event of a task',
            ['task_id' => $this->task->id, 'error' => 'timed out'],
        );
    }
}

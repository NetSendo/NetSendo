<?php

namespace Tests\Feature;

use App\Jobs\SweepErasedPerson;
use App\Models\ErasureRequest;
use App\Models\Notification;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\ErasureRequestService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Only an outermost transaction is retried after a deadlock, so these tests run without the
 * transaction RefreshDatabase wraps around a test.
 */
class ErasureDeadlockRetryTest extends TestCase
{
    use DatabaseMigrations;

    /** Without the trait's rollback: not every older migration can be rolled back */
    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh');
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
    }

    public function test_a_deadlock_is_retried_and_registers_one_entry(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $subscriber = Subscriber::factory()->create(['user_id' => $owner->id, 'email' => 'anna@example.com']);
        $service = app(ErasureRequestService::class);
        $waiting = $service->recordRequest($subscriber);
        Notification::query()->delete();

        // The first attempt is rolled back after it erased and recorded
        $attempts = 0;
        ErasureRequest::updated(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new \PDOException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $request = $service->completeByPerson($waiting);

        $this->assertSame(2, $attempts);
        $this->assertSame(ErasureRequest::STATUS_COMPLETED, $request->status);
        $this->assertSame(1, ErasureRequest::count());
        $this->assertSame(1, ErasureRequest::sole()->removed_counts['subscribers']);
        $this->assertNull(Subscriber::withTrashed()->find($subscriber->id));
        $this->assertSame(1, Notification::count());
        Queue::assertPushed(SweepErasedPerson::class, 1);
    }
}

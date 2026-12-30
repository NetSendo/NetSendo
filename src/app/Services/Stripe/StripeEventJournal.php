<?php

namespace App\Services\Stripe;

use App\Models\StripeConnection;
use App\Models\StripeEvent;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Keeps every event of a Stripe connection once, and lets only one writer at a
 * time work for a connection.
 */
class StripeEventJournal
{
    public function __construct(
        private int $waitSeconds = 10,
        private int $lockSeconds = 30
    ) {}

    /**
     * Run the handling of an event and keep its outcome. An event that was
     * accepted or skipped before is not handled again; a failed one is.
     *
     * The row is written outside the transactions of the handling, so it stays
     * when they are rolled back.
     *
     * Takes the lock of the connection: do not call it from inside locked().
     *
     * @param  Closure(): EventOutcome  $handle
     *
     * @throws LockTimeoutException
     */
    public function run(StripeConnection $connection, \Stripe\Event $event, Closure $handle): StripeEvent
    {
        return $this->locked($connection, function () use ($connection, $event, $handle) {
            $entry = StripeEvent::createOrFirst(
                ['stripe_connection_id' => $connection->id, 'event_id' => $event->id],
                [
                    'type' => mb_substr($event->type, 0, 80),
                    'object_id' => $event->data->object->id ?? null,
                    'occurred_at' => Carbon::createFromTimestamp($event->created ?? time())->setTimezone(config('app.timezone')),
                    'state' => StripeEvent::STATE_RECEIVED,
                ]
            );

            if ($entry->isSettled()) {
                return $entry;
            }

            // Counted before the handling, which may never come back
            $entry->increment('attempts');

            try {
                $outcome = $handle();

                DB::transaction(function () use ($entry, $outcome) {
                    $entry->update([
                        'state' => $outcome->state,
                        'reason' => $outcome->reason === null ? null : mb_substr($outcome->reason, 0, 60),
                        'object_id' => $outcome->objectId ?? $entry->object_id,
                        'processed_at' => now(),
                    ]);
                    if ($outcome->storedWith) {
                        ($outcome->storedWith)();
                    }
                });
            } catch (\Throwable $e) {
                // What could not be written must not be written with the error
                $entry->discardChanges()->update([
                    'state' => StripeEvent::STATE_ERROR,
                    // The class only: a message can quote the buyer's address
                    'reason' => mb_substr(class_basename($e), 0, 60),
                ]);

                throw $e;
            }

            return $entry;
        });
    }

    /**
     * Run the work while no one else writes for the connection.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws LockTimeoutException when the connection stays busy
     */
    public function locked(StripeConnection $connection, Closure $work): mixed
    {
        return Cache::lock("stripe:connection:{$connection->id}", $this->lockSeconds)
            ->block($this->waitSeconds, $work);
    }
}

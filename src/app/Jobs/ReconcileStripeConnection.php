<?php

namespace App\Jobs;

use App\Models\StripeConnection;
use App\Services\Stripe\StripeReconciliation;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use PDOException;

/**
 * Compares the last three days of a Stripe connection with Stripe, one run at a
 * time for a connection. A run that fails says so in the connection's result.
 */
class ReconcileStripeConnection implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    private const DAYS = 3;

    /** Leaves time for the payments of the period before the queue gives the job to another worker. */
    private const SECONDS_TO_COMPLETE_SESSIONS = 45;

    public $tries = 1;

    public $timeout = 85;

    /** A worker that died does not block the next run for longer. */
    public $uniqueFor = 3600;

    public function __construct(
        public int $connectionId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(StripeReconciliation $reconciliation): void
    {
        $connection = StripeConnection::active()->find($this->connectionId);
        if (!$connection) {
            return;
        }

        try {
            $reconciliation->run(
                $connection,
                now()->subDays(self::DAYS),
                completeUntil: now()->addSeconds(self::SECONDS_TO_COMPLETE_SESSIONS)
            );
        } catch (PDOException $e) {
            // The queue logs what it gets, and a database error quotes the values, the buyer's address among them
            throw new PDOException("The payments of Stripe connection {$this->connectionId} could not be stored (SQLSTATE {$e->getCode()}).");
        }
    }
}

<?php

namespace App\Jobs;

use App\Services\Brain\Projects\SaleProject;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Works out again the projects of a user's sales, after lists, products or a project changed.
 *
 * Unique only until it starts: a save made while it runs gets a run of its own. A run stays
 * under the queue's retry_after (90 s by default) and queues the next one for what is left.
 */
class RecalculateSaleProjects implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** A worker may be restarted in mid-run, and settling a sale twice changes nothing. */
    public $tries = 3;

    public $timeout = 85;

    /** A job lost with its queue must not keep the next one out for ever. */
    public $uniqueFor = 3600;

    private const SECONDS_PER_RUN = 60;

    public function __construct(
        public int $userId,
        public int $afterId = 0,
    ) {}

    /**
     * Dispatched once the change is committed, not before: the lock of a run that is still
     * waiting would swallow this one, and that run could start before the change can be seen.
     */
    public static function queueFor(int $userId): void
    {
        DB::afterCommit(fn () => self::dispatch($userId));
    }

    public function uniqueId(): string
    {
        // A run carrying on is another job: it must not stand in the way of one from the start
        return $this->afterId ? "{$this->userId}:{$this->afterId}" : (string) $this->userId;
    }

    public function handle(SaleProject $sales): void
    {
        $next = $sales->recalculateFrom($this->userId, $this->afterId, self::SECONDS_PER_RUN)['next'];

        if ($next !== null) {
            self::dispatch($this->userId, $next);
        }
    }
}

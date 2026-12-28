<?php

namespace App\Console\Commands;

use App\Jobs\SweepErasedPerson;
use App\Models\ErasureRequest;
use Illuminate\Console\Command;

/**
 * Queues the next run for erasures whose clean-up stopped: the job got lost, died, or has
 * something left to try later. Every run touches its entry, so one left alone for five
 * minutes has nobody working on it, and the entry that was tried goes to the back of the
 * line. A copy of a job that is only waiting in the queue has the same run number, and one
 * of the two does nothing.
 *
 * The entries of erasures from before the register (those with a cutoff_at) can be thousands,
 * so they have a line of their own: neither kind holds the other up.
 */
class ResumeErasureSweeps extends Command
{
    protected $signature = 'gdpr:resume-sweeps';

    protected $description = 'Resume the unfinished clean-up of completed erasure requests';

    public function handle(): int
    {
        $stalled = fn () => ErasureRequest::where('status', ErasureRequest::STATUS_COMPLETED)
            ->whereNull('logs_cleaned_at')
            ->where('updated_at', '<', now()->subMinutes(5))
            ->orderBy('updated_at')
            ->limit(5);

        $entries = $stalled()->whereNull('cutoff_at')->get(['id', 'sweep_run'])
            ->concat($stalled()->whereNotNull('cutoff_at')->get(['id', 'sweep_run']));

        $entries->each(fn (ErasureRequest $entry) => SweepErasedPerson::dispatch($entry->id, $entry->sweep_run));

        $this->info("Clean-ups resumed: {$entries->count()}.");

        return self::SUCCESS;
    }
}

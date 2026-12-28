<?php

namespace App\Console\Commands;

use App\Jobs\SweepErasedPerson;
use App\Models\ErasureRequest;
use Illuminate\Console\Command;

/**
 * Queues the clean-up of erasures that have not finished it, in case their job got lost.
 * A copy of a job that is still running is dropped by the job itself.
 */
class ResumeErasureSweeps extends Command
{
    protected $signature = 'gdpr:resume-sweeps';

    protected $description = 'Resume the unfinished clean-up of completed erasure requests';

    public function handle(): int
    {
        $ids = ErasureRequest::where('status', ErasureRequest::STATUS_COMPLETED)
            ->whereNull('logs_cleaned_at')
            // A newer one still has the job its erasure queued
            ->where('completed_at', '<', now()->subMinutes(5))
            ->orderBy('completed_at')
            ->limit(10)
            ->pluck('id');

        $ids->each(fn (int $id) => SweepErasedPerson::dispatch($id));

        $this->info("Clean-ups resumed: {$ids->count()}.");

        return self::SUCCESS;
    }
}

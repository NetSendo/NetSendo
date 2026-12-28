<?php

namespace App\Console\Commands;

use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use Illuminate\Console\Command;

/**
 * Retention of what the operator did (netsendo.brain_tools.operator): the content of tasks
 * and tool calls goes after content_days, the rows that say what was called, when and by
 * whose decision after trail_months.
 */
class PruneOperatorDataCommand extends Command
{
    protected $signature = 'brain:operator-prune';

    protected $description = 'Remove old content and records of operator tasks and tool calls';

    public function handle(): int
    {
        $trailUntil = now()->subMonthsNoOverflow((int) config('netsendo.brain_tools.operator.trail_months'));
        $contentUntil = now()->subDays((int) config('netsendo.brain_tools.operator.content_days'));
        $removed = $emptied = 0;

        // Calls first: the database would remove those of a task without counting them
        foreach ([BrainToolCall::class, BrainOperatorTask::class] as $model) {
            $removed += $model::where('created_at', '<', $trailUntil)->delete();
            $emptied += $model::where('created_at', '<', $contentUntil)
                ->whereNull('content_pruned_at')
                ->update($model::withoutContent());
        }

        $this->info("Operator: removed {$removed} records, emptied {$emptied}.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Services\Brain\Operator;

use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Tools\Enums\ToolLevel;
use InvalidArgumentException;

/** What the operator has done for an account since midnight: only calls that were really made count. */
final class DailyCounters
{
    /** @param  string  $key  sends|changes|irreversible|tasks */
    public function used(int $userId, string $key): int
    {
        $midnight = now(config('app.timezone'))->startOfDay();

        if ($key === 'tasks') {
            return BrainOperatorTask::where('user_id', $userId)->where('created_at', '>=', $midnight)->count();
        }

        $level = match ($key) {
            'sends' => ToolLevel::Send,
            'changes' => ToolLevel::Write,
            'irreversible' => ToolLevel::Destructive,
            default => throw new InvalidArgumentException("There is no daily counter {$key}."),
        };

        return BrainToolCall::where('user_id', $userId)
            ->where('level', $level)
            ->whereIn('outcome', [CallOutcome::Auto, CallOutcome::Approved])
            ->where('executed_at', '>=', $midnight)
            ->count();
    }
}

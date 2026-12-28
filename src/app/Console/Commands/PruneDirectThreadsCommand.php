<?php

namespace App\Console\Commands;

use App\Models\DirectThread;
use App\Models\Subscriber;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Removes one-to-one threads that may no longer be kept: those silent for longer than
 * netsendo.direct_mail.retention_months (0 or less keeps them), and those of deleted people,
 * whom the bulk delete paths remove without the model event that purges their threads.
 */
class PruneDirectThreadsCommand extends Command
{
    protected $signature = 'direct-mail:prune';

    protected $description = 'Delete one-to-one email threads past retention or of deleted people';

    private int $failed = 0;

    public function handle(): int
    {
        $this->failed = 0;
        $expired = 0;
        $months = (int) config('netsendo.direct_mail.retention_months', 12);

        if ($months > 0) {
            $cutoff = now()->subMonthsNoOverflow($months);
            // A mail queued, failed or blocked inside the window leaves the thread's
            // dates old: its own row keeps the thread
            $silent = DirectThread::where('created_at', '<', $cutoff)
                ->whereDoesntHave('messages', fn (Builder $query) => $query->where('created_at', '>=', $cutoff));

            foreach (['last_outbound_at', 'last_inbound_at'] as $column) {
                $silent->where(fn (Builder $query) => $query->whereNull($column)->orWhere($column, '<', $cutoff));
            }

            $expired = $this->purge($silent);
        }

        $orphaned = $this->purge(
            DirectThread::whereIn('subscriber_id', Subscriber::onlyTrashed()->select('id'))
        );

        $this->info("Threads deleted: {$expired} past retention, {$orphaned} of deleted people.");

        if ($this->failed > 0) {
            $this->error("Threads that could not be deleted: {$this->failed} (see the application log).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function purge(Builder $threads): int
    {
        $count = 0;

        $threads->chunkById(200, function ($chunk) use (&$count) {
            foreach ($chunk as $thread) {
                // One broken thread must not keep the others, tonight and every night after
                try {
                    $thread->purge();
                    $count++;
                } catch (\Throwable $e) {
                    $this->failed++;
                    Log::error('direct-mail:prune: thread not deleted', [
                        'direct_thread_id' => $thread->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });

        return $count;
    }
}

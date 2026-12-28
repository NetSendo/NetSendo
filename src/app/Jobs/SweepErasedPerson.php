<?php

namespace App\Jobs;

use App\Models\ErasureRequest;
use App\Services\Crm\CrmTaskExternalCleanup;
use App\Services\Erasure\ContentSweep;
use App\Services\ErasureRequestService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Removes what an erasure leaves behind: calendar events, meetings and files, then what is
 * found by the address alone and what logs, notifications and the like say about the person
 * (ContentSweep).
 *
 * What is left to do is in the entry's sweep_state, saved after every step, so a run that is
 * killed loses nothing. A run works for a few seconds only and queues the next one, so it
 * does not hold up the mail waiting in the same queue.
 *
 * Runs are numbered. A run first takes its number from the entry (sweep_run), so of the
 * copies with one number only one works. A run that dies has used its number up and is not
 * repeated by the queue: `gdpr:resume-sweeps` queues the next one.
 */
class SweepErasedPerson implements ShouldQueue
{
    use Queueable;

    /** Tries of an outside service before its event or meeting is counted as not removed */
    private const ATTEMPTS = 3;

    private const RUN_SECONDS = 10;

    private const PAUSE_SECONDS = 5;

    private const RETRY_SECONDS = 60;

    public int $tries = 3;

    /** Below the queue's retry_after (90) */
    public int $timeout = 80;

    public function __construct(public int $erasureRequestId, public int $run = 0) {}

    public function handle(CrmTaskExternalCleanup $outside, ContentSweep $content, ErasureRequestService $requests): void
    {
        // One UPDATE, so two copies cannot both pass. It comes before anything that can fail:
        // it also moves updated_at, which puts the entry at the back of the command's line
        $claimed = ErasureRequest::whereKey($this->erasureRequestId)
            ->where('status', ErasureRequest::STATUS_COMPLETED)
            ->whereNull('logs_cleaned_at')
            ->where('sweep_run', $this->run)
            ->update(['sweep_run' => $this->run + 1]);

        if (! $claimed || ! $request = ErasureRequest::find($this->erasureRequestId)) {
            return;
        }

        // An erasure from before the register that nothing has been removed for yet. It has a
        // cutoff_at, which an erasure by us does not
        $untouched = $request->source === ErasureRequest::SOURCE_EARLIER
            && $request->cutoff_at && ! ($request->sweep_state['cursor'] ?? []);

        if ($untouched && ! $requests->confirmEarlierErasure($request)) {
            return;
        }

        $deadline = $this->now() + self::RUN_SECONDS;
        // Entries completed without a state have no leftovers outside the database
        $state = ($request->sweep_state ?? []) + [
            'outside' => [], 'refused' => [], 'files' => [], 'cursor' => [], 'attempts' => 0, 'retry_at' => 0,
        ];

        $this->removeOutsideLinks($request, $state, $deadline, $outside);
        $this->removeFiles($request, $state, $deadline);

        $files = count($state['files']);
        $state = $content->run($request, $state, $deadline);
        // The sweep has written the entry itself
        $request->refresh();

        // Exports the sweep has just found
        if (count($state['files']) > $files) {
            $this->removeFiles($request, $state, $deadline);
        }

        $swept = $state['cursor']['done'] ?? false;

        if ($swept && ! $state['outside'] && ! $state['refused'] && ! $state['files']) {
            $request->update(['logs_cleaned_at' => now(), 'sweep_state' => null]);
        } elseif (! $swept || $this->now() >= $deadline) {
            $this->queueNextRun(self::PAUSE_SECONDS);
        } elseif ($state['outside']) {
            $this->queueNextRun(max(1, $state['retry_at'] - now()->getTimestamp()));
        }
        // Otherwise only files that could not be deleted are left: the command tries them again
    }

    private function queueNextRun(int $delay): void
    {
        // The sync queue runs a job at once, whatever its delay: the next run would call
        // itself until the pause is over. The command does it there
        if (config('queue.connections.'.config('queue.default').'.driver') !== 'sync') {
            self::dispatch($this->erasureRequestId, $this->run + 1)->delay($delay);
        }
    }

    /**
     * One try per link in a round. The refused ones make up the next round a minute later,
     * and after the last round they are counted and dropped.
     */
    private function removeOutsideLinks(
        ErasureRequest $request,
        array &$state,
        float $deadline,
        CrmTaskExternalCleanup $outside,
    ): void {
        if ($state['retry_at'] > now()->getTimestamp()) {
            return;
        }

        while ($state['outside'] && $this->now() < $deadline) {
            $link = array_shift($state['outside']);

            if (! $outside->remove($link)) {
                $state['refused'][] = $link;
            }

            $roundOver = ! $state['outside'] && $state['refused'];

            if ($roundOver) {
                if (++$state['attempts'] < self::ATTEMPTS) {
                    $state['outside'] = $state['refused'];
                    $state['retry_at'] = now()->getTimestamp() + self::RETRY_SECONDS;
                } else {
                    $request->external_failed += count($state['refused']);
                }

                $state['refused'] = [];
            }

            // One write: a link is never counted without leaving the state
            $request->update(['sweep_state' => $state]);

            if ($roundOver) {
                return;
            }
        }
    }

    /** A file that is missing already counts as deleted. */
    private function removeFiles(ErasureRequest $request, array &$state, float $deadline): void
    {
        $failed = 0;

        foreach ($state['files'] as $key => $file) {
            if ($this->now() >= $deadline) {
                break;
            }

            try {
                $deleted = Storage::disk($file['disk'])->delete($file['path']);
            } catch (Throwable) {
                $deleted = false;
            }

            if (! $deleted) {
                $failed++;

                continue;
            }

            unset($state['files'][$key]);
            $this->forgetFile($request, $file);
        }

        if ($failed) {
            Log::warning('Files of an erased person could not be deleted', [
                'erasure_request_id' => $request->id,
                'files' => $failed,
            ]);
        }
    }

    /**
     * Takes a deleted file off the entry. An export found by the sweep is counted here, in
     * the same write: only once it is gone, and only once.
     *
     * @param  array{disk: string, path: string, counted?: bool}  $file
     */
    private function forgetFile(ErasureRequest $request, array $file): void
    {
        DB::transaction(function () use ($request, $file) {
            $entry = ErasureRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $state = $entry->sweep_state;
            $left = array_values(array_filter($state['files'] ?? [], fn (array $other) => $other != $file));

            if (count($left) === count($state['files'] ?? [])) {
                return;
            }

            if ($file['counted'] ?? false) {
                $removed = $entry->removed_counts ?? [];
                $removed['files'] = ($removed['files'] ?? 0) + 1;
                $entry->removed_counts = $removed;
            }

            $entry->sweep_state = ['files' => $left] + $state;
            $entry->save();
        }, 3);

        $request->refresh();
    }

    /** Seconds since the epoch, from the clock that tests can move */
    private function now(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
    }
}

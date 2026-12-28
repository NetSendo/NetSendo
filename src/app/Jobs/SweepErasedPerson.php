<?php

namespace App\Jobs;

use App\Models\ErasureRequest;
use App\Services\Crm\CrmTaskExternalCleanup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Removes what an erasure leaves outside the database: calendar events, meetings and files.
 *
 * What is left to do is in the entry's sweep_state, saved after every step, so a run that is
 * killed loses nothing. A run works for a few seconds only and queues the next one, so it
 * does not hold up the mail waiting in the same queue. `gdpr:resume-sweeps` picks up entries
 * whose job got lost.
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

    public function __construct(public int $erasureRequestId) {}

    /** @return array<int, object> */
    public function middleware(): array
    {
        // A second copy is dropped, not released: releases would use up the tries
        return [(new WithoutOverlapping((string) $this->erasureRequestId))->dontRelease()->expireAfter(120)];
    }

    public function handle(CrmTaskExternalCleanup $outside): void
    {
        $request = ErasureRequest::find($this->erasureRequestId);

        if ($request?->status !== ErasureRequest::STATUS_COMPLETED || $request->logs_cleaned_at) {
            return;
        }

        $deadline = $this->now() + self::RUN_SECONDS;
        // Entries completed without a state have no leftovers outside the database
        $state = ($request->sweep_state ?? []) + [
            'outside' => [], 'refused' => [], 'files' => [], 'cursor' => [], 'attempts' => 0, 'retry_at' => 0,
        ];

        $this->removeOutsideLinks($request, $state, $deadline, $outside);
        $this->removeFiles($request, $state, $deadline);

        if (! $state['outside'] && ! $state['refused'] && ! $state['files']) {
            $request->update(['logs_cleaned_at' => now(), 'sweep_state' => null]);
        } elseif ($this->now() >= $deadline) {
            self::dispatch($this->erasureRequestId)->delay(self::PAUSE_SECONDS);
        } elseif ($state['outside']) {
            self::dispatch($this->erasureRequestId)->delay(max(1, $state['retry_at'] - now()->getTimestamp()));
        }
        // Otherwise only files that could not be deleted are left: the command tries them again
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
        foreach ($state['files'] as $key => $file) {
            if ($this->now() >= $deadline) {
                return;
            }

            try {
                $deleted = Storage::disk($file['disk'])->delete($file['path']);
            } catch (Throwable) {
                $deleted = false;
            }

            if (! $deleted) {
                Log::warning('A file of an erased person could not be deleted', [
                    'erasure_request_id' => $request->id,
                ]);

                continue;
            }

            unset($state['files'][$key]);
            $request->update(['sweep_state' => $state]);
        }
    }

    /** Seconds since the epoch, from the clock that tests can move */
    private function now(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
    }
}

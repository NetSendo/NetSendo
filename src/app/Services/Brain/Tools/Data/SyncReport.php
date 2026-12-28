<?php

namespace App\Services\Brain\Tools\Data;

/** What one synchronisation of a connection's tool list did. */
final readonly class SyncReport
{
    /**
     * @param  list<string>  $added  names seen for the first time
     * @param  list<string>  $changed  names whose definition changed
     * @param  list<string>  $missing  names that disappeared since the previous sync
     * @param  list<string>  $switchedOff  sending tools turned off because their send profile no longer fits
     * @param  int  $skipped  entries of the list that were not stored
     */
    public function __construct(
        public array $added = [],
        public array $changed = [],
        public array $missing = [],
        public array $switchedOff = [],
        public int $skipped = 0,
    ) {
    }
}

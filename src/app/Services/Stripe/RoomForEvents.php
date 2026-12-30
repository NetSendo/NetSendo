<?php

namespace App\Services\Stripe;

use Carbon\CarbonInterface;
use Illuminate\Support\Sleep;

/**
 * Keeps a long run that takes the lock of a connection again and again from
 * holding up the events of that connection. One instance belongs to one run.
 */
class RoomForEvents
{
    /** Work goes on for less than a second before the events of the connection get their turn. */
    private const MILLISECONDS_OF_WORK = 700;

    /** Longer than what a waiting event leaves between two tries for the lock. */
    private const MILLISECONDS_OF_GAP = 300;

    private CarbonInterface $gapAt;

    public function __construct()
    {
        $this->startWork();
    }

    public function startWork(): void
    {
        $this->gapAt = now()->addMilliseconds(self::MILLISECONDS_OF_WORK);
    }

    /**
     * Stay away from the lock for a moment when it is time, so that an event waiting
     * for it gets it. Call it before the lock is taken, never while it is held.
     */
    public function leaveGap(): void
    {
        if (now()->gte($this->gapAt)) {
            Sleep::for(self::MILLISECONDS_OF_GAP)->milliseconds();
            $this->startWork();
        }
    }
}

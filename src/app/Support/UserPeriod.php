<?php

namespace App\Support;

use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A number of the user's calendar days ending today, and as many days before them.
 *
 * Timestamps are stored in the application timezone. The boundaries are midnights in the
 * user's timezone, stated in the stored one, so they can be compared with a column as it is.
 */
final class UserPeriod
{
    private function __construct(
        public readonly int $days,
        public readonly string $timezone,
        /** Midnight that starts the first day, in the user's timezone */
        public readonly CarbonImmutable $from,
        /** Midnight that starts today, in the user's timezone */
        public readonly CarbonImmutable $today,
    ) {}

    public static function endingToday(?User $user, int $days): self
    {
        $timezone = $user?->timezone ?: config('app.timezone');
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = config('app.timezone');
        }

        $today = CarbonImmutable::now($timezone)->startOfDay();

        return new self($days, $timezone, $today->subDays($days - 1), $today);
    }

    /** @return array{string, string} the first moment of the period and the first one after it */
    public function current(): array
    {
        return [$this->stored($this->from), $this->stored($this->today->addDay())];
    }

    /** @return array{string, string} the same number of days right before the period */
    public function previous(): array
    {
        return [$this->stored($this->from->subDays($this->days)), $this->stored($this->from)];
    }

    /** Minutes to add to a stored timestamp to get the user's wall clock (current offset). */
    public function offsetMinutes(): int
    {
        return Carbon::now($this->timezone)->utcOffset() - Carbon::now(config('app.timezone'))->utcOffset();
    }

    /** SQL for "the user's calendar day of this stored timestamp". */
    public function dayOf(string $column): string
    {
        return self::dayExpression($column, $this->offsetMinutes());
    }

    /** The offset is an integer, never a value from a request. */
    public static function dayExpression(string $column, int $offsetMinutes): string
    {
        return DB::getDriverName() === 'sqlite'
            ? "date({$column}, '{$offsetMinutes} minutes')"
            : "DATE(DATE_ADD({$column}, INTERVAL {$offsetMinutes} MINUTE))";
    }

    private function stored(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(config('app.timezone'))->toDateTimeString();
    }
}

<?php

namespace App\Enums;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

enum DurationUnit: string
{
    case Minute = 'minute';
    case Hour = 'hour';
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';

    /**
     * Add this duration to a moment. Months and years follow the calendar
     * and clamp to the last day of a shorter month.
     */
    public function addTo(CarbonInterface $from, int $value): CarbonImmutable
    {
        $start = CarbonImmutable::instance($from);

        return match ($this) {
            self::Minute => $start->addMinutes($value),
            self::Hour => $start->addHours($value),
            self::Day => $start->addDays($value),
            self::Week => $start->addWeeks($value),
            self::Month => $start->addMonthsNoOverflow($value),
            self::Year => $start->addYearsNoOverflow($value),
        };
    }
}

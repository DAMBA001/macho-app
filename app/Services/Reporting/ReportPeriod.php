<?php

namespace App\Services\Reporting;

use Carbon\CarbonImmutable;

/** An inclusive range of calendar days in a workspace timezone. */
final readonly class ReportPeriod
{
    public CarbonImmutable $from;

    public CarbonImmutable $to;

    public function __construct(string $from, string $to, public string $timezone)
    {
        $this->from = self::day($from, $timezone);
        $this->to = self::day($to, $timezone);
    }

    public static function day(string $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone)->startOfDay();
    }

    public function start(): CarbonImmutable
    {
        return $this->from->utc();
    }

    /** The exclusive end of the range. */
    public function end(): CarbonImmutable
    {
        return $this->to->addDay()->startOfDay()->utc();
    }

    public function days(): int
    {
        return (int) round(CarbonImmutable::parse($this->from->toDateString(), 'UTC')
            ->diffInDays(CarbonImmutable::parse($this->to->toDateString(), 'UTC'))) + 1;
    }

    public function granularity(): string
    {
        return match (true) {
            $this->days() <= 31 => 'day',
            $this->days() <= 182 => 'week',
            default => 'month',
        };
    }

    public function label(): string
    {
        return $this->from->equalTo($this->to)
            ? $this->from->format('j M Y')
            : $this->from->format('j M Y').' – '.$this->to->format('j M Y');
    }

    /**
     * Chart buckets covering the range. Each end is exclusive.
     *
     * @return list<array{label: string, start: CarbonImmutable, end: CarbonImmutable}>
     */
    public function buckets(): array
    {
        $granularity = $this->granularity();
        $limit = $this->to->addDay()->startOfDay();
        $buckets = [];
        $cursor = $this->from;

        while ($cursor->lessThan($limit)) {
            $next = match ($granularity) {
                'day' => $cursor->addDay(),
                'week' => $cursor->addDays(7),
                'month' => $cursor->startOfMonth()->addMonthNoOverflow(),
            };
            $next = $next->startOfDay();
            $stop = $next->greaterThan($limit) ? $limit : $next;

            $label = match ($granularity) {
                'day' => $cursor->format('j M'),
                'week' => $cursor->format('j M').' – '.$stop->subDay()->format('j M'),
                'month' => $cursor->format('M Y'),
            };

            $buckets[] = ['label' => $label, 'start' => $cursor->utc(), 'end' => $stop->utc()];
            $cursor = $next;
        }

        return $buckets;
    }
}

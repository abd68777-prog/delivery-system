<?php

namespace App\Support;

use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The work day (SRS §3.2, §4.6, §7): it starts at the `work_day_start`
 * setting (06:00), not at midnight. So an order at 02:00 belongs to the
 * previous work day, and an absence ends when the next work day starts.
 *
 * Every time comes from the server clock in the app timezone (Asia/Damascus).
 */
class WorkDay
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * The current work day, as a date (00:00).
     */
    public function current(): CarbonImmutable
    {
        return $this->of(CarbonImmutable::now());
    }

    /**
     * The work day a moment belongs to, as a date (00:00).
     */
    public function of(CarbonInterface $moment): CarbonImmutable
    {
        $moment = CarbonImmutable::instance($moment)->setTimezone($this->timezone());
        [$hour, $minute] = $this->startTime();

        $date = $moment->startOfDay();

        return $moment->lt($date->setTime($hour, $minute)) ? $date->subDay() : $date;
    }

    /**
     * When a work day starts and when the next one starts (exclusive end).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function rangeFor(CarbonInterface|string $date): array
    {
        [$hour, $minute] = $this->startTime();

        $start = $this->toDate($date)->setTime($hour, $minute);

        return [$start, $start->addDay()];
    }

    /**
     * A report period from the first work day to the last, inclusive
     * (exclusive end: the start of the work day after `to`).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function rangeBetween(CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        return [$this->rangeFor($from)[0], $this->rangeFor($to)[1]];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function startTime(): array
    {
        [$hour, $minute] = array_map('intval', explode(':', $this->settings->workDayStart()) + [1 => '0']);

        return [$hour, $minute];
    }

    private function toDate(CarbonInterface|string $date): CarbonImmutable
    {
        return is_string($date)
            ? CarbonImmutable::parse($date, $this->timezone())->startOfDay()
            : CarbonImmutable::instance($date)->setTimezone($this->timezone())->startOfDay();
    }

    private function timezone(): string
    {
        return (string) config('app.timezone');
    }
}

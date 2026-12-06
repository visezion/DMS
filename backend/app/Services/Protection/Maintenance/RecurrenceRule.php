<?php

namespace App\Services\Protection\Maintenance;

use App\Models\MaintenanceSchedule;

/**
 * The time-related part of a maintenance schedule, independent of storage.
 *
 *  type          once | daily | weekly | monthly
 *  interval      every N days / weeks / months (1 = every)
 *  weekdays      ISO weekdays 1 (Monday) .. 7 (Sunday), weekly only
 *  dayOfMonth    1..31, monthly only; months with fewer days run on their last day
 *  startDate     local date (Y-m-d) of the first possible run / the single run of a "once" schedule
 *  endDate       optional last local date (inclusive), recurring schedules only
 *  localTime     wall-clock start "HH:MM" in $timezone
 *  timezone      IANA zone, e.g. Europe/Nicosia (DST handled by the zone database)
 *  durationMinutes  length of the maintenance window in absolute minutes
 */
final class RecurrenceRule
{
    public const TYPES = ['once', 'daily', 'weekly', 'monthly'];

    /**
     * @param  list<int>  $weekdays
     */
    public function __construct(
        public readonly string $type,
        public readonly int $interval,
        public readonly array $weekdays,
        public readonly ?int $dayOfMonth,
        public readonly string $startDate,
        public readonly ?string $endDate,
        public readonly string $localTime,
        public readonly string $timezone,
        public readonly int $durationMinutes,
    ) {
    }

    public static function fromSchedule(MaintenanceSchedule $schedule): self
    {
        return new self(
            (string) $schedule->recurrence_type,
            max(1, (int) $schedule->recurrence_interval),
            array_values(array_map('intval', (array) $schedule->weekdays)),
            $schedule->day_of_month !== null ? (int) $schedule->day_of_month : null,
            $schedule->start_date instanceof \DateTimeInterface ? $schedule->start_date->format('Y-m-d') : substr((string) $schedule->start_date, 0, 10),
            $schedule->end_date instanceof \DateTimeInterface ? $schedule->end_date->format('Y-m-d') : ($schedule->end_date !== null ? substr((string) $schedule->end_date, 0, 10) : null),
            (string) $schedule->local_start_time,
            (string) $schedule->timezone,
            (int) $schedule->duration_minutes,
        );
    }

    /**
     * @param  array<string,mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['recurrence_type'] ?? $data['type'] ?? 'once'),
            max(1, (int) ($data['recurrence_interval'] ?? $data['interval'] ?? 1)),
            array_values(array_map('intval', (array) ($data['weekdays'] ?? []))),
            isset($data['day_of_month']) ? (int) $data['day_of_month'] : null,
            (string) ($data['start_date'] ?? ''),
            isset($data['end_date']) && $data['end_date'] !== '' ? (string) $data['end_date'] : null,
            (string) ($data['local_start_time'] ?? '00:00'),
            (string) ($data['timezone'] ?? 'UTC'),
            (int) ($data['duration_minutes'] ?? 60),
        );
    }
}

<?php

namespace App\Services\Protection\Maintenance;

use App\Exceptions\ProtectionException;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\MaintenanceSchedule;
use App\Services\AuditLogger;
use App\Services\Protection\MaintenanceTaskBuilder;
use App\Services\Protection\ProtectionTime;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Create / update / delete maintenance schedules with full validation, and keep `next_run_at` correct.
 */
class MaintenanceScheduleService
{
    public const MIN_DURATION = 15;
    public const MAX_DURATION = 1440;

    public function __construct(
        private readonly MaintenanceRecurrenceCalculator $calculator,
        private readonly MaintenanceTaskBuilder $tasks,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param  array<string,mixed>  $data
     */
    public function create(array $data, ?int $userId): MaintenanceSchedule
    {
        $normalized = $this->validate($data);

        $schedule = new MaintenanceSchedule($normalized);
        $schedule->id = (string) Str::uuid();
        $schedule->tenant_id = app(TenantContext::class)->tenantId();
        $schedule->created_by = $userId;
        $schedule->updated_by = $userId;
        $schedule->next_run_at = $this->computeNextRun($schedule);
        $schedule->save();

        $this->audit->log('protection.schedule.create', 'maintenance_schedule', $schedule->id, null, $this->snapshot($schedule), $userId);

        return $schedule;
    }

    /**
     * @param  array<string,mixed>  $data  any subset of the create fields
     */
    public function update(MaintenanceSchedule $schedule, array $data, ?int $userId): MaintenanceSchedule
    {
        $before = $this->snapshot($schedule);
        $merged = array_merge($this->toInput($schedule), $data);

        $schedule->forceFill($this->validate($merged, $schedule));
        $schedule->updated_by = $userId;
        // Any change to the timing or target recomputes the next run from now; a paused schedule has none.
        $schedule->next_run_at = $this->computeNextRun($schedule);
        $schedule->save();

        $this->audit->log('protection.schedule.update', 'maintenance_schedule', $schedule->id, $before, $this->snapshot($schedule), $userId);

        return $schedule;
    }

    public function delete(MaintenanceSchedule $schedule, ?int $userId): void
    {
        $before = $this->snapshot($schedule);
        // Executions keep their history (schedule_id becomes a dangling reference by design); pending ones are skipped.
        \App\Models\MaintenanceExecution::query()
            ->where('schedule_id', $schedule->id)
            ->where('status', \App\Models\MaintenanceExecution::STATUS_SCHEDULED)
            ->update(['status' => \App\Models\MaintenanceExecution::STATUS_SKIPPED, 'outcome' => 'schedule_deleted', 'finished_at' => ProtectionTime::now(), 'updated_at' => now()]);
        $schedule->delete();

        $this->audit->log('protection.schedule.delete', 'maintenance_schedule', $schedule->id, $before, null, $userId);
    }

    public function setEnabled(MaintenanceSchedule $schedule, bool $enabled, ?int $userId): MaintenanceSchedule
    {
        return $this->update($schedule, ['enabled' => $enabled], $userId);
    }

    /**
     * Next occurrences of a (possibly unsaved) schedule definition, for form previews.
     *
     * @param  array<string,mixed>  $data  schedule fields (tasks/target are not required for a preview)
     * @return list<array{starts_at:string,ends_at:string,local_start:string}>
     */
    public function preview(array $data, int $count = 5, ?CarbonImmutable $after = null): array
    {
        $errors = [];
        $rule = $this->validateRecurrence($data, $errors);
        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }
        $count = max(1, min(25, $count));

        $occurrences = $this->calculator->upcoming($rule, $after ?? CarbonImmutable::now('UTC'), $count);

        return array_map(function (CarbonImmutable $start) use ($rule) {
            [, $end] = $this->calculator->window($rule, $start);

            return [
                'starts_at' => ProtectionTime::iso($start),
                'ends_at' => ProtectionTime::iso($end),
                'local_start' => $start->setTimezone($rule->timezone)->format('Y-m-d H:i T'),
            ];
        }, $occurrences);
    }

    public function computeNextRun(MaintenanceSchedule $schedule, ?CarbonImmutable $after = null): ?\Carbon\CarbonImmutable
    {
        if (! $schedule->enabled) {
            return null;
        }

        $next = $this->calculator->nextAfter(RecurrenceRule::fromSchedule($schedule), $after ?? CarbonImmutable::now('UTC'));

        return $next !== null ? ProtectionTime::toApp($next) : null;
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed> column values
     */
    private function validate(array $data, ?MaintenanceSchedule $existing = null): array
    {
        $errors = [];

        $name = isset($data['name']) && is_string($data['name']) ? trim($data['name']) : '';
        if ($name === '' || mb_strlen($name) > 160) {
            $errors['name'][] = 'Enter a name of up to 160 characters.';
        }
        $description = $data['description'] ?? null;
        if ($description !== null && (! is_string($description) || mb_strlen($description) > 2000)) {
            $errors['description'][] = 'The description must be text of at most 2000 characters.';
        }

        // Target.
        $targetType = (string) ($data['target_type'] ?? '');
        $targetId = $data['target_id'] ?? null;
        if (! in_array($targetType, ['device', 'group', 'all'], true)) {
            $errors['target_type'][] = 'Choose what the schedule applies to: all devices, a group or one device.';
        } elseif ($targetType === 'all') {
            $targetId = null;
        } elseif (! is_string($targetId) || ! Str::isUuid($targetId)) {
            $errors['target_id'][] = 'Choose a group or device.';
        } else {
            $exists = $targetType === 'device' ? Device::query()->whereKey($targetId)->exists() : DeviceGroup::query()->whereKey($targetId)->exists();
            if (! $exists) {
                $errors['target_id'][] = 'The selected '.$targetType.' was not found.';
            }
        }

        // Recurrence (also validates timezone / time / dates).
        $recurrenceErrors = [];
        $rule = $this->validateRecurrence($data, $recurrenceErrors);
        $errors = array_merge($errors, $recurrenceErrors);

        // Execution options.
        $requireNoUsers = $data['require_no_users'] ?? false;
        // Off unless asked for: the current engine build refuses lock_users, so a default of true would fail every window.
        $lockUsers = $data['lock_users'] ?? false;
        $enabled = $data['enabled'] ?? true;
        foreach (['require_no_users' => $requireNoUsers, 'lock_users' => $lockUsers, 'enabled' => $enabled] as $field => $value) {
            if (! is_bool($value)) {
                $errors[$field][] = "This option must be on or off.";
            }
        }
        $onFailure = $data['on_failure'] ?? 'refreeze';
        if ($onFailure !== 'refreeze') {
            $errors['on_failure'][] = 'A failed maintenance always returns the device to its protected mode.';
        }
        $restartDelay = $data['restart_delay_seconds'] ?? 120;
        if (! is_int($restartDelay) || $restartDelay < 0 || $restartDelay > 3600) {
            $errors['restart_delay_seconds'][] = 'Restart delay must be a whole number of seconds from 0 to 3600.';
        }
        $maxConcurrency = $data['max_concurrency'] ?? 10;
        if (! is_int($maxConcurrency) || $maxConcurrency < 1 || $maxConcurrency > 500) {
            $errors['max_concurrency'][] = 'Devices at once must be a whole number from 1 to 500.';
        }

        $notify = $data['notify'] ?? null;
        if ($notify !== null) {
            if (! is_array($notify) || ($notify !== [] && array_is_list($notify))) {
                $errors['notify'][] = 'The restart message needs a title and a text.';
            } else {
                $title = $notify['title'] ?? 'Scheduled maintenance';
                $message = $notify['message'] ?? 'This computer will restart for maintenance.';
                if (! is_string($title) || mb_strlen($title) > 120) {
                    $errors['notify.title'][] = 'The message title must be at most 120 characters.';
                }
                if (! is_string($message) || mb_strlen($message) > 500) {
                    $errors['notify.message'][] = 'The message text must be at most 500 characters.';
                }
                $notify = ['title' => (string) $title, 'message' => (string) $message];
            }
        }

        $tasks = [];
        try {
            $tasks = $this->tasks->normalize($data['tasks'] ?? null);
        } catch (ProtectionException $e) {
            $errors = array_merge($errors, $e->errors);
        }

        // New or re-timed enabled schedules must be able to run in the future. Editing other fields of a
        // schedule that already ran its course (a past one-off, an expired end date) stays possible.
        $timingChanged = $existing === null || RecurrenceRule::fromSchedule($existing) != $rule;
        if ($errors === [] && $enabled === true && $timingChanged && $this->calculator->nextAfter($rule, CarbonImmutable::now('UTC')) === null) {
            if ($rule->type === 'once') {
                $errors['start_date'][] = 'A one-time schedule must start in the future.';
            } else {
                $errors['end_date'][] = 'The schedule would never run again because the end date has already passed.';
            }
        }

        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }

        return [
            'name' => $name,
            'description' => $description !== null && trim((string) $description) !== '' ? trim((string) $description) : null,
            'target_type' => $targetType,
            'target_id' => $targetId !== null ? strtolower((string) $targetId) : null,
            'recurrence_type' => $rule->type,
            'recurrence_interval' => $rule->interval,
            'weekdays' => $rule->type === 'weekly' ? $rule->weekdays : null,
            'day_of_month' => $rule->type === 'monthly' ? $rule->dayOfMonth : null,
            'start_date' => $rule->startDate,
            'end_date' => $rule->type === 'once' ? null : $rule->endDate,
            'local_start_time' => $rule->localTime,
            'timezone' => $rule->timezone,
            'duration_minutes' => $rule->durationMinutes,
            'tasks' => $tasks,
            'require_no_users' => $requireNoUsers,
            'lock_users' => $lockUsers,
            'on_failure' => 'refreeze',
            'restart_delay_seconds' => $restartDelay,
            'notify' => $notify,
            'max_concurrency' => $maxConcurrency,
            'enabled' => $enabled,
        ];
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  array<string,list<string>>  $errors
     */
    private function validateRecurrence(array $data, array &$errors): RecurrenceRule
    {
        $type = (string) ($data['recurrence_type'] ?? '');
        if (! in_array($type, RecurrenceRule::TYPES, true)) {
            $errors['recurrence_type'][] = 'Choose how often the schedule repeats.';
            $type = 'once';
        }

        $interval = $data['recurrence_interval'] ?? 1;
        $maxInterval = ['once' => 1, 'daily' => 365, 'weekly' => 52, 'monthly' => 12][$type];
        if (! is_int($interval) || $interval < 1 || $interval > $maxInterval) {
            $errors['recurrence_interval'][] = match ($type) {
                'once' => 'Every N must be 1 for a one-time schedule.',
                'daily' => sprintf('Every N must be a whole number from 1 to %d for a daily schedule.', $maxInterval),
                'weekly' => sprintf('Every N must be a whole number from 1 to %d for a weekly schedule.', $maxInterval),
                default => sprintf('Every N must be a whole number from 1 to %d for a monthly schedule.', $maxInterval),
            };
            $interval = 1;
        }

        $weekdays = [];
        if ($type === 'weekly') {
            $raw = $data['weekdays'] ?? null;
            if (! is_array($raw) || ! array_is_list($raw) || $raw === []) {
                $errors['weekdays'][] = 'Choose at least one day of the week.';
            } else {
                foreach ($raw as $day) {
                    if (! is_int($day) || $day < 1 || $day > 7) {
                        $errors['weekdays'][] = 'Days of the week may only be Monday to Sunday.';
                        $weekdays = [];
                        break;
                    }
                    $weekdays[$day] = $day;
                }
                $weekdays = array_values($weekdays);
                sort($weekdays);
            }
        }

        $dayOfMonth = null;
        if ($type === 'monthly') {
            $dayOfMonth = $data['day_of_month'] ?? null;
            if (! is_int($dayOfMonth) || $dayOfMonth < 1 || $dayOfMonth > 31) {
                $errors['day_of_month'][] = 'Day of month must be a whole number from 1 to 31 (months with fewer days run on their last day).';
                $dayOfMonth = null;
            }
        }

        $startDate = $data['start_date'] ?? null;
        if ($startDate instanceof \DateTimeInterface) {
            $startDate = $startDate->format('Y-m-d');
        }
        if (! is_string($startDate) || ! $this->isDate($startDate)) {
            $errors['start_date'][] = 'The start date must be a date.';
            $startDate = '1970-01-01';
        }

        $endDate = $data['end_date'] ?? null;
        if ($endDate instanceof \DateTimeInterface) {
            $endDate = $endDate->format('Y-m-d');
        }
        if ($endDate !== null && $endDate !== '') {
            if (! is_string($endDate) || ! $this->isDate($endDate)) {
                $errors['end_date'][] = 'The end date must be a date.';
                $endDate = null;
            } elseif ($type === 'once') {
                $endDate = null;
            } elseif ($endDate < $startDate) {
                $errors['end_date'][] = 'The end date cannot be before the start date.';
                $endDate = null;
            }
        } else {
            $endDate = null;
        }

        $time = $data['local_start_time'] ?? null;
        if (! is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $errors['local_start_time'][] = 'The start time must be HH:MM (00:00 - 23:59).';
            $time = '00:00';
        }

        $timezone = $data['timezone'] ?? null;
        if (! is_string($timezone) || ! in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            $errors['timezone'][] = 'The time zone must be a valid IANA time zone such as Europe/Nicosia.';
            $timezone = 'UTC';
        }

        $duration = $data['duration_minutes'] ?? null;
        if (! is_int($duration) || $duration < self::MIN_DURATION || $duration > self::MAX_DURATION) {
            $errors['duration_minutes'][] = sprintf('Window length must be between %d and %d minutes.', self::MIN_DURATION, self::MAX_DURATION);
            $duration = 60;
        }

        return new RecurrenceRule($type, $interval, $weekdays, $dayOfMonth, $startDate, $endDate, $time, $timezone, $duration);
    }

    private function isDate(string $value): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    /**
     * @return array<string,mixed>
     */
    private function toInput(MaintenanceSchedule $schedule): array
    {
        $rule = RecurrenceRule::fromSchedule($schedule);

        return [
            'name' => $schedule->name,
            'description' => $schedule->description,
            'target_type' => $schedule->target_type,
            'target_id' => $schedule->target_id,
            'recurrence_type' => $rule->type,
            'recurrence_interval' => $rule->interval,
            'weekdays' => $rule->weekdays,
            'day_of_month' => $rule->dayOfMonth,
            'start_date' => $rule->startDate,
            'end_date' => $rule->endDate,
            'local_start_time' => $rule->localTime,
            'timezone' => $rule->timezone,
            'duration_minutes' => $rule->durationMinutes,
            'tasks' => $schedule->tasks,
            'require_no_users' => (bool) $schedule->require_no_users,
            'lock_users' => (bool) $schedule->lock_users,
            'on_failure' => $schedule->on_failure,
            'restart_delay_seconds' => (int) $schedule->restart_delay_seconds,
            'notify' => $schedule->notify,
            'max_concurrency' => (int) $schedule->max_concurrency,
            'enabled' => (bool) $schedule->enabled,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function snapshot(MaintenanceSchedule $schedule): array
    {
        return [
            'name' => $schedule->name,
            'target_type' => $schedule->target_type,
            'target_id' => $schedule->target_id,
            'recurrence_type' => $schedule->recurrence_type,
            'recurrence_interval' => $schedule->recurrence_interval,
            'weekdays' => $schedule->weekdays,
            'day_of_month' => $schedule->day_of_month,
            'start_date' => $schedule->start_date instanceof \DateTimeInterface ? $schedule->start_date->format('Y-m-d') : $schedule->start_date,
            'end_date' => $schedule->end_date instanceof \DateTimeInterface ? $schedule->end_date->format('Y-m-d') : $schedule->end_date,
            'local_start_time' => $schedule->local_start_time,
            'timezone' => $schedule->timezone,
            'duration_minutes' => $schedule->duration_minutes,
            'task_count' => count((array) $schedule->tasks),
            'enabled' => (bool) $schedule->enabled,
            'max_concurrency' => $schedule->max_concurrency,
            'next_run_at' => ProtectionTime::iso($schedule->next_run_at),
        ];
    }
}

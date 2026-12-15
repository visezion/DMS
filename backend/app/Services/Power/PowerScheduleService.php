<?php

namespace App\Services\Power;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Power\PowerSchedule;
use App\Models\Power\PowerScheduleRun;
use App\Models\Power\PowerScheduleTarget;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Creates, changes, switches and deletes power schedules, always audited. Nothing here touches a PC: the tick (or a run-now button) does. */
final class PowerScheduleService
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /**
     * Validates the form input (throws ValidationException with the field errors) and returns clean data.
     *
     * @param  array<string,mixed>  $input
     * @return array{name:string,days:list<int>,wake_at:?string,shutdown_at:?string,timezone:string,skip_if_signed_in:bool,warn_minutes:int,exclude_dates:list<string>,enabled:bool,group_ids:list<string>,device_ids:list<string>}
     */
    public function validated(array $input, ?PowerSchedule $existing = null): array
    {
        $input['exclude_dates'] = is_array($input['exclude_dates'] ?? null) ? $input['exclude_dates'] : self::parseDates((string) ($input['exclude_dates'] ?? ''));
        $input['skip_if_signed_in'] = (bool) ($input['skip_if_signed_in'] ?? false);
        $v = validator($input, [
            'name' => ['required', 'string', 'max:120', Rule::unique('power_schedules', 'name')->where(fn ($q) => $q->where('tenant_id', \App\Support\Tenancy::currentId()))->ignore($existing?->id)],
            'days' => ['required', 'array', 'min:1'],
            'days.*' => ['integer', 'between:1,7'],
            'wake_at' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'shutdown_at' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'timezone' => ['required', 'timezone:all'],
            'warn_minutes' => ['required', 'integer', 'between:0,30'],
            'exclude_dates' => ['array', 'max:400'],
            'exclude_dates.*' => ['date_format:Y-m-d'],
            'group_ids' => ['nullable', 'array'],
            'group_ids.*' => ['uuid'],
            'device_ids' => ['nullable', 'array'],
            'device_ids.*' => ['uuid'],
            'confirm_sign_out' => ['nullable', 'boolean'],
        ]);
        $v->after(function ($v) use ($input): void {
            if (empty($input['wake_at']) && empty($input['shutdown_at'])) {
                $v->errors()->add('wake_at', 'Set a wake time, a shutdown time or both.');
            }
            if (! $input['skip_if_signed_in'] && empty($input['confirm_sign_out'])) {
                $v->errors()->add('skip_if_signed_in', 'Tick the box that confirms people signed in will be signed out.');
            }
            if (empty($input['group_ids']) && empty($input['device_ids'])) {
                $v->errors()->add('group_ids', 'Choose at least one room (group) or PC.');
            }
        });
        $data = $v->validate();

        $groupIds = DeviceGroup::query()->whereIn('id', (array) ($data['group_ids'] ?? []))->pluck('id')->map(fn ($i) => (string) $i)->all();
        $deviceIds = Device::query()->whereIn('id', (array) ($data['device_ids'] ?? []))->pluck('id')->map(fn ($i) => (string) $i)->all();
        if ($groupIds === [] && $deviceIds === []) {
            throw ValidationException::withMessages(['group_ids' => 'Choose at least one room (group) or PC.']);
        }

        $days = array_values(array_unique(array_map('intval', $data['days'])));
        sort($days);
        $dates = array_values(array_unique($data['exclude_dates'] ?? []));
        sort($dates);

        return [
            'name' => trim((string) $data['name']), 'days' => $days,
            'wake_at' => ($data['wake_at'] ?? '') !== '' ? $data['wake_at'] : null,
            'shutdown_at' => ($data['shutdown_at'] ?? '') !== '' ? $data['shutdown_at'] : null,
            'timezone' => (string) $data['timezone'], 'skip_if_signed_in' => $input['skip_if_signed_in'],
            'warn_minutes' => (int) $data['warn_minutes'], 'exclude_dates' => $dates, 'enabled' => (bool) ($input['enabled'] ?? false), 'keep_relay' => (bool) ($input['keep_relay'] ?? true),
            'group_ids' => $groupIds, 'device_ids' => $deviceIds,
        ];
    }

    /** @return list<string> Y-m-d dates found in free text (one per line, or separated by commas or spaces) */
    public static function parseDates(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim($text)) ?: [] as $part) {
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $data validated() output */
    public function create(array $data, ?int $userId): PowerSchedule
    {
        return DB::transaction(function () use ($data, $userId): PowerSchedule {
            $schedule = PowerSchedule::query()->create($this->columns($data) + [
                'id' => (string) Str::uuid(), 'created_by' => $userId, 'armed_at' => now(),
            ]);
            $this->syncTargets($schedule, $data);
            $this->audit->log('power.schedule.create', 'power_schedule', (string) $schedule->id, null, $this->snapshot($schedule, $data), $userId);

            return $schedule;
        });
    }

    /** @param array<string,mixed> $data validated() output */
    public function update(PowerSchedule $schedule, array $data, ?int $userId): PowerSchedule
    {
        return DB::transaction(function () use ($schedule, $data, $userId): PowerSchedule {
            $before = $this->snapshot($schedule, null);
            $schedule->forceFill($this->columns($data) + ['armed_at' => now()])->save();
            $this->syncTargets($schedule, $data);
            $this->audit->log('power.schedule.update', 'power_schedule', (string) $schedule->id, $before, $this->snapshot($schedule, $data), $userId);

            return $schedule;
        });
    }

    public function setEnabled(PowerSchedule $schedule, bool $enabled, ?int $userId): void
    {
        $schedule->forceFill(['enabled' => $enabled] + ($enabled ? ['armed_at' => now()] : []))->save();
        $this->audit->log($enabled ? 'power.schedule.enable' : 'power.schedule.disable', 'power_schedule', (string) $schedule->id, null, ['name' => $schedule->name], $userId);
    }

    public function delete(PowerSchedule $schedule, ?int $userId): void
    {
        $before = $this->snapshot($schedule, null);
        DB::transaction(function () use ($schedule): void {
            PowerScheduleRun::query()->where('schedule_id', $schedule->id)->delete();
            PowerScheduleTarget::query()->where('schedule_id', $schedule->id)->delete();
            $schedule->delete();
        });
        $this->audit->log('power.schedule.delete', 'power_schedule', (string) $schedule->id, $before, null, $userId);
    }

    /** @return array{groups:list<string>,devices:list<string>} */
    public function targetIds(PowerSchedule $schedule): array
    {
        $t = PowerScheduleTarget::query()->where('schedule_id', $schedule->id)->get(['target_type', 'target_id']);

        return ['groups' => $t->where('target_type', 'group')->pluck('target_id')->map(fn ($i) => (string) $i)->values()->all(), 'devices' => $t->where('target_type', 'device')->pluck('target_id')->map(fn ($i) => (string) $i)->values()->all()];
    }

    /** @param array<string,mixed> $data */
    private function columns(array $data): array
    {
        return [
            'name' => $data['name'], 'enabled' => $data['enabled'], 'days' => $data['days'], 'wake_at' => $data['wake_at'], 'shutdown_at' => $data['shutdown_at'],
            'timezone' => $data['timezone'], 'skip_if_signed_in' => $data['skip_if_signed_in'], 'warn_minutes' => $data['warn_minutes'], 'exclude_dates' => $data['exclude_dates'], 'keep_relay' => (bool) ($data['keep_relay'] ?? true),
        ];
    }

    /** @param array<string,mixed> $data */
    private function syncTargets(PowerSchedule $schedule, array $data): void
    {
        PowerScheduleTarget::query()->where('schedule_id', $schedule->id)->delete();
        foreach (['group' => $data['group_ids'], 'device' => $data['device_ids']] as $type => $ids) {
            foreach ($ids as $id) {
                PowerScheduleTarget::query()->create(['id' => (string) Str::uuid(), 'schedule_id' => $schedule->id, 'target_type' => $type, 'target_id' => $id]);
            }
        }
    }

    /** @param array<string,mixed>|null $data */
    private function snapshot(PowerSchedule $s, ?array $data): array
    {
        return [
            'name' => $s->name, 'enabled' => (bool) $s->enabled, 'days' => $s->dayList(), 'wake_at' => $s->wake_at, 'shutdown_at' => $s->shutdown_at,
            'timezone' => $s->timezone, 'skip_if_signed_in' => (bool) $s->skip_if_signed_in, 'warn_minutes' => (int) $s->warn_minutes, 'keep_relay' => (bool) $s->keep_relay,
            'groups' => $data['group_ids'] ?? null, 'devices' => $data['device_ids'] ?? null,
        ];
    }
}

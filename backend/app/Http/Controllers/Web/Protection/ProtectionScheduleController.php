<?php

namespace App\Http\Controllers\Web\Protection;

use App\Exceptions\ProtectionException;
use App\Models\Device;
use App\Models\MaintenanceSchedule;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\ProtectionBlackoutPeriod;
use App\Services\Protection\Maintenance\BlackoutService;
use App\Services\Protection\Maintenance\MaintenanceScheduleService;
use App\Services\Protection\Queries\ProtectionScheduleQuery;
use App\Support\Protection\MaintenanceInput;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Maintenance Schedules: the schedules themselves, their run history, blackout periods, and a starting point for
 * ad-hoc maintenance (which goes through ProtectionActionController like every other command).
 *
 * The services validate strictly typed values (no coercion), so every form value is cast here before it reaches them.
 */
class ProtectionScheduleController extends ProtectionWebController
{
    public const TABS = ['schedules', 'history', 'blackouts', 'now'];
    public const EXECUTION_STATUSES = ['scheduled', 'dispatched', 'running', 'completed', 'failed', 'cancelled', 'timed_out', 'skipped'];

    public function index(Request $request, ProtectionScheduleQuery $query): View
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? \App\Support\QueryText::get($request, 'tab') : 'schedules';
        $data = ['can' => $this->access($request)->flags(), 'tab' => $tab, 'groups' => $this->groupOptions(), 'timezones' => \DateTimeZone::listIdentifiers()];
        $page = $this->pageNumber($request);

        if ($tab === 'schedules') {
            $filters = [];
            if (in_array($request->query('enabled'), ['1', '0'], true)) {
                $filters['enabled'] = $request->query('enabled');
            }
            if (in_array($request->query('target_type'), ['device', 'group', 'all'], true)) {
                $filters['target_type'] = $request->query('target_type');
            }
            if (trim(\App\Support\QueryText::get($request, 'search', '')) !== '') {
                $filters['search'] = mb_substr(trim(\App\Support\QueryText::get($request, 'search')), 0, 100);
            }
            $data += ['filters' => $filters, 'schedules' => $this->linkable($query->schedules($filters, 25, $page), $request)];
        } elseif ($tab === 'history') {
            $filters = [];
            $status = array_values(array_intersect(array_filter(array_map('trim', explode(',', \App\Support\QueryText::get($request, 'status', '')))), self::EXECUTION_STATUSES));
            if ($status !== []) {
                $filters['status'] = $status;
            }
            foreach (['from', 'to'] as $key) {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', \App\Support\QueryText::get($request, $key)) === 1) {
                    $filters[$key] = \App\Support\QueryText::get($request, $key).($key === 'from' ? ' 00:00:00' : ' 23:59:59');
                }
            }
            $deviceId = strtolower(trim(\App\Support\QueryText::get($request, 'device_id', '')));
            if (Str::isUuid($deviceId)) {
                $filters['device_id'] = $deviceId;
            }
            $data += [
                'filters' => $filters,
                'statusFilter' => $status,
                'fromInput' => \App\Support\QueryText::get($request, 'from', ''),
                'toInput' => \App\Support\QueryText::get($request, 'to', ''),
                'executions' => $this->linkable($query->executions($filters, 25, $page), $request),
                'statuses' => self::EXECUTION_STATUSES,
            ];
        } elseif ($tab === 'blackouts') {
            $filters = [];
            if (in_array($request->query('active'), ['1', '0'], true)) {
                $filters['active'] = $request->query('active');
            }
            $data += ['filters' => $filters, 'blackouts' => $this->linkable($query->blackouts($filters, 25, $page), $request)];
        }

        return view('admin.protection.schedules', $data);
    }

    public function create(Request $request): View
    {
        return view('admin.protection.schedule-form', $this->formData($request, null, $this->defaultValues()));
    }

    public function edit(Request $request, string $scheduleId, ProtectionScheduleQuery $query): View
    {
        $schedule = $this->presented($scheduleId, $query);

        return view('admin.protection.schedule-form', $this->formData($request, $schedule, $this->valuesFor($schedule)));
    }

    public function store(Request $request, MaintenanceScheduleService $service): RedirectResponse
    {
        try {
            $schedule = $service->create($this->scheduleInput($request), $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.schedules.create');
        }

        return redirect()->route('admin.protection.schedules.show', ['scheduleId' => $schedule->id])->with('status', 'Maintenance schedule created.');
    }

    public function show(Request $request, string $scheduleId, ProtectionScheduleQuery $query): View
    {
        $schedule = $this->presented($scheduleId, $query);
        $statusFilter = array_values(array_intersect(array_filter(array_map('trim', explode(',', \App\Support\QueryText::get($request, 'status', '')))), self::EXECUTION_STATUSES));

        return view('admin.protection.schedule-detail', [
            'can' => $this->access($request)->flags(),
            'schedule' => $schedule,
            'executions' => $this->linkable($query->executions($statusFilter === [] ? [] : ['status' => $statusFilter], 25, $this->pageNumber($request), $scheduleId), $request),
            'statuses' => self::EXECUTION_STATUSES,
            'statusFilter' => $statusFilter,
            'taskLines' => MaintenanceInput::describe($schedule['tasks'] ?? [], $this->packageLabels($schedule['tasks'] ?? [])),
        ]);
    }

    public function update(Request $request, string $scheduleId, MaintenanceScheduleService $service): RedirectResponse
    {
        $schedule = $this->find($scheduleId);

        try {
            $service->update($schedule, $this->scheduleInput($request), $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.schedules.edit', ['scheduleId' => $scheduleId]);
        }

        return redirect()->route('admin.protection.schedules.show', ['scheduleId' => $scheduleId])->with('status', 'Maintenance schedule saved.');
    }

    public function toggle(Request $request, string $scheduleId, MaintenanceScheduleService $service): RedirectResponse
    {
        $schedule = $this->find($scheduleId);
        $enable = ! (bool) $schedule->enabled;

        try {
            $service->setEnabled($schedule, $enable, $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.schedules');
        }

        return redirect()->back(302, [], route('admin.protection.schedules'))->with('status', 'Schedule "'.$schedule->name.'" '.($enable ? 'enabled.' : 'paused.'));
    }

    public function destroy(Request $request, string $scheduleId, MaintenanceScheduleService $service): RedirectResponse
    {
        $schedule = $this->find($scheduleId);
        $name = $schedule->name;
        $service->delete($schedule, $this->actor($request)->id);

        return redirect()->route('admin.protection.schedules')->with('status', 'Schedule "'.$name.'" deleted. Its run history is kept.');
    }

    /**
     * Next occurrences of the schedule as typed in the form, without saving it.
     */
    public function preview(Request $request, MaintenanceScheduleService $service): RedirectResponse
    {
        try {
            $rows = $service->preview($this->scheduleInput($request), 5);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.schedules.create');
        }

        return redirect()->back(302, [], route('admin.protection.schedules.create'))->withInput()->with('protection_preview', $rows);
    }

    // ------------------------------------------------------------------------------------------------
    // Blackout periods
    // ------------------------------------------------------------------------------------------------

    public function storeBlackout(Request $request, BlackoutService $service): RedirectResponse
    {
        try {
            $service->create($this->blackoutInput($request), $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.schedules', ['tab' => 'blackouts']);
        }

        return redirect()->route('admin.protection.schedules', ['tab' => 'blackouts'])->with('status', 'Blackout period created.');
    }

    public function updateBlackout(Request $request, string $blackoutId, BlackoutService $service): RedirectResponse
    {
        $blackout = $this->findBlackout($blackoutId);

        try {
            $service->update($blackout, $this->blackoutInput($request), $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.schedules', ['tab' => 'blackouts'], $blackoutId);
        }

        return redirect()->route('admin.protection.schedules', ['tab' => 'blackouts'])->with('status', 'Blackout period saved.');
    }

    public function destroyBlackout(Request $request, string $blackoutId, BlackoutService $service): RedirectResponse
    {
        $service->delete($this->findBlackout($blackoutId), $this->actor($request)->id);

        return redirect()->route('admin.protection.schedules', ['tab' => 'blackouts'])->with('status', 'Blackout period deleted.');
    }

    // ------------------------------------------------------------------------------------------------

    private function find(string $scheduleId): MaintenanceSchedule
    {
        abort_unless(Str::isUuid($scheduleId), 404);

        return MaintenanceSchedule::query()->find($scheduleId) ?? abort(404);
    }

    private function findBlackout(string $blackoutId): ProtectionBlackoutPeriod
    {
        abort_unless(Str::isUuid($blackoutId), 404);

        return ProtectionBlackoutPeriod::query()->find($blackoutId) ?? abort(404);
    }

    /**
     * @return array<string,mixed>
     */
    private function presented(string $scheduleId, ProtectionScheduleQuery $query): array
    {
        abort_unless(Str::isUuid($scheduleId), 404);

        return $query->find($scheduleId) ?? abort(404);
    }

    /**
     * @param  array<string,mixed>|null  $schedule
     * @param  array<string,mixed>  $values
     * @return array<string,mixed>
     */
    private function formData(Request $request, ?array $schedule, array $values): array
    {
        $versions = PackageVersion::query()->orderByDesc('created_at')->limit(300)->get(['id', 'package_id', 'version', 'channel']);
        $names = PackageModel::query()->whereIn('id', $versions->pluck('package_id')->unique()->all())->pluck('name', 'id');

        return [
            'can' => $this->access($request)->flags(),
            'schedule' => $schedule,
            'v' => array_replace($values, (array) $request->old()),
            'groups' => $this->groupOptions(),
            'timezones' => \DateTimeZone::listIdentifiers(),
            'packageOptions' => $versions->map(fn (PackageVersion $v) => ['id' => (string) $v->id, 'label' => trim(($names[$v->package_id] ?? 'Package').' '.$v->version.($v->channel ? ' ('.$v->channel.')' : ''))])->all(),
            'preview' => session('protection_preview'),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function defaultValues(): array
    {
        return [
            'name' => '', 'description' => '', 'target_type' => 'group', 'target_group_id' => '', 'target_device' => '',
            'recurrence_type' => 'weekly', 'recurrence_interval' => 1, 'weekdays' => [5], 'day_of_month' => 1,
            'start_date' => now()->format('Y-m-d'), 'end_date' => '', 'local_start_time' => '19:00', 'timezone' => (string) config('app.timezone', 'UTC'),
            'duration_minutes' => 120, 'require_no_users' => false, 'restart_delay_seconds' => 120,
            'notify_title' => __('protection-review.notify_title'), 'notify_message' => __('protection-review.notify_message'),
            'max_concurrency' => 10, 'enabled' => true,
        ] + MaintenanceInput::values([]);
    }

    /**
     * @param  array<string,mixed>  $schedule  ProtectionPresenter::schedule()
     * @return array<string,mixed>
     */
    private function valuesFor(array $schedule): array
    {
        $recurrence = (array) ($schedule['recurrence'] ?? []);
        $notify = (array) ($schedule['notify'] ?? []);
        $target = (array) ($schedule['target'] ?? []);

        return [
            'name' => $schedule['name'] ?? '',
            'description' => $schedule['description'] ?? '',
            'target_type' => $target['type'] ?? 'all',
            'target_group_id' => ($target['type'] ?? null) === 'group' ? ($target['id'] ?? '') : '',
            'target_device' => ($target['type'] ?? null) === 'device' ? ($target['id'] ?? '') : '',
            'recurrence_type' => $recurrence['type'] ?? 'weekly',
            'recurrence_interval' => $recurrence['interval'] ?? 1,
            'weekdays' => $recurrence['weekdays'] ?? [],
            'day_of_month' => $recurrence['day_of_month'] ?? 1,
            'start_date' => $recurrence['start_date'] ?? '',
            'end_date' => $recurrence['end_date'] ?? '',
            'local_start_time' => $schedule['local_start_time'] ?? '19:00',
            'timezone' => $schedule['timezone'] ?? config('app.timezone', 'UTC'),
            'duration_minutes' => $schedule['duration_minutes'] ?? 120,
            'require_no_users' => (bool) ($schedule['require_no_users'] ?? false),
            'restart_delay_seconds' => $schedule['restart_delay_seconds'] ?? 120,
            'notify_title' => $notify['title'] ?? '',
            'notify_message' => $notify['message'] ?? '',
            'max_concurrency' => $schedule['max_concurrency'] ?? 10,
            'enabled' => (bool) ($schedule['enabled'] ?? true),
        ] + MaintenanceInput::values($schedule['tasks'] ?? []);
    }

    /**
     * Form values to the typed array MaintenanceScheduleService expects.
     *
     * @return array<string,mixed>
     */
    private function scheduleInput(Request $request): array
    {
        $in = $request->all();
        $targetType = (string) ($in['target_type'] ?? '');

        $targetId = match ($targetType) {
            'group' => strtolower(trim((string) ($in['target_group_id'] ?? ''))),
            'device' => $this->resolveDevice((string) ($in['target_device'] ?? '')),
            default => null,
        };

        $time = trim((string) ($in['local_start_time'] ?? ''));
        $description = trim((string) ($in['description'] ?? ''));
        $endDate = trim((string) ($in['end_date'] ?? ''));

        return [
            'name' => trim((string) ($in['name'] ?? '')),
            'description' => $description !== '' ? $description : null,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'recurrence_type' => (string) ($in['recurrence_type'] ?? ''),
            'recurrence_interval' => $this->number($in['recurrence_interval'] ?? 1),
            'weekdays' => array_map(fn ($day) => $this->number($day), array_values((array) ($in['weekdays'] ?? []))),
            'day_of_month' => ($in['day_of_month'] ?? '') === '' ? null : $this->number($in['day_of_month']),
            'start_date' => trim((string) ($in['start_date'] ?? '')),
            'end_date' => $endDate !== '' ? $endDate : null,
            'local_start_time' => strlen($time) >= 5 ? substr($time, 0, 5) : $time,
            'timezone' => trim((string) ($in['timezone'] ?? '')),
            'duration_minutes' => $this->number($in['duration_minutes'] ?? null),
            'tasks' => MaintenanceInput::tasks($in),
            'require_no_users' => filter_var($in['require_no_users'] ?? false, FILTER_VALIDATE_BOOLEAN),
            // The engine refuses lock_users in this build, so the pages never request it.
            'lock_users' => false,
            'on_failure' => 'refreeze',
            'restart_delay_seconds' => $this->number($in['restart_delay_seconds'] ?? 120),
            'notify' => MaintenanceInput::notify($in, 'notify_title', 'notify_message'),
            'max_concurrency' => $this->number($in['max_concurrency'] ?? 10),
            'enabled' => filter_var($in['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function blackoutInput(Request $request): array
    {
        $in = $request->all();
        $targetType = (string) ($in['target_type'] ?? 'all');
        $zone = trim((string) ($in['timezone'] ?? '')) !== '' ? trim((string) $in['timezone']) : (string) config('app.timezone', 'UTC');
        // An unknown zone was stored as UTC without a word; the schedule form refuses it the same way.
        if (! in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw ProtectionException::validation(['timezone' => ['The time zone must be a valid IANA time zone such as Europe/Nicosia.']]);
        }
        $reason = trim((string) ($in['reason'] ?? ''));

        return [
            'name' => trim((string) ($in['name'] ?? '')),
            'starts_at' => $this->localToIso((string) ($in['starts_at'] ?? ''), $zone),
            'ends_at' => $this->localToIso((string) ($in['ends_at'] ?? ''), $zone),
            'target_type' => $targetType,
            'target_id' => match ($targetType) {
                'group' => strtolower(trim((string) ($in['target_group_id'] ?? ''))),
                'device' => $this->resolveDevice((string) ($in['target_device'] ?? '')),
                default => null,
            },
            'reason' => $reason !== '' ? $reason : null,
            'enabled' => filter_var($in['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * Integers stay integers, everything else is passed through unchanged so the service reports it as invalid.
     */
    private function number(mixed $value): mixed
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1 ? (int) trim($value) : $value;
    }

    /**
     * A wall-clock value from a datetime-local input in the chosen zone, as an ISO-8601 string with offset.
     */
    private function localToIso(string $value, string $zone): string
    {
        $value = trim($value);
        try {
            return CarbonImmutable::parse($value, $zone)->toIso8601String();
        } catch (\Throwable) {
            return $value;
        }
    }

    /**
     * A device by id or exact (case-insensitive) hostname; null when nothing was typed.
     */
    private function resolveDevice(string $input): ?string
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }
        if (Str::isUuid($input)) {
            return strtolower($input);
        }

        $matches = Device::query()->whereRaw('LOWER(hostname) = ?', [mb_strtolower($input)])->limit(2)->pluck('id');
        if ($matches->count() > 1) {
            throw ProtectionException::validation(['target_device' => ['More than one device is called "'.$input.'". Use its device id.']]);
        }

        if ($matches->first() === null) {
            throw ProtectionException::validation(['target_device' => ['No device named "'.$input.'" was found. Type the exact hostname or the device id.']]);
        }

        return (string) $matches->first();
    }

    /**
     * @param  list<array<string,mixed>>  $tasks
     * @return array<string,string>
     */
    private function packageLabels(array $tasks): array
    {
        $ids = collect($tasks)->where('type', 'package')->pluck('package_version_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        $versions = PackageVersion::query()->whereIn('id', $ids)->get(['id', 'package_id', 'version']);
        $names = PackageModel::query()->whereIn('id', $versions->pluck('package_id')->unique()->all())->pluck('name', 'id');

        return $versions->mapWithKeys(fn (PackageVersion $v) => [(string) $v->id => trim(($names[$v->package_id] ?? 'Package').' '.$v->version)])->all();
    }
}

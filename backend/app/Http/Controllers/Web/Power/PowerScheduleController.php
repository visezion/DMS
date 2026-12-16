<?php

namespace App\Http\Controllers\Web\Power;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Power\PowerReadiness;
use App\Models\Power\PowerSchedule;
use App\Models\Power\PowerScheduleRun;
use App\Models\Power\PowerScheduleTarget;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Power\BiosPassword;
use App\Services\Power\PowerDayPlan;
use App\Services\Power\PowerEnergyEstimator;
use App\Services\Power\PowerPrepare;
use App\Services\Power\PowerRelayPlanner;
use App\Services\Power\PowerWake;
use App\Services\Power\PowerScheduleRunner;
use App\Services\Power\PowerScheduleService;
use App\Services\Power\PowerScheduleTimes;
use App\Services\Power\PowerSettings;
use App\Services\Power\PowerTargets;
use App\Services\Security\ActionConfirmation;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Power schedules: wake PCs before people start work and shut them down when the day is over. Creating, changing and switching on a
 * schedule, and the "run now" buttons, ask for the admin's own password and are audited. Nothing here talks to a PC: the commands are
 * the normal power and wake_on_lan commands of the protection module.
 */
class PowerScheduleController extends Controller
{
    public function __construct(
        private readonly PowerScheduleService $schedules,
        private readonly PowerScheduleRunner $runner,
        private readonly PowerTargets $targets,
        private readonly ActionConfirmation $confirmation,
        private readonly PowerPrepare $prepare,
        private readonly BiosPassword $bios,
        private readonly PowerRelayPlanner $relays,
    ) {
    }

    public function index(Request $request): View
    {
        $schedules = PowerSchedule::query()->orderBy('name')->get();
        $targets = PowerScheduleTarget::query()->get()->groupBy('schedule_id');
        $reach = [];
        $next = [];
        $plans = [];
        $covered = [];
        $soonest = null;
        $now = CarbonImmutable::now();
        $displayZone = (string) config('app.timezone', 'UTC');
        foreach ($schedules as $s) {
            $ids = $this->targets->deviceIds($s);
            $reach[$s->id] = count($ids);
            $next[$s->id] = $s->enabled ? $this->nextAction($s, $now) : null;
            $plans[$s->id] = PowerDayPlan::forDay($s, $now, $displayZone);
            if ($s->enabled) {
                foreach ($ids as $id) {
                    $covered[$id] = true;
                }
                if ($next[$s->id] !== null && ($soonest === null || $next[$s->id]['at']->lt($soonest['at']))) {
                    $soonest = $next[$s->id] + ['schedule' => $s];
                }
            }
        }
        $lastRuns = [];
        foreach (PowerScheduleRun::query()->orderByDesc('scheduled_for')->limit(400)->get() as $r) {
            $lastRuns[$r->schedule_id][$r->action] ??= $r;
        }
        $overlaps = $this->targets->overlaps($schedules->where('enabled', true));
        $names = Device::query()->whereIn('id', array_slice(array_keys($overlaps), 0, 30))->pluck('hostname', 'id');

        return view('admin.power.index', [
            'schedules' => $schedules, 'targets' => $targets, 'reach' => $reach, 'next' => $next, 'lastRuns' => $lastRuns,
            'plans' => $plans, 'covered' => count($covered), 'soonest' => $soonest, 'now' => $now, 'displayZone' => $displayZone,
            'overlaps' => $overlaps, 'overlapNames' => $names, 'energy' => app(PowerEnergyEstimator::class)->lastDays(30),
            'settings' => ['watts' => app(PowerSettings::class)->wattsPerPc(), 'price' => app(PowerSettings::class)->pricePerKwh(), 'currency' => app(PowerSettings::class)->currency()],
            'can' => $this->can($request)
        ]);
    }

    public function create(Request $request): View
    {
        $schedule = new PowerSchedule(['name' => '', 'enabled' => true, 'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => PowerSettings::defaultTimezone(),
            'skip_if_signed_in' => true, 'warn_minutes' => 10, 'exclude_dates' => [], 'keep_relay' => true]);

        return view('admin.power.form', $this->formData($schedule, ['groups' => [], 'devices' => []]));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->confirm($request, 'power.schedule.create', 'new');
        $schedule = $this->schedules->create($this->schedules->validated($this->input($request)), $request->user()?->id);

        return redirect()->route('admin.power.show', ['scheduleId' => $schedule->id])->with('status', $schedule->enabled ? 'Power schedule saved and turned on.' : 'Power schedule saved. It is turned off.');
    }

    public function edit(string $scheduleId): View
    {
        $schedule = PowerSchedule::query()->findOrFail($scheduleId);

        return view('admin.power.form', $this->formData($schedule, $this->schedules->targetIds($schedule)));
    }

    public function update(string $scheduleId, Request $request): RedirectResponse
    {
        $schedule = PowerSchedule::query()->findOrFail($scheduleId);
        $this->confirm($request, 'power.schedule.update', (string) $schedule->id);
        $this->schedules->update($schedule, $this->schedules->validated($this->input($request), $schedule), $request->user()?->id);

        return redirect()->route('admin.power.show', ['scheduleId' => $schedule->id])->with('status', 'Power schedule saved.');
    }

    public function show(string $scheduleId, Request $request): View
    {
        $schedule = PowerSchedule::query()->findOrFail($scheduleId);
        $ids = $this->targets->deviceIds($schedule);
        $t = $this->schedules->targetIds($schedule);
        $runs = PowerScheduleRun::query()->where('schedule_id', $schedule->id)->orderByDesc('scheduled_for')->limit(30)->get();
        $others = PowerSchedule::query()->where('id', '!=', $schedule->id)->where('enabled', true)->get();
        $overlap = [];
        foreach ($others as $o) {
            $shared = array_values(array_intersect($ids, $this->targets->deviceIds($o)));
            if ($shared !== []) {
                $overlap[] = ['schedule' => $o, 'count' => count($shared)];
            }
        }

        $targetDevices = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Device::query()->whereIn('id', $chunk)->orderBy('hostname')->get() as $d) {
                $targetDevices[(string) $d->id] = $d;
            }
        }

        return view('admin.power.show', [
            'targetDevices' => $targetDevices, 'readiness' => PowerReadiness::query()->whereIn('device_id', array_slice($ids, 0, 1000))->get()->keyBy('device_id'),
            'relayRows' => $this->relays->overview($targetDevices, (bool) $schedule->keep_relay), 'biosPasswordSet' => $this->bios->isSet(),
            'schedule' => $schedule, 'reach' => count($ids), 'runs' => $runs, 'overlap' => $overlap, 'next' => $this->nextAction($schedule, CarbonImmutable::now()),
            'groupNames' => DeviceGroup::query()->whereIn('id', $t['groups'])->orderBy('name')->pluck('name', 'id'),
            'deviceNames' => Device::query()->whereIn('id', $t['devices'])->orderBy('hostname')->pluck('hostname', 'id'),
            'can' => $this->can($request),
        ]);
    }

    public function toggle(string $scheduleId, Request $request): RedirectResponse
    {
        $schedule = PowerSchedule::query()->findOrFail($scheduleId);
        $enable = ! $schedule->enabled;
        if ($enable) {
            $this->confirm($request, 'power.schedule.enable', (string) $schedule->id);
        }
        $this->schedules->setEnabled($schedule, $enable, $request->user()?->id);

        return back()->with('status', $enable ? 'Power schedule turned on.' : 'Power schedule turned off.');
    }

    public function destroy(string $scheduleId, Request $request): RedirectResponse
    {
        $schedule = PowerSchedule::query()->findOrFail($scheduleId);
        $this->schedules->delete($schedule, $request->user()?->id);

        return redirect()->route('admin.power.index')->with('status', 'Power schedule deleted. PCs that were already told to shut down still do.');
    }

    /** "Run shutdown now" / "Wake now": the schedule's own action on its PCs at once, with the same safeguards. */
    public function run(string $scheduleId, string $action, Request $request): RedirectResponse
    {
        abort_unless(in_array($action, PowerScheduleTimes::ACTIONS, true), 404);
        $schedule = PowerSchedule::query()->findOrFail($scheduleId);
        $this->confirm($request, 'power.run.'.$action, (string) $schedule->id);
        $recent = PowerScheduleRun::query()->where('schedule_id', $schedule->id)->where('action', $action)->where('trigger', 'manual')
            ->where('created_at', '>=', CarbonImmutable::now()->subSeconds(60))->exists();
        if ($recent) {
            return back()->withErrors(['run' => 'This was just started. Wait a moment before you start it again.']);
        }
        $run = $this->runner->start($schedule, $action, CarbonImmutable::now()->startOfSecond(), 'manual', $request->user()?->id);
        if ($run === null) {
            return back()->withErrors(['run' => 'This was just started. Wait a moment before you start it again.']);
        }

        return redirect()->route('admin.power.show', ['scheduleId' => $schedule->id])->with('status', $action === 'shutdown'
            ? 'Shutdown started: '.$run->sent.' PC(s) were told to shut down, '.($run->skipped_signed_in + $run->skipped_busy + $run->offline + $run->failed).' were left alone.'
            : 'Wake started: '.$run->sent.' wake signal(s) were sent, '.$run->already_on.' PC(s) were already on, '.$run->failed.' could not be woken.');
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'watts_per_pc' => ['required', 'integer', 'between:1,2000'],
            'price_per_kwh' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'currency' => ['nullable', 'string', 'max:12'],
        ]);
        app(PowerEnergyEstimator::class)->forget();
        app(PowerSettings::class)->save((int) $data['watts_per_pc'], isset($data['price_per_kwh']) && $data['price_per_kwh'] !== null ? (float) $data['price_per_kwh'] : null, (string) ($data['currency'] ?? ''), $request->user()?->id);
        app(AuditLogger::class)->log('power.settings.update', 'power_schedule', 'settings', null, ['watts_per_pc' => (int) $data['watts_per_pc']], $request->user()?->id);

        return back()->with('status', 'Energy settings saved.');
    }

    /** Check / Prepare / Undo for every PC of a schedule. Check only reads; Prepare and Undo change the PCs and ask for the admin's password. */
    public function readiness(string $scheduleId, string $mode, Request $request): RedirectResponse
    {
        abort_unless(in_array($mode, PowerWake::MODES, true), 404);
        $schedule = PowerSchedule::query()->findOrFail($scheduleId);
        if ($mode !== 'check') {
            $this->confirm($request, 'power.readiness.'.$mode, (string) $schedule->id);
        }

        return back()->with('status', $this->prepareSummary($this->prepare->request($this->targets->deviceIds($schedule), $mode, $request->boolean('bios'), $request->user())));
    }

    /** The same for one PC (device page). */
    public function deviceReadiness(string $deviceId, string $mode, Request $request): RedirectResponse
    {
        abort_unless(in_array($mode, PowerWake::MODES, true), 404);
        $device = Device::query()->findOrFail($deviceId);
        if ($mode !== 'check') {
            $this->confirm($request, 'power.readiness.'.$mode, (string) $device->id);
        }

        return back()->with('status', $this->prepareSummary($this->prepare->request([(string) $device->id], $mode, $request->boolean('bios'), $request->user())));
    }

    /** Marks or unmarks a PC as the preferred wake relay of its network. */
    public function relay(string $deviceId, Request $request): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $mark = $request->boolean('wake_relay');
        $device->forceFill(['wake_relay' => $mark])->save();
        app(AuditLogger::class)->log('power.relay.'.($mark ? 'mark' : 'unmark'), 'device', (string) $device->id, null, ['hostname' => $device->hostname], $request->user()?->id);

        return back()->with('status', $mark ? 'This PC is now the preferred wake relay of its network.' : 'This PC is no longer marked as a wake relay.');
    }

    public function biosPassword(Request $request): RedirectResponse
    {
        $data = $request->validate(['bios_password' => ['required', 'string', 'min:1', 'max:'.BiosPassword::MAX_LENGTH]] + ActionConfirmation::rule());
        $this->confirm($request, 'power.bios_password.confirm', 'settings');
        $this->bios->save((string) $data['bios_password'], $request->user()?->id);

        return back()->with('status', 'The BIOS password is saved. It is stored encrypted and is not shown again.');
    }

    public function clearBiosPassword(Request $request): RedirectResponse
    {
        $this->confirm($request, 'power.bios_password.clear', 'settings');
        $this->bios->clear($request->user()?->id);

        return back()->with('status', 'The BIOS password was removed.');
    }

    /** @param array<string,array{status:string,hostname:string}> $results */
    private function prepareSummary(array $results): string
    {
        $count = fn (string $s) => count(array_filter($results, fn ($r) => $r['status'] === $s));
        $parts = [$count(PowerPrepare::QUEUED).' PC(s) were asked'];
        if ($count(PowerPrepare::NEEDS_AGENT) > 0) {
            $parts[] = $count(PowerPrepare::NEEDS_AGENT).' PC(s) need agent 1.15.0 and were skipped';
        }
        if ($count(PowerPrepare::NEEDS_CHECK) > 0) {
            $parts[] = $count(PowerPrepare::NEEDS_CHECK).' PC(s) were skipped: run Check readiness first so DMS gets this PC\'s key for the BIOS password';
        }

        return implode('; ', $parts).'. The results appear below when the PCs answer.';
    }

    /** @return array{action:string,at:CarbonImmutable}|null the next wake or shutdown of the schedule */
    private function nextAction(PowerSchedule $s, CarbonImmutable $now): ?array
    {
        $best = null;
        foreach (PowerScheduleTimes::ACTIONS as $action) {
            $at = PowerScheduleTimes::next($s, $action, $now);
            if ($at !== null && ($best === null || $at->lt($best['at']))) {
                $best = ['action' => $action, 'at' => $at];
            }
        }

        return $best;
    }

    private function confirm(Request $request, string $action, string $id): void
    {
        $request->validate(ActionConfirmation::rule());
        $this->confirmation->require($request->user(), $request->input(ActionConfirmation::FIELD), $action, 'power_schedule', $id);
    }

    /** @return array<string,mixed> */
    private function input(Request $request): array
    {
        $in = $request->all();
        $in['days'] = array_map('intval', (array) $request->input('days', []));
        $in['skip_if_signed_in'] = $request->boolean('skip_if_signed_in');
        $in['enabled'] = $request->boolean('enabled');
        $in['keep_relay'] = $request->boolean('keep_relay');
        $in['exclude_dates'] = PowerScheduleService::parseDates((string) $request->input('exclude_dates', ''));

        return $in;
    }

    /**
     * @param  array{groups:list<string>,devices:list<string>}  $selected
     * @return array<string,mixed>
     */
    private function formData(PowerSchedule $schedule, array $selected): array
    {
        $old = old('group_ids');

        return [
            'schedule' => $schedule, 'selected' => ['groups' => is_array($old) ? $old : $selected['groups'], 'devices' => is_array(old('device_ids')) ? old('device_ids') : $selected['devices']],
            'groups' => DeviceGroup::query()->orderBy('name')->limit(500)->get(['id', 'name']),
            'devices' => Device::query()->orderBy('hostname')->limit(1000)->get(['id', 'hostname']),
            'zones' => \DateTimeZone::listIdentifiers(),
        ];
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        $u = $request->user();

        return ['manage' => $u instanceof User && $u->hasPermission('power.manage')];
    }
}

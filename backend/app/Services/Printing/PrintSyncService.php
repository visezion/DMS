<?php

namespace App\Services\Printing;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Services\Devices\DeviceDecommissionService;
use App\Services\Jobs\JobHousekeeping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decides when a PC gets a print_sync job and creates it: one job per device carrying the whole desired state
 * (PrintDesiredState), never fanned out from a group. A newer job supersedes pending older ones, a job with the same desired hash as
 * a pending one is not queued twice, and a PC that cannot run it (module off, old agent, not Windows, being removed) is "refused"
 * with the reason stored, never queued. Jobs are created only here (see JobAdminController and ProtectionJobGuard).
 */
class PrintSyncService
{
    /** Open run states of a job that still has work to do on the PC. */
    private const OPEN_RUNS = ['pending', 'running'];

    /** Automatic tries of one failing desired state before the reconciler stops (an edit or "Sync now" starts again). */
    public const MAX_ATTEMPTS = 8;

    public function __construct(
        private readonly PrintingSettings $settings,
        private readonly PrintDesiredState $desired,
        private readonly JobHousekeeping $housekeeping,
    ) {
    }

    /** Why this PC cannot get a print_sync job right now, or null when it can. */
    public function refusal(Device $device): ?string
    {
        if (! $this->settings->enabled()) {
            return 'Printing is turned off for this organization.';
        }
        if (app(DeviceDecommissionService::class)->activeFor((string) $device->id) !== null) {
            return $device->hostname.' is being removed from DMS, so printers are not changed on it.';
        }

        return $this->deviceRefusal($device);
    }

    /** The refusal that holds even while a PC is being removed or the module is off: not Windows, agent too old. */
    public function deviceRefusal(Device $device): ?string
    {
        $os = trim((string) $device->os_name);
        if ($os !== '' && stripos($os, 'windows') === false) {
            return $device->hostname.' does not run Windows, so printers cannot be deployed to it.';
        }
        $version = (string) $device->agent_version;
        if ($version === '' || version_compare(preg_replace('/[^0-9.].*$/', '', $version) ?: '0', PrintingRules::MIN_AGENT_VERSION, '<')) {
            return $device->hostname.' runs agent '.($version !== '' ? $version : 'unknown').'. Printing needs agent '.PrintingRules::MIN_AGENT_VERSION.' or newer.';
        }

        return null;
    }

    /**
     * Marks PCs as needing a fresh look at their printers. Cheap: no job is created here, the reconciler (or syncNow) does that.
     * While the module is off only PCs that already have a row are marked, so turning printing off costs nothing.
     *
     * @param  list<string>  $deviceIds
     */
    public function markDirty(array $deviceIds): void
    {
        $deviceIds = array_values(array_unique(array_filter(array_map('strval', $deviceIds))));
        if ($deviceIds === []) {
            return;
        }
        $enabled = $this->settings->enabled();
        foreach (array_chunk($deviceIds, 500) as $chunk) {
            $devices = Device::query()->whereIn('id', $chunk)->get(['id', 'tenant_id']);
            $existing = PrintDeviceSync::query()->whereIn('device_id', $devices->pluck('id')->all())->pluck('id', 'device_id');
            foreach ($devices as $device) {
                if ($existing->has($device->id)) {
                    PrintDeviceSync::query()->where('id', $existing[$device->id])->update(['dirty' => true, 'next_attempt_at' => null, 'updated_at' => now()]);
                } elseif ($enabled) {
                    PrintDeviceSync::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'device_id' => $device->id, 'dirty' => true, 'status' => 'idle']);
                }
            }
        }
    }

    /**
     * The PCs a printer reaches: assigned to them directly or through a group.
     *
     * @return list<string>
     */
    public function devicesForPrinter(Printer $printer): array
    {
        $assignments = PrinterAssignment::query()->where('printer_id', $printer->id)->get(['target_type', 'target_id']);
        $ids = $assignments->where('target_type', 'device')->pluck('target_id')->map(fn ($id) => (string) $id)->all();
        $groups = $assignments->where('target_type', 'group')->pluck('target_id')->map(fn ($id) => (string) $id)->all();
        foreach ($groups as $groupId) {
            $ids = array_merge($ids, $this->devicesForGroup($groupId));
        }
        // Through the print profiles that contain the printer.
        $profileIds = \App\Models\Printing\PrintProfilePrinter::query()->where('printer_id', $printer->id)->pluck('profile_id')->unique()->all();
        foreach (\App\Models\Printing\PrintProfile::query()->whereIn('id', $profileIds)->where('enabled', true)->get() as $profile) {
            $ids = array_merge($ids, $this->devicesForProfile($profile));
        }

        return array_values(array_unique($ids));
    }

    /**
     * Every PC that some printer is assigned to (directly or through a group), as a set [device id => true].
     *
     * @return array<string,true>
     */
    public function assignedDeviceIds(): array
    {
        $targets = PrinterAssignment::query()->get(['target_type', 'target_id'])->concat(self::profileTargets());
        $ids = $targets->where('target_type', 'device')->pluck('target_id')->map(fn ($id) => (string) $id)->all();
        $groups = $targets->where('target_type', 'group')->pluck('target_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
        if ($groups !== []) {
            $tenant = \App\Support\Tenancy::currentId();
            $ids = array_merge($ids, DB::table('device_group_memberships')
                ->join('device_groups', 'device_groups.id', '=', 'device_group_memberships.device_group_id')
                ->whereIn('device_group_memberships.device_group_id', $groups)
                ->when($tenant !== null, fn ($q) => $q->where('device_groups.tenant_id', $tenant))
                ->pluck('device_group_memberships.device_id')->map(fn ($id) => (string) $id)->all());
        }

        return array_fill_keys(array_values(array_unique($ids)), true);
    }

    /**
     * Of the given device ids, the PCs that are meant to get something from DMS: a printer (directly or through a group) or the
     * PaperCut client settings. PCs that are not meant for anything are never "refused", whatever their agent version.
     *
     * @param  array<string,mixed>  $deviceIdsByKey  keys are device ids
     * @return array<string,mixed> the same array without the PCs nothing is meant for
     */
    public function onlyMeant(array $deviceIdsByKey): array
    {
        if ($deviceIdsByKey === []) {
            return [];
        }
        if ($this->desired->managesPaperCutClient()) {
            return $deviceIdsByKey;
        }

        return array_intersect_key($deviceIdsByKey, $this->assignedDeviceIds());
    }

    /**
     * The targets of the enabled print profiles (assignments of disabled profiles reach nothing).
     *
     * @return \Illuminate\Support\Collection<int,\App\Models\Printing\PrintProfileAssignment>
     */
    public static function profileTargets(): \Illuminate\Support\Collection
    {
        $enabled = \App\Models\Printing\PrintProfile::query()->where('enabled', true)->pluck('id')->all();

        return $enabled === [] ? collect() : \App\Models\Printing\PrintProfileAssignment::query()->whereIn('profile_id', $enabled)->get(['target_type', 'target_id']);
    }

    /** @return list<string> every PC a print profile reaches now (assigned to it, or to a group it is in) */
    public function devicesForProfile(\App\Models\Printing\PrintProfile $profile): array
    {
        if (! $profile->enabled) {
            return []; // a turned off profile reaches no PC
        }
        $assignments = \App\Models\Printing\PrintProfileAssignment::query()->where('profile_id', $profile->id)->get(['target_type', 'target_id']);
        $ids = $assignments->where('target_type', 'device')->pluck('target_id')->map(fn ($id) => (string) $id)->all();
        foreach ($assignments->where('target_type', 'group')->pluck('target_id')->map(fn ($id) => (string) $id)->unique() as $groupId) {
            $ids = array_merge($ids, $this->devicesForGroup($groupId));
        }

        return array_values(array_unique($ids));
    }

    /** @return list<string> the members of a group of this organization */
    public function devicesForGroup(string $groupId): array
    {
        $tenant = \App\Support\Tenancy::currentId();

        return DB::table('device_group_memberships')
            ->join('device_groups', 'device_groups.id', '=', 'device_group_memberships.device_group_id')
            ->where('device_group_memberships.device_group_id', $groupId)
            ->when($tenant !== null, fn ($q) => $q->where('device_groups.tenant_id', $tenant))
            ->pluck('device_group_memberships.device_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    /** Marks and queues at once (the "Sync now" button and edits that must go out immediately). Bounded. */
    public function syncNow(array $deviceIds, int $limit = 200): int
    {
        $this->markDirty($deviceIds);
        $queued = 0;
        foreach (Device::query()->whereIn('id', array_slice(array_values(array_unique($deviceIds)), 0, $limit))->get() as $device) {
            if ($this->queueFor($device) !== null) {
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Brings one PC up to date: queues a print_sync when its desired state differs from what was applied or queued.
     * Returns the new job, or null when nothing was queued (refused, up to date, same job already pending, waiting for back-off).
     *
     * @param  bool  $force  queue even when the applied state looks the same (used by "Sync now" and the daily re-check)
     */
    public function queueFor(Device $device, bool $force = false): ?DmsJob
    {
        $sync = $this->syncRow($device);
        $reason = $this->refusal($device);
        if ($reason !== null) {
            $sync->forceFill(['status' => 'refused', 'refusal' => $reason, 'dirty' => false, 'next_attempt_at' => null])->save();

            return null;
        }

        $state = $this->desired->forDevice($device);
        $hash = $state['hash'];
        $empty = ($state['payload']['printers'] ?? []) === [] && ($state['payload']['papercut'] ?? null) === null;

        if (! $force && $this->upToDate($sync, $hash, $empty)) {
            $sync->forceFill(['desired_hash' => $hash, 'dirty' => false, 'refusal' => null, 'updated_at' => now()])->save();

            return null;
        }
        if ($this->hasOpenRun($device, $hash)) {
            $sync->forceFill(['desired_hash' => $hash, 'queued_hash' => $hash, 'dirty' => false, 'refusal' => null, 'updated_at' => now()])->save();

            return null;
        }
        if (! $force && ! $sync->dirty && $sync->queued_hash === $hash && $sync->next_attempt_at !== null && $sync->next_attempt_at->isFuture()) {
            $sync->forceFill(['updated_at' => now()])->save();

            return null; // the last try with this state failed: wait for the back-off
        }
        if (! $force && ! $sync->dirty && $sync->status === 'failed' && $sync->queued_hash === $hash && (int) $sync->attempts >= self::MAX_ATTEMPTS) {
            return null; // gave up on this exact state: an edit (dirty) or "Sync now" tries again
        }
        if ($empty && $sync->applied_hash === null && $sync->queued_hash === null) {
            $sync->forceFill(['desired_hash' => $hash, 'dirty' => false, 'status' => 'idle', 'refusal' => null, 'updated_at' => now()])->save();

            return null; // nothing wanted and nothing ever sent: no job for a PC without printers
        }

        return $this->dispatch($device, $sync, $state);
    }

    /**
     * Decommission: takes every DMS printer (and the PaperCut config DMS wrote) off the PC. Returns the job, or null when the PC
     * has no DMS printers, cannot run the job (old agent, not Windows) or the same removal is already pending.
     */
    public function queueRemoveAll(Device $device, ?int $actorId = null): ?DmsJob
    {
        $sync = $this->syncRow($device);
        $hasPrinters = PrintDeviceState::query()->where('device_id', $device->id)->exists();
        $papercutManaged = $this->papercutWasManaged($sync);
        if (! $hasPrinters && ! $papercutManaged) {
            return null;
        }
        if ($this->deviceRefusal($device) !== null) {
            return null;
        }
        $state = $this->desired->removeAll($papercutManaged);
        if ($this->hasOpenRun($device, $state['hash'])) {
            return null;
        }

        return $this->dispatch($device, $sync, $state, $actorId);
    }

    /**
     * @param  array{payload:array<string,mixed>,hash:string,skipped:list<string>}  $state
     */
    private function dispatch(Device $device, PrintDeviceSync $sync, array $state, ?int $actorId = null): DmsJob
    {
        return DB::transaction(function () use ($device, $sync, $state, $actorId): DmsJob {
            $this->supersedePending($device);
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $device->tenant_id,
                'job_type' => PrintingRules::JOB_SYNC,
                'status' => 'queued',
                'priority' => 50,
                'payload' => $state['payload'],
                'target_type' => 'device',
                'target_id' => $device->id,
                'created_by' => $actorId,
                'expires_at' => now()->addMinutes(max(1, (int) config('printing.job_ttl_minutes', 120))),
            ]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

            $attempts = ((int) $sync->attempts) + 1;
            $sync->forceFill([
                'desired_hash' => $state['hash'], 'queued_hash' => $state['hash'], 'status' => 'queued', 'refusal' => null, 'dirty' => false,
                'attempts' => $attempts, 'next_attempt_at' => now()->addMinutes(self::backoffMinutes($attempts)), 'last_job_id' => $job->id,
            ])->save();

            return $job;
        });
    }

    /** Minutes to wait before the same state is sent again after a failure: 5, 10, 20, ... capped at 4 hours. */
    public static function backoffMinutes(int $attempts): int
    {
        return min(240, 5 * (2 ** max(0, min(10, $attempts - 1))));
    }

    private function upToDate(PrintDeviceSync $sync, string $hash, bool $empty): bool
    {
        if ($sync->applied_hash !== $hash || ! in_array($sync->status, ['applied', 'partial'], true)) {
            return false;
        }
        if ($empty) {
            return true;
        }
        $hours = (int) config('printing.resync_hours', 24);

        return $hours <= 0 || ($sync->last_result_at !== null && $sync->last_result_at->gt(now()->subHours($hours)));
    }

    private function syncRow(Device $device): PrintDeviceSync
    {
        return PrintDeviceSync::query()->firstOrCreate(
            ['device_id' => $device->id],
            ['id' => (string) Str::uuid(), 'tenant_id' => $device->tenant_id, 'dirty' => true, 'status' => 'idle'],
        );
    }

    /** Ids of print_sync jobs of this PC that still have a run in one of the given states. */
    private function openJobs(Device $device, array $runStates): \Illuminate\Support\Collection
    {
        return DmsJob::query()
            ->where('job_type', PrintingRules::JOB_SYNC)->where('target_type', 'device')->where('target_id', $device->id)
            ->whereIn('id', JobRun::query()->where('device_id', $device->id)->whereIn('status', $runStates)->select('job_id'))
            ->whereIn('status', ['queued', 'running'])
            ->get(['id', 'payload']);
    }

    private function hasOpenRun(Device $device, string $hash): bool
    {
        return $this->openJobs($device, self::OPEN_RUNS)->contains(fn (DmsJob $j) => (($j->payload['desired_hash'] ?? null) === $hash));
    }

    /** Cancels print_sync jobs the PC has not started yet (a running one cannot be taken back; its late result is ignored). */
    private function supersedePending(Device $device): void
    {
        $ids = $this->openJobs($device, ['pending'])->pluck('id')->map(fn ($id) => (string) $id)->all();
        if ($ids !== []) {
            $this->housekeeping->cancelJobs($ids, 'superseded');
        }
    }

    private function papercutWasManaged(PrintDeviceSync $sync): bool
    {
        if ($sync->last_job_id === null) {
            return false;
        }
        $job = DmsJob::query()->find($sync->last_job_id);

        return $job !== null && is_array($job->payload) && is_array($job->payload['papercut'] ?? null) && ($job->payload['papercut']['present'] ?? false) === true;
    }
}

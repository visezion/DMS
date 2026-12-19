<?php

namespace App\Services\Patch;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\Patch\PatchRing;
use App\Models\Patch\PatchRun;
use App\Models\Patch\PatchRunDevice;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates, approves, rejects and cancels patch runs. The work itself is done by PatchRunEngine.
 *
 * A run that includes protected PCs thaws them, so it needs one confirmation with an admin's own password. A person scheduling it confirms
 * while creating (the run is approved at once); a run created without a confirmation (automation) waits in awaiting_approval for one admin.
 * Only people create or approve runs: AI assistants and automation may recommend, never run.
 */
class PatchRunService
{
    public function __construct(private readonly AuditLogger $audit, private readonly PatchRingService $rings)
    {
    }

    /**
     * @param  array<string,mixed>  $in  name, ring_id | device_group_id | device_ids[], window_start, window_minutes, on_failure, allow_reboot, max_reboot_cycles, max_concurrency
     * @param  (callable():void)|null  $confirm  checks the acting admin's password; called only when the run touches protected PCs
     *                                           (it throws when the password is wrong). Without it such a run waits for approve().
     */
    public function create(array $in, User $actor, string $actorType, ?callable $confirm = null): PatchRun
    {
        PatchRules::assertHuman($actorType, 'schedule a patch run');

        $ring = ! empty($in['ring_id']) ? PatchRing::query()->find((string) $in['ring_id']) : null;
        if (! empty($in['ring_id']) && ! $ring) {
            throw new PatchException('ring_not_found', 'That ring does not exist.');
        }
        $groupId = ! empty($in['device_group_id']) ? (string) $in['device_group_id'] : null;

        $deviceIds = [];
        if ($ring) {
            $deviceIds = $this->rings->deviceIds($ring);
        } elseif ($groupId) {
            $deviceIds = DB::table('device_group_memberships')->where('device_group_id', $groupId)->pluck('device_id')->all();
        } elseif (is_array($in['device_ids'] ?? null)) {
            $deviceIds = array_values(array_filter($in['device_ids'], 'is_string'));
        }
        $devices = Device::query()->whereIn('id', array_values(array_unique($deviceIds)))->get();
        if ($devices->isEmpty()) {
            if ($ring) {
                throw new PatchException('no_devices', 'The ring you picked has no PCs yet, so there is nobody to patch.');
            }
            if ($groupId) {
                throw new PatchException('no_devices', 'The group you picked has no PCs yet, so there is nobody to patch.');
            }
            throw new PatchException('no_devices', 'Pick a ring, a group or devices: there is nobody to patch.');
        }

        $name = trim((string) ($in['name'] ?? ''));
        $name = $name !== '' ? mb_substr($name, 0, 120) : 'Patch run '.now()->format('Y-m-d H:i');
        $onFailure = (string) ($in['on_failure'] ?? 'keep_maintenance');
        if (! in_array($onFailure, ['keep_maintenance', 'refreeze_anyway'], true)) {
            throw new PatchException('invalid_on_failure', 'On failure: keep the device in maintenance, or re-freeze it anyway.');
        }
        $minutes = (int) ($in['window_minutes'] ?? config('patch.default_window_minutes', 240));
        if ($minutes < 30 || $minutes > 1440) {
            throw new PatchException('invalid_window', 'The window must be between 30 minutes and 24 hours.');
        }
        $start = ! empty($in['window_start']) ? \Illuminate\Support\Carbon::parse((string) $in['window_start']) : now();
        $cycles = max(0, min(3, (int) ($in['max_reboot_cycles'] ?? 2)));
        $concurrency = max(1, min(50, (int) ($in['max_concurrency'] ?? 10)));

        $states = DeviceProtectionState::query()->whereIn('device_id', $devices->pluck('id'))->get()->keyBy('device_id');
        $classes = $devices->mapWithKeys(fn ($d) => [$d->id => PatchEligibility::classify($states->get($d->id))]);
        $touchesProtected = $classes->contains(PatchEligibility::PROTECTED);
        $approveNow = false;
        if ($touchesProtected && $confirm !== null) {
            if (! $actor->hasPermission('protection.operate')) {
                throw new PatchException('protection_permission_required', 'A run that thaws protected PCs also needs the protection operate permission.');
            }
            $confirm();
            $approveNow = true;
        }

        return DB::transaction(function () use ($devices, $classes, $touchesProtected, $approveNow, $name, $ring, $groupId, $start, $minutes, $onFailure, $in, $cycles, $concurrency, $actor): PatchRun {
            $run = PatchRun::query()->create([
                'id' => (string) Str::orderedUuid(),
                'tenant_id' => $actor->tenant_id,
                'name' => $name, 'ring_id' => $ring?->id, 'device_group_id' => $groupId,
                'status' => $touchesProtected && ! $approveNow ? 'awaiting_approval' : 'scheduled',
                'window_start' => $start, 'window_end' => $start->copy()->addMinutes($minutes),
                'on_failure' => $onFailure,
                'allow_reboot' => (bool) ($in['allow_reboot'] ?? true),
                'max_reboot_cycles' => $cycles, 'max_concurrency' => $concurrency,
                'touches_protected' => $touchesProtected, 'requested_by' => $actor->id,
                'approved_by' => $approveNow ? $actor->id : null, 'approved_at' => $approveNow ? now() : null,
            ]);
            foreach ($devices as $device) {
                PatchRunDevice::query()->create([
                    'id' => (string) Str::orderedUuid(), 'tenant_id' => $run->tenant_id, 'run_id' => $run->id, 'device_id' => $device->id,
                    'protected' => $classes[$device->id] === PatchEligibility::PROTECTED,
                    'state' => 'queued', 'state_since' => now(),
                    'timeline' => [['at' => now()->toIso8601String(), 'state' => 'queued', 'text' => 'Waiting for the window to open.']],
                ]);
            }
            $this->audit->log('patch.run.create', 'patch_run', $run->id, null, [
                'name' => $name, 'devices' => $devices->count(), 'touches_protected' => $touchesProtected, 'on_failure' => $onFailure,
            ], $actor->id);
            if ($approveNow) {
                $this->audit->log('patch.run.approve', 'patch_run', $run->id, null, ['name' => $name, 'confirmed_with_password' => true], $actor->id);
            }

            return $run;
        });
    }

    public function approve(PatchRun $run, User $approver, string $actorType): PatchRun
    {
        PatchRules::assertHuman($actorType, 'approve a patch run');
        if ($run->status !== 'awaiting_approval') {
            throw new PatchException('not_awaiting_approval', 'This run is not waiting for approval.');
        }
        if (! $approver->hasPermission('protection.operate')) {
            throw new PatchException('protection_permission_required', 'Approving a run that thaws protected PCs also needs the protection operate permission.');
        }
        $run->forceFill(['status' => 'scheduled', 'approved_by' => $approver->id, 'approved_at' => now()])->save();
        $this->audit->log('patch.run.approve', 'patch_run', $run->id, null, ['name' => $run->name], $approver->id);

        return $run;
    }

    public function reject(PatchRun $run, User $approver, string $actorType): PatchRun
    {
        PatchRules::assertHuman($actorType, 'reject a patch run');
        if ($run->status !== 'awaiting_approval') {
            throw new PatchException('not_awaiting_approval', 'This run is not waiting for approval.');
        }
        $this->finishWithoutRunning($run, 'rejected', 'Rejected before it started.');
        $this->audit->log('patch.run.reject', 'patch_run', $run->id, null, ['name' => $run->name], $approver->id);

        return $run;
    }

    /** Queued devices are skipped. A device that is already being patched is driven to a safe end first (it is never abandoned thawed). */
    public function cancel(PatchRun $run, User $actor, string $actorType): PatchRun
    {
        PatchRules::assertHuman($actorType, 'cancel a patch run');
        if (in_array($run->status, ['completed', 'needs_attention', 'cancelled', 'rejected'], true)) {
            throw new PatchException('run_finished', 'This run is already finished.');
        }
        if (in_array($run->status, ['awaiting_approval', 'scheduled'], true)) {
            $this->finishWithoutRunning($run, 'cancelled', 'Canceled before it started.');
        } else {
            $summary = is_array($run->summary) ? $run->summary : [];
            $summary['cancel_requested'] = true;
            $run->forceFill(['summary' => $summary])->save();
            PatchRunDevice::query()->where('run_id', $run->id)->where('state', 'queued')->get()->each(function (PatchRunDevice $rd): void {
                $timeline = is_array($rd->timeline) ? $rd->timeline : [];
                $timeline[] = ['at' => now()->toIso8601String(), 'state' => 'skipped', 'text' => 'Run canceled before this device started.'];
                $rd->forceFill(['state' => 'skipped', 'result' => 'skipped', 'state_since' => now(), 'timeline' => $timeline])->save();
            });
        }
        $this->audit->log('patch.run.cancel', 'patch_run', $run->id, null, ['name' => $run->name], $actor->id);

        return $run->refresh();
    }

    private function finishWithoutRunning(PatchRun $run, string $status, string $text): void
    {
        PatchRunDevice::query()->where('run_id', $run->id)->get()->each(function (PatchRunDevice $rd) use ($text): void {
            $timeline = is_array($rd->timeline) ? $rd->timeline : [];
            $timeline[] = ['at' => now()->toIso8601String(), 'state' => 'skipped', 'text' => $text];
            $rd->forceFill(['state' => 'skipped', 'result' => 'skipped', 'state_since' => now(), 'timeline' => $timeline])->save();
        });
        $run->forceFill(['status' => $status, 'finished_at' => now(), 'summary' => ['skipped' => $run->devices()->count()]])->save();
    }
}

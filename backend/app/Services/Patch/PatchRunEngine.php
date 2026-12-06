<?php

namespace App\Services\Patch;

use App\Integrations\EventCatalog;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\Patch\PatchRing;
use App\Models\Patch\PatchRun;
use App\Models\Patch\PatchRunDevice;
use App\Models\ProtectionCommand;
use App\Services\AuditLogger;
use App\Services\Integrations\NotificationRouter;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionCommandService;
use Illuminate\Support\Facades\Log;

/**
 * Drives patch runs, one small step per device per tick (scheduler: dms:patch:tick, every minute).
 *
 * Protected PC:  queued -> prescan -> thawing -> applying_policy -> installing -> (rebooting -> verifying -> installing ...) -> verifying
 *                -> refreezing -> done.
 * Other PC:      queued -> prescan -> applying_policy -> installing -> (rebooting) -> verifying -> done.
 *
 * Every wait is bounded. A failure after a protected PC was thawed never re-freezes it silently: the device goes to "attention" (it stays
 * in maintenance, `patch.failed` is raised) unless the run was created with "re-freeze anyway", which still raises the alert and ends as failed.
 * The thaw and the re-freeze are ordinary protection commands (set_mode), the restart is the protection `power` command: nothing here
 * duplicates the protection command service or the maintenance scheduler.
 */
class PatchRunEngine
{
    public const TERMINAL = ['done', 'failed', 'attention', 'skipped', 'deferred'];
    private const VERIFY_FAILURES = ['updates_still_missing', 'install_failed', 'reboot_pending', 'reboot_not_allowed'];

    public function __construct(
        private readonly PatchJobs $jobs,
        private readonly PatchApprovalService $approvals,
        private readonly PatchRingService $rings,
        private readonly ProtectionCommandService $protection,
        private readonly NotificationRouter $router,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return array{started:int,advanced:int,finished:int} */
    public function tick(): array
    {
        $stats = ['started' => 0, 'advanced' => 0, 'finished' => 0];

        PatchRun::query()->where('status', 'scheduled')->where('window_start', '<=', now())->get()->each(function (PatchRun $run) use (&$stats): void {
            $run->forceFill(['status' => 'running', 'started_at' => now()])->save();
            $stats['started']++;
        });

        foreach (PatchRun::query()->where('status', 'running')->get() as $run) {
            foreach (PatchRunDevice::query()->where('run_id', $run->id)->whereNotIn('state', self::TERMINAL)->orderBy('created_at')->get() as $rd) {
                try {
                    $this->advance($run, $rd);
                    $stats['advanced']++;
                } catch (\Throwable $e) {
                    report($e);
                    Log::warning('patch run step failed', ['run' => $run->id, 'device' => $rd->device_id, 'error' => $e->getMessage()]);
                    $this->fail($run, $rd->refresh(), 'engine_error', 'Unexpected error while patching: '.mb_substr($e->getMessage(), 0, 200));
                }
            }
            if ($this->finishIfDone($run)) {
                $stats['finished']++;
            }
        }

        return $stats;
    }

    // ------------------------------------------------------------------------------------------------
    // Operator actions on a device that needs attention
    // ------------------------------------------------------------------------------------------------

    /** Looks again (a new scan) after someone fixed the device. The device stays in maintenance meanwhile. */
    public function recheck(PatchRunDevice $rd, int $userId): void
    {
        $this->assertAttention($rd);
        $run = PatchRun::query()->findOrFail($rd->run_id);
        $rd->forceFill(['error' => null, 'result' => null, 'alerted' => false])->save();
        $this->note($rd, 'attention', 'A person asked to check this device again.');
        $this->audit->log('patch.device.recheck', 'patch_run_device', $rd->id, null, ['device_id' => $rd->device_id], $userId);
        if ($run->status !== 'running') {
            $run->forceFill(['status' => 'running', 'finished_at' => null])->save();
        }
        $this->startVerify($run, $rd);
    }

    /** A person decided to freeze the device in its current state. It is recorded and the run ends as failed for this device. */
    public function refreezeAnyway(PatchRunDevice $rd, int $userId): void
    {
        $this->assertAttention($rd);
        if (! $rd->thawed) {
            throw new PatchException('not_thawed', 'This device was not thawed by the run.');
        }
        $run = PatchRun::query()->findOrFail($rd->run_id);
        $this->note($rd, 'attention', 'A person chose to freeze this device in its current state.');
        $this->audit->log('patch.device.refreeze_anyway', 'patch_run_device', $rd->id, null, ['device_id' => $rd->device_id, 'error' => $rd->error], $userId);
        if ($run->status !== 'running') {
            $run->forceFill(['status' => 'running', 'finished_at' => null])->save();
        }
        $this->startRefreeze($run, $rd);
    }

    private function assertAttention(PatchRunDevice $rd): void
    {
        if ($rd->state !== 'attention') {
            throw new PatchException('not_in_attention', 'This device does not need attention.');
        }
    }

    // ------------------------------------------------------------------------------------------------
    // State machine
    // ------------------------------------------------------------------------------------------------

    private function advance(PatchRun $run, PatchRunDevice $rd): void
    {
        $device = Device::query()->find($rd->device_id);
        if (! $device) {
            $this->finish($run, $rd, 'skipped', 'skipped', 'The device no longer exists.');

            return;
        }

        match ($rd->state) {
            'queued' => $this->stepQueued($run, $rd, $device),
            'prescan' => $this->stepPrescan($run, $rd, $device),
            'thawing' => $this->stepThawing($run, $rd, $device),
            'applying_policy' => $this->stepPolicy($run, $rd, $device),
            'installing' => $this->stepInstalling($run, $rd, $device),
            'rebooting' => $this->stepRebooting($run, $rd, $device),
            'verifying' => $this->stepVerifying($run, $rd, $device),
            'refreezing' => $this->stepRefreezing($run, $rd, $device),
            default => null,
        };
    }

    private function stepQueued(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        if ($run->window_end !== null && now()->gt($run->window_end)) {
            $this->finish($run, $rd, 'skipped', 'skipped', 'The window closed before this device could start.');

            return;
        }
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        $class = PatchEligibility::classify($state);
        if ($class === PatchEligibility::UNKNOWN) {
            $this->finish($run, $rd, 'skipped', 'skipped', 'The protection state of this device is unknown, so it was not touched. Check its protection status first.');

            return;
        }
        $offlineAfter = (int) config('patch.offline_after_minutes', 20);
        if ($device->last_seen_at === null || $device->last_seen_at->lt(now()->subMinutes($offlineAfter))) {
            return; // waits (bounded by the window)
        }
        $inFlight = PatchRunDevice::query()->where('run_id', $run->id)->whereNotIn('state', array_merge(self::TERMINAL, ['queued']))->count();
        if ($inFlight >= (int) $run->max_concurrency) {
            return;
        }

        $rd->forceFill(['protected' => $class === PatchEligibility::PROTECTED])->save();
        $job = $this->jobs->queue($device, PatchRules::JOB_SCAN, ['history' => 5, 'run_id' => $run->id], $run->requested_by, (int) config('patch.scan_timeout_minutes', 20), 70);
        $this->enter($rd, 'prescan', 'Checking which updates this device is missing.', $job->id);
    }

    private function stepPrescan(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $out = $this->jobs->outcome($rd->current_job_id);
        if ($out['state'] === 'waiting') {
            $this->timeoutCheck($run, $rd, (int) config('patch.scan_timeout_minutes', 20), 'scan_timeout', 'The device did not answer the scan in time.');

            return;
        }
        if ($out['state'] !== 'success') {
            $this->fail($run, $rd, 'scan_failed', 'The update scan failed: '.$this->reason($out['result']));

            return;
        }

        $ring = $run->ring_id ? PatchRing::query()->find($run->ring_id) : $this->rings->ringForDevice($device);
        $approved = $this->approvals->approvedForDevice($device, $ring);
        if ($approved === []) {
            $this->finish($run, $rd, 'done', 'success', 'Nothing approved is missing: nothing to install.');

            return;
        }
        $rd->forceFill(['approved_updates' => array_map(fn ($u) => ['update_id' => $u->update_id, 'kb' => $u->kb, 'title' => $u->title, 'severity' => $u->severity], $approved)])->save();
        $this->note($rd, 'prescan', count($approved).' approved update(s) to install.');

        if ($rd->protected) {
            $this->startThaw($run, $rd, $device);
        } else {
            $this->startPolicy($run, $rd, $device);
        }
    }

    private function startThaw(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $result = $this->protection->submit(new CommandSubmission(
            action: 'set_mode',
            params: ['mode' => 'thawed', 'restart' => ['when' => 'now', 'delay_seconds' => 30, 'message' => 'Restarting for scheduled Windows updates.']],
            deviceIds: [$device->id],
            reason: 'Patch run: '.$run->name,
            origin: 'system',
            requestedBy: $run->approved_by ?? $run->requested_by,
            expiresInMinutes: (int) config('patch.thaw_timeout_minutes', 30),
        ));
        if ($result->skipped !== [] || $result->commands === []) {
            $reason = $result->skipped[0]['reason'] ?? 'The thaw command could not be created.';
            $this->fail($run, $rd, 'thaw_refused', 'Protection refused to thaw this device: '.$reason);

            return;
        }
        $this->enter($rd, 'thawing', 'Thawing the device (restart) so updates are kept.', null, $result->commands[0]->id);
    }

    private function stepThawing(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $cmd = $rd->current_command_id ? ProtectionCommand::query()->find($rd->current_command_id) : null;
        if ($cmd && in_array($cmd->status, [ProtectionCommand::STATUS_FAILED, ProtectionCommand::STATUS_EXPIRED, ProtectionCommand::STATUS_CANCELLED, ProtectionCommand::STATUS_REJECTED], true)) {
            $this->fail($run, $rd, 'thaw_failed', 'The thaw command ended as '.$cmd->status.'. The device is still protected.');

            return;
        }
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        if (PatchEligibility::classify($state) === PatchEligibility::THAWED && $state->reported_at !== null && $state->reported_at->gte($rd->state_since)) {
            $rd->forceFill(['thawed' => true])->save();
            $this->note($rd, 'thawing', 'The device is thawed (maintenance session).');
            $this->startPolicy($run, $rd, $device);

            return;
        }
        $this->timeoutCheck($run, $rd, (int) config('patch.thaw_timeout_minutes', 30), 'thaw_timeout', 'The device did not come back thawed in time. It is still protected.');
    }

    private function startPolicy(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $ring = $run->ring_id ? PatchRing::query()->find($run->ring_id) : $this->rings->ringForDevice($device);
        if (! $ring) {
            $this->startInstall($run, $rd, $device);

            return;
        }
        $job = $this->jobs->queue($device, PatchRules::JOB_POLICY, $this->rings->policyPayload($ring), $run->requested_by, (int) config('patch.policy_timeout_minutes', 20), 70);
        $this->enter($rd, 'applying_policy', "Applying the Windows Update policy of ring {$ring->name}.", $job->id);
    }

    private function stepPolicy(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $out = $this->jobs->outcome($rd->current_job_id);
        if ($out['state'] === 'waiting') {
            if ($this->elapsedMinutes($rd) > (int) config('patch.policy_timeout_minutes', 20)) {
                $this->note($rd, 'applying_policy', 'The policy step timed out; continuing with the installation.');
                $this->startInstall($run, $rd, $device);
            }

            return;
        }
        if ($out['state'] !== 'success') {
            $this->note($rd, 'applying_policy', 'The Windows Update policy could not be applied ('.$this->reason($out['result']).'); continuing with the installation.');
        }
        $this->startInstall($run, $rd, $device);
    }

    private function startInstall(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $failedIds = collect($rd->failed ?? [])->pluck('update_id')->all();
        $approved = collect($rd->approved_updates ?? [])->reject(fn ($u) => in_array($u['update_id'], $failedIds, true))->values()->all();
        $job = $this->jobs->queue($device, PatchRules::JOB_INSTALL, [
            'approved' => array_map(fn ($u) => ['update_id' => $u['update_id'], 'kb' => $u['kb']], $approved),
            'run_id' => $run->id,
        ], $run->requested_by, (int) config('patch.install_timeout_minutes', 120) + 30, 70);
        $this->enter($rd, 'installing', 'Installing '.count($approved).' approved update(s).', $job->id);
    }

    private function stepInstalling(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $out = $this->jobs->outcome($rd->current_job_id);
        if ($out['state'] === 'waiting') {
            $this->timeoutCheck($run, $rd, (int) config('patch.install_timeout_minutes', 120), 'install_timeout', 'The installation did not finish in time.');

            return;
        }
        $result = $out['result'];
        if (($result['state'] ?? null) === 'deferred' || isset($result['deferred'])) {
            $code = (string) ($result['deferred'] ?? 'deferred');
            if ($rd->thawed) {
                $this->fail($run, $rd, 'install_deferred', "The agent deferred the installation ({$code}) although the device was thawed: ".$this->reason($result));
            } else {
                $this->finish($run, $rd, 'deferred', 'deferred', "Deferred: {$code}. ".$this->reason($result));
                $this->alert($run, $rd->refresh(), 'install_deferred', "Installation deferred ({$code}).");
            }

            return;
        }
        if ($out['state'] === 'gone') {
            $this->fail($run, $rd, 'install_failed', 'The installation job is gone.');

            return;
        }

        $installed = is_array($result['installed'] ?? null) ? $result['installed'] : [];
        $failed = is_array($result['failed'] ?? null) ? $result['failed'] : [];
        $rd->forceFill([
            'installed' => array_values(array_merge($rd->installed ?? [], $installed)),
            'failed' => array_values(array_merge($rd->failed ?? [], $failed)),
        ])->save();
        $this->note($rd, 'installing', count($installed).' installed, '.count($failed).' failed.');

        if ((bool) ($result['reboot_required'] ?? false)) {
            $this->rebootOrFail($run, $rd, $device);

            return;
        }
        $this->startVerify($run, $rd, $device);
    }

    private function rebootOrFail(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        if (! $run->allow_reboot || $rd->reboot_cycles >= $run->max_reboot_cycles) {
            $this->fail($run, $rd, 'reboot_not_allowed', 'Windows needs a restart to finish the updates, but restarts are not allowed (or the limit of '.$run->max_reboot_cycles.' was reached).');

            return;
        }
        $result = $this->protection->submit(new CommandSubmission(
            action: 'power',
            params: ['action' => 'restart', 'delay_seconds' => 15, 'message' => 'Restarting to finish Windows updates.'],
            deviceIds: [$device->id],
            reason: 'Patch run: '.$run->name,
            origin: 'system',
            requestedBy: $run->approved_by ?? $run->requested_by,
        ));
        if ($result->commands === []) {
            $this->fail($run, $rd, 'reboot_refused', 'The restart command could not be created: '.($result->skipped[0]['reason'] ?? 'unknown reason'));

            return;
        }
        $rd->forceFill(['reboot_cycles' => $rd->reboot_cycles + 1])->save();
        $this->enter($rd, 'rebooting', 'Restarting to finish the updates (restart '.($rd->reboot_cycles).' of at most '.$run->max_reboot_cycles.').', null, $result->commands[0]->id);
    }

    private function stepRebooting(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $cmd = $rd->current_command_id ? ProtectionCommand::query()->find($rd->current_command_id) : null;
        if ($cmd && in_array($cmd->status, [ProtectionCommand::STATUS_FAILED, ProtectionCommand::STATUS_EXPIRED, ProtectionCommand::STATUS_CANCELLED, ProtectionCommand::STATUS_REJECTED], true)) {
            $this->fail($run, $rd, 'reboot_failed', 'The restart command ended as '.$cmd->status.'.');

            return;
        }
        $minWait = (int) config('patch.reboot_min_wait_seconds', 90);
        if ($rd->state_since->copy()->addSeconds($minWait)->lte(now()) && $device->last_seen_at !== null && $device->last_seen_at->gte($rd->state_since->copy()->addSeconds($minWait))) {
            $this->note($rd, 'rebooting', 'The device is back.');
            $this->startVerify($run, $rd, $device);

            return;
        }
        $this->timeoutCheck($run, $rd, (int) config('patch.reboot_timeout_minutes', 30), 'reboot_timeout', 'The device did not come back after the restart in time.');
    }

    private function startVerify(PatchRun $run, PatchRunDevice $rd, ?Device $device = null): void
    {
        $device ??= Device::query()->findOrFail($rd->device_id);
        $job = $this->jobs->queue($device, PatchRules::JOB_SCAN, ['history' => 5, 'run_id' => $run->id, 'verify' => true], $run->requested_by, (int) config('patch.scan_timeout_minutes', 20) + 10, 70);
        $this->enter($rd, 'verifying', 'Verifying: scanning again for missing approved updates.', $job->id);
    }

    private function stepVerifying(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $out = $this->jobs->outcome($rd->current_job_id);
        if ($out['state'] === 'waiting' || $out['state'] !== 'success') {
            // A failed scan right after a restart usually means the agent is not back yet: keep waiting inside the bound.
            if ($out['state'] === 'failed' && $this->elapsedMinutes($rd) < (int) config('patch.scan_timeout_minutes', 20)) {
                $job = $this->jobs->queue($device, PatchRules::JOB_SCAN, ['history' => 5, 'run_id' => $run->id, 'verify' => true], $run->requested_by, 30, 70);
                $rd->forceFill(['current_job_id' => $job->id])->save();

                return;
            }
            $this->timeoutCheck($run, $rd, (int) config('patch.scan_timeout_minutes', 20) + 10, 'verify_timeout', 'The device did not answer the verification scan in time.');

            return;
        }
        $result = $out['result'];

        if ((bool) ($result['reboot_required'] ?? false)) {
            $this->rebootOrFail($run, $rd, $device);

            return;
        }

        $failedIds = collect($rd->failed ?? [])->pluck('update_id')->all();
        $ring = $run->ring_id ? PatchRing::query()->find($run->ring_id) : $this->rings->ringForDevice($device);
        $remaining = $this->approvals->approvedForDevice($device, $ring, $failedIds);
        if ($remaining !== []) {
            $passes = collect($rd->timeline ?? [])->filter(fn ($t) => ($t['state'] ?? '') === 'installing' && str_starts_with((string) ($t['text'] ?? ''), 'Installing'))->count();
            if ($passes >= (int) config('patch.max_install_passes', 3)) {
                $this->fail($run, $rd, 'updates_still_missing', count($remaining).' approved update(s) are still missing after '.$passes.' attempts.');

                return;
            }
            $rd->forceFill(['approved_updates' => array_map(fn ($u) => ['update_id' => $u->update_id, 'kb' => $u->kb, 'title' => $u->title, 'severity' => $u->severity], $remaining)])->save();
            $this->note($rd, 'verifying', count($remaining).' approved update(s) are still offered; installing them.');
            $this->startInstall($run, $rd, $device);

            return;
        }
        if ($failedIds !== []) {
            $this->fail($run, $rd, 'install_failed', count($failedIds).' update(s) failed to install.');

            return;
        }

        $this->note($rd, 'verifying', 'Verified: no approved update is missing, no restart is pending, and the device answered.');
        if ($rd->protected && $rd->thawed) {
            $this->startRefreeze($run, $rd);
        } else {
            $this->finish($run, $rd, 'done', 'success', 'Patched and verified.');
        }
    }

    private function startRefreeze(PatchRun $run, PatchRunDevice $rd): void
    {
        $result = $this->protection->submit(new CommandSubmission(
            action: 'set_mode',
            params: ['mode' => 'frozen', 'restart' => ['when' => 'now', 'delay_seconds' => 30, 'message' => 'Restarting to protect this computer again.']],
            deviceIds: [$rd->device_id],
            reason: 'Patch run: '.$run->name.' (verified)',
            origin: 'system',
            requestedBy: $run->approved_by ?? $run->requested_by,
            expiresInMinutes: (int) config('patch.refreeze_timeout_minutes', 45),
        ));
        if ($result->commands === []) {
            $this->fail($run, $rd, 'refreeze_refused', 'Protection refused to re-freeze: '.($result->skipped[0]['reason'] ?? 'unknown reason').' The device stays in maintenance.', false);

            return;
        }
        $this->enter($rd, 'refreezing', 'Re-freezing the device (restart) so the new baseline is protected.', null, $result->commands[0]->id);
    }

    private function stepRefreezing(PatchRun $run, PatchRunDevice $rd, Device $device): void
    {
        $cmd = $rd->current_command_id ? ProtectionCommand::query()->find($rd->current_command_id) : null;
        if ($cmd && in_array($cmd->status, [ProtectionCommand::STATUS_FAILED, ProtectionCommand::STATUS_EXPIRED, ProtectionCommand::STATUS_CANCELLED, ProtectionCommand::STATUS_REJECTED], true)) {
            $this->fail($run, $rd, 'refreeze_failed', 'The re-freeze command ended as '.$cmd->status.'. The device stays in maintenance.', false);

            return;
        }
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        if (PatchEligibility::classify($state) === PatchEligibility::PROTECTED && $state->reported_at !== null && $state->reported_at->gte($rd->state_since)) {
            if ($rd->error) {
                $this->finish($run, $rd, 'failed', 'failed', 'Frozen again with the problems recorded: '.$rd->error);
            } else {
                $this->finish($run, $rd, 'done', 'success', 'Patched, verified and protected again.');
            }

            return;
        }
        $this->timeoutCheck($run, $rd, (int) config('patch.refreeze_timeout_minutes', 45), 'refreeze_timeout', 'The device did not report protected again in time. It stays in maintenance.', false);
    }

    // ------------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------------

    /**
     * A failure. A thawed protected device goes to "attention" (stays in maintenance) and is alerted, or, when the run says so and the
     * problem is a verification failure, is frozen on purpose with the error recorded and the alert still raised.
     */
    private function fail(PatchRun $run, PatchRunDevice $rd, string $code, string $message, bool $allowRefreezeAnyway = true): void
    {
        $rd->forceFill(['error' => mb_substr($message, 0, 500)])->save();
        if ($rd->protected && $rd->thawed) {
            if ($allowRefreezeAnyway && $run->on_failure === 'refreeze_anyway' && in_array($code, self::VERIFY_FAILURES, true)) {
                $this->note($rd, 'attention', 'Run setting "re-freeze anyway": '.$message);
                $this->alert($run, $rd->refresh(), $code, $message.' The run was set to re-freeze anyway.');
                $this->startRefreeze($run, $rd->refresh());

                return;
            }
            $rd->forceFill(['state' => 'attention', 'result' => 'failed', 'state_since' => now()])->save();
            $this->note($rd, 'attention', $message.' The device stays in maintenance until a person decides.');
            $this->alert($run, $rd->refresh(), $code, $message.' The device stays in maintenance (not frozen).');

            return;
        }
        $this->finish($run, $rd, 'failed', 'failed', $message);
        $this->alert($run, $rd->refresh(), $code, $message);
    }

    private function timeoutCheck(PatchRun $run, PatchRunDevice $rd, int $minutes, string $code, string $message, bool $allowRefreezeAnyway = true): void
    {
        if ($this->elapsedMinutes($rd) > $minutes) {
            $this->fail($run, $rd, $code, $message, $allowRefreezeAnyway);
        }
    }

    private function elapsedMinutes(PatchRunDevice $rd): float
    {
        return $rd->state_since ? abs(now()->getTimestamp() - $rd->state_since->getTimestamp()) / 60 : 0.0;
    }

    private function enter(PatchRunDevice $rd, string $state, string $text, ?string $jobId = null, ?string $commandId = null): void
    {
        $timeline = is_array($rd->timeline) ? $rd->timeline : [];
        $timeline[] = ['at' => now()->toIso8601String(), 'state' => $state, 'text' => $text];
        $rd->forceFill(['state' => $state, 'state_since' => now(), 'current_job_id' => $jobId, 'current_command_id' => $commandId, 'timeline' => $timeline])->save();
    }

    private function note(PatchRunDevice $rd, string $state, string $text): void
    {
        $rd->refresh();
        $timeline = is_array($rd->timeline) ? $rd->timeline : [];
        $timeline[] = ['at' => now()->toIso8601String(), 'state' => $state, 'text' => $text];
        $rd->forceFill(['timeline' => $timeline])->save();
    }

    private function finish(PatchRun $run, PatchRunDevice $rd, string $state, string $result, string $text): void
    {
        $this->note($rd, $state, $text);
        $rd->refresh()->forceFill(['state' => $state, 'result' => $result, 'state_since' => now(), 'current_job_id' => null, 'current_command_id' => null])->save();
    }

    /** @param array<string,mixed> $result */
    private function reason(array $result): string
    {
        return (string) ($result['message'] ?? $result['error'] ?? 'no details');
    }

    private function alert(PatchRun $run, PatchRunDevice $rd, string $code, string $message): void
    {
        if ($rd->alerted) {
            return;
        }
        $device = Device::query()->find($rd->device_id);
        $host = $device?->hostname ?? $rd->device_id;
        $this->router->publish(
            EventCatalog::PATCH_FAILED,
            'critical',
            "Patch failed on {$host}",
            $message,
            ['run_id' => $run->id, 'run' => $run->name, 'device_id' => $rd->device_id, 'hostname' => $host, 'code' => $code, 'protected' => (bool) $rd->protected, 'left_thawed' => $rd->state === 'attention'],
            'patch:'.$rd->id.':'.$code,
            $run->tenant_id,
        );
        $rd->forceFill(['alerted' => true])->save();
    }

    private function finishIfDone(PatchRun $run): bool
    {
        $devices = PatchRunDevice::query()->where('run_id', $run->id)->get();
        if ($devices->contains(fn ($d) => ! in_array($d->state, self::TERMINAL, true))) {
            return false;
        }
        $counts = $devices->countBy('state')->all();
        $problems = $devices->whereIn('state', ['failed', 'attention', 'deferred'])->count();
        $summary = (is_array($run->summary) ? $run->summary : []) + ['counts' => $counts];
        $cancelled = (bool) ($summary['cancel_requested'] ?? false);
        $run->forceFill([
            'status' => $problems > 0 ? 'needs_attention' : ($cancelled ? 'cancelled' : 'completed'),
            'finished_at' => now(), 'summary' => $summary,
        ])->save();

        return true;
    }
}

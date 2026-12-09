<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\DeviceDecommission;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Models\Identity\LapsAccount;
use App\Models\Identity\TempAdminGrant;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GroupPolicy\GpoService;
use App\Services\Printing\PrintingRules;
use App\Services\Printing\PrintSyncService;
use App\Services\Identity\IdentityJobs;
use App\Services\Identity\LapsService;
use App\Services\Identity\Logon\LogonJobService;
use App\Services\Identity\TempAdminService;
use App\Services\Lockdown\LockdownPolicyService;
use App\Services\Packages\PackageUninstallService;
use App\Services\Patch\PatchJobs;
use App\Services\Patch\PatchRules;
use App\Services\Pki\PkiService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\NativeInstallFacts;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * "Remove from DMS and the domain": takes one PC out of management step by step, and only goes on when the PC confirmed the step.
 *
 *  1. remove_protection     DMS Native Protection, then the protection engine (first: a frozen PC would undo every later change)
 *  2. revoke_admin_rights   temporary administrator rights that are still active
 *  3. remove_software       the PC leaves its groups and loses its own policy assignments (so nothing is re-applied), then the apps
 *                           DMS installed are uninstalled
 *  4. remove_settings       DMS policy settings (removal rules), application control, the Windows Update policy, the Windows sign-in package
 *  5. final_password        a fresh local administrator password (LAPS), kept on the server so somebody can sign in after the domain is gone
 *  6. leave_domain          the PC leaves the domain for a workgroup (the agent unjoins without domain credentials)
 *  7. remove_agent          the agent removes itself, its watchdog task and its device certificate, and restarts the PC
 *  8. server_cleanup        the AD computer account is deleted, the device certificate revoked, the device marked decommissioned
 *
 * A step that fails stops the run: an admin retries it, skips it or cancels the run. User files, profiles and apps DMS did not install are
 * never touched, and the device record (history, the escrowed local admin password) is kept.
 */
class DeviceDecommissionService
{
    public const JOB_DOMAIN_LEAVE = 'domain_leave';

    public const STEPS = ['remove_protection', 'revoke_admin_rights', 'remove_software', 'remove_settings', 'final_password', 'leave_domain', 'remove_agent', 'server_cleanup'];

    /** The job types each step waits for (other jobs of the PC never decide a step). */
    private const STEP_JOB_TYPES = [
        'remove_protection' => ['protection_native_uninstall', 'protection_engine_uninstall'],
        'revoke_admin_rights' => [IdentityJobs::REVOKE],
        'remove_software' => ['uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'],
        'remove_settings' => ['apply_policy', 'app_control_remove', PatchRules::JOB_POLICY, IdentityJobs::LOGON_UNINSTALL, PrintingRules::JOB_SYNC],
        'final_password' => [IdentityJobs::ROTATE],
        'leave_domain' => [self::JOB_DOMAIN_LEAVE],
        'remove_agent' => ['uninstall_agent', 'uninstall_exe'],
    ];

    /** How long a step may wait for the PC (it may be offline or restarting) before it fails with "timed out". */
    private const STEP_TIMEOUT_HOURS = ['remove_protection' => 24, 'remove_software' => 24, 'remove_settings' => 24];

    private const DEFAULT_TIMEOUT_HOURS = 4;

    public const ONLINE_MINUTES = 15;

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public static function isDecommissionJobType(?string $type): bool
    {
        return strtolower(trim((string) $type)) === self::JOB_DOMAIN_LEAVE;
    }

    public function activeFor(string $deviceId): ?DeviceDecommission
    {
        return DeviceDecommission::query()->where('device_id', $deviceId)->whereIn('status', ['running', 'failed'])->latest('created_at')->first();
    }

    /**
     * What a run would do on this PC, and what stops it from starting.
     *
     * @return array{blockers:list<string>,laps:?LapsAccount,protection:array{native:bool,engine:bool},grants:int,packages:list<string>,
     *     policies:int,app_control:bool,windows_update:bool,sign_in:bool,domain_joined:?bool,ad:array{connected:bool,message:?string},online:bool}
     */
    public function plan(Device $device, ?User $actor = null): array
    {
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        $laps = LapsAccount::query()->where('device_id', $device->id)->whereNotNull('sealed')->latest('rotated_at')->first();
        $online = $device->last_seen_at !== null && $device->last_seen_at->gt(now()->subMinutes(self::ONLINE_MINUTES));
        $domainJoined = LogonJobService::domainJoinedOf($device);

        $blockers = [];
        if ($device->status === 'decommissioned') {
            $blockers[] = 'This PC was already removed from DMS.';
        }
        if ($this->activeFor($device->id) !== null) {
            $blockers[] = 'A removal of this PC is already in progress.';
        }
        if (! $online) {
            $blockers[] = 'The PC has not checked in during the last '.self::ONLINE_MINUTES.' minutes. Switch it on and wait until it shows as online.';
        }
        if ($laps === null) {
            $blockers[] = 'No local administrator password is stored for this PC. Set up a managed local administrator for it (Directory, Local admin passwords) first: after leaving the domain only a local account can sign in.';
        }
        $native = NativeInstallFacts::layoutRequiredBlock($state) === null;
        $engine = $state?->engine_installed === true;
        foreach ([[$native, ProtectionActionCatalog::NATIVE_UNINSTALL, 'DMS Native Protection'], [$engine, ProtectionActionCatalog::ENGINE_UNINSTALL, 'the protection engine']] as [$installed, $action, $what]) {
            $permission = ProtectionActionCatalog::definition($action)['permission'];
            if ($installed && $actor !== null && ! $actor->hasPermission($permission)) {
                $blockers[] = 'This PC has '.$what.'. Removing it needs the '.$permission.' permission, which you do not have.';
            }
        }
        if (self::looksLikeDomainController($device)) {
            $blockers[] = 'This PC looks like a domain controller. DMS never removes a domain controller from the domain.';
        }

        $ad = ['connected' => false, 'message' => null];
        try {
            app(GpoService::class)->requireManagement();
            $ad['connected'] = true;
        } catch (Throwable $e) {
            $ad['message'] = 'Samba AD is not connected to DMS, so the computer account is not deleted: delete it by hand after the run.';
        }

        return [
            'blockers' => $blockers,
            'laps' => $laps,
            'protection' => ['native' => $native, 'engine' => $engine],
            'grants' => $this->activeGrants($device->id)->count(),
            'packages' => $this->installedPackages($device->id)->map(fn (array $p) => $p['package']->name.' '.$p['version']->version)->values()->all(),
            'policies' => count($this->policyVersionIds($device->id)),
            'app_control' => $this->hasAppControl($device->id),
            'windows_update' => $this->hadJob($device->id, [PatchRules::JOB_POLICY]),
            'sign_in' => $this->hasSignIn($device),
            'domain_joined' => $domainJoined,
            'ad' => $ad,
            'online' => $online,
        ];
    }

    public function start(Device $device, User $actor, string $reason): DeviceDecommission
    {
        $plan = $this->plan($device, $actor);
        if ($plan['blockers'] !== []) {
            throw new RuntimeException($plan['blockers'][0]);
        }

        $run = DeviceDecommission::query()->create([
            'tenant_id' => $device->tenant_id,
            'device_id' => $device->id,
            'hostname' => (string) $device->hostname,
            'status' => 'running',
            'current_step' => self::STEPS[0],
            'steps' => array_map(fn (string $key) => ['key' => $key, 'status' => 'pending', 'run_ids' => [], 'message' => null], self::STEPS),
            'reason' => mb_substr($reason, 0, 500),
            'requested_by' => $actor->id,
            'laps_account_id' => $plan['laps']?->id,
        ]);
        $tags = is_array($device->tags) ? $device->tags : [];
        $tags['decommission_id'] = $run->id;
        $device->forceFill(['tags' => $tags])->save();
        $this->audit->log('device.decommission.started', 'device', $device->id, null, [
            'decommission_id' => $run->id, 'hostname' => $device->hostname, 'reason' => $run->reason,
            'packages' => count($plan['packages']), 'policies' => $plan['policies'], 'protection' => $plan['protection'],
        ], $actor->id);

        $this->advance($run);

        return $run->fresh();
    }

    /** Moves the run on as far as the PC's confirmed results allow. Safe to call any time (job results, the schedule, the page). */
    public function advance(DeviceDecommission $run): void
    {
        for ($guard = 0; $guard < count(self::STEPS) + 2 && $run->status === 'running'; $guard++) {
            $index = $this->stepIndex($run, (string) $run->current_step);
            if ($index === null) {
                $this->finish($run);

                return;
            }
            $step = $run->steps[$index];
            if ($step['status'] === 'pending') {
                $this->begin($run, $index);

                continue; // a step with nothing to do is skipped at once; otherwise the check below decides
            }
            if ($step['status'] !== 'running') {
                $this->moveOn($run, $index);

                continue;
            }
            $outcome = $this->check($run, $index);
            if ($outcome === 'wait') {
                return;
            }
            if ($outcome !== 'done') {
                $this->failStep($run, $index, $outcome);

                return;
            }
            $this->setStep($run, $index, ['status' => 'done', 'finished_at' => now()->toIso8601String()]);
            $this->moveOn($run, $index);
        }
    }

    public function retryStep(DeviceDecommission $run, User $actor): void
    {
        $index = $this->stepIndex($run, (string) $run->current_step);
        if ($run->status !== 'failed' || $index === null) {
            throw new RuntimeException('Only a stopped run can be retried.');
        }
        $this->setStep($run, $index, ['status' => 'pending', 'run_ids' => [], 'message' => null, 'phase' => null]);
        $run->forceFill(['status' => 'running', 'last_error' => null])->save();
        $this->audit->log('device.decommission.step_retried', 'device', $run->device_id, null, ['decommission_id' => $run->id, 'step' => $run->current_step], $actor->id);
        $this->advance($run);
    }

    public function skipStep(DeviceDecommission $run, User $actor): void
    {
        $index = $this->stepIndex($run, (string) $run->current_step);
        if ($run->status !== 'failed' || $index === null) {
            throw new RuntimeException('Only the step that stopped the run can be skipped.');
        }
        $this->setStep($run, $index, ['status' => 'skipped', 'finished_at' => now()->toIso8601String(), 'message' => trim("Skipped by an administrator.\n".($run->steps[$index]['message'] ?? ''))]);
        $run->forceFill(['status' => 'running', 'last_error' => null])->save();
        $this->audit->log('device.decommission.step_skipped', 'device', $run->device_id, null, ['decommission_id' => $run->id, 'step' => $run->current_step], $actor->id);
        $this->moveOn($run, $index);
        $this->advance($run);
    }

    /** Stops the run. What the PC already removed stays removed; jobs of the current step that did not start are cancelled. */
    public function cancel(DeviceDecommission $run, User $actor): void
    {
        if (! $run->isActive()) {
            throw new RuntimeException('This run has already ended.');
        }
        $index = $this->stepIndex($run, (string) $run->current_step);
        if ($index !== null) {
            $this->cancelPendingRuns($run->steps[$index]['run_ids'] ?? []);
        }
        $run->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();
        $this->clearDeviceTag($run);
        $this->audit->log('device.decommission.cancelled', 'device', $run->device_id, null, ['decommission_id' => $run->id, 'step' => $run->current_step], $actor->id);
    }

    /** JobRun hook: a run of a PC that is being removed finished. */
    public function onJobRunFinished(JobRun $jobRun): void
    {
        $run = DeviceDecommission::query()->withoutGlobalScopes()->where('device_id', $jobRun->device_id)->where('status', 'running')->first();
        if ($run !== null) {
            $this->advance($run);
        }
    }

    /** The schedule: moves every running run on (time-outs, a PC that came back after a restart). */
    public function advanceAll(): int
    {
        $n = 0;
        foreach (DeviceDecommission::query()->withoutGlobalScopes()->where('status', 'running')->limit(200)->get() as $run) {
            $this->advance($run);
            $n++;
        }

        return $n;
    }

    // ------------------------------------------------------------------------------------------------
    // Steps
    // ------------------------------------------------------------------------------------------------

    private function begin(DeviceDecommission $run, int $index): void
    {
        $key = $run->steps[$index]['key'];
        $device = Device::query()->withoutGlobalScopes()->find($run->device_id);
        $actor = User::query()->find($run->requested_by);
        if ($device === null || $actor === null) {
            $this->failStep($run, $index, 'The device or the administrator who started the run no longer exists.');

            return;
        }
        $this->setStep($run, $index, ['status' => 'running', 'started_at' => now()->toIso8601String(), 'run_ids' => []]);

        try {
            $message = match ($key) {
                'remove_protection' => $this->beginProtection($run, $index, $device, $actor),
                'revoke_admin_rights' => $this->beginRevoke($run, $index, $device, $actor),
                'remove_software' => $this->beginSoftware($run, $index, $device, $actor),
                'remove_settings' => $this->beginSettings($run, $index, $device, $actor),
                'final_password' => $this->beginFinalPassword($run, $index, $actor),
                'leave_domain' => $this->beginLeaveDomain($run, $index, $device, $actor),
                'remove_agent' => $this->beginRemoveAgent($run, $index, $device, $actor),
                'server_cleanup' => $this->serverCleanup($run, $index, $device, $actor),
                default => null,
            };
        } catch (Throwable $e) {
            $this->failStep($run, $index, $e->getMessage());

            return;
        }

        $step = $run->steps[$index];
        if ($step['status'] === 'running' && ($step['run_ids'] ?? []) === [] && ($step['phase'] ?? null) === null) {
            // Nothing had to be sent for this step on this PC.
            $this->setStep($run, $index, ['status' => $key === 'server_cleanup' ? 'done' : 'skipped', 'finished_at' => now()->toIso8601String(), 'message' => $message ?? 'Nothing to do on this PC.']);
        } elseif ($message !== null) {
            $this->setStep($run, $index, ['message' => $message]);
        }
    }

    /** Native Protection first (it restarts the PC into its original Windows), then the engine; each waits for the PC to report it gone. */
    private function beginProtection(DeviceDecommission $run, int $index, Device $device, User $actor): ?string
    {
        return $this->nextProtectionPhase($run, $index, $device, $actor);
    }

    private function nextProtectionPhase(DeviceDecommission $run, int $index, Device $device, User $actor): ?string
    {
        $state = DeviceProtectionState::query()->where('device_id', $device->id)->first();
        $done = $run->steps[$index]['done_phases'] ?? [];
        $action = null;
        if (! in_array('native', $done, true) && NativeInstallFacts::layoutRequiredBlock($state) === null) {
            [$action, $phase] = [ProtectionActionCatalog::NATIVE_UNINSTALL, 'native'];
        } elseif (! in_array('engine', $done, true) && $state?->engine_installed === true) {
            [$action, $phase] = [ProtectionActionCatalog::ENGINE_UNINSTALL, 'engine'];
        }
        if ($action === null) {
            $this->setStep($run, $index, ['phase' => null]);

            return 'No DMS protection is installed on this PC.';
        }

        $before = $this->stepRunIds($run, $index);
        app(ProtectionCommandService::class)->submit(new CommandSubmission(
            action: $action,
            params: [],
            deviceIds: [$device->id],
            reason: 'Removing the PC from DMS: '.$run->reason,
            origin: 'human',
            requestedBy: $actor->id,
            confirmedBy: $actor,
        ));
        $this->collectRuns($run, $index, $before, ['phase' => $phase, 'phase_started_at' => now()->toIso8601String()]);

        return $phase === 'native'
            ? 'Removing DMS Native Protection: the PC restarts into its original Windows.'
            : 'Removing the DMS protection engine.';
    }

    private function beginRevoke(DeviceDecommission $run, int $index, Device $device, User $actor): ?string
    {
        $grants = $this->activeGrants($device->id);
        if ($grants->isEmpty()) {
            return 'No temporary administrator rights are active.';
        }
        $before = $this->stepRunIds($run, $index);
        foreach ($grants as $grant) {
            app(TempAdminService::class)->revoke($grant, $actor, 'PC removed from DMS');
        }
        $this->collectRuns($run, $index, $before);

        return 'Removing temporary administrator rights: '.$grants->count();
    }

    private function beginSoftware(DeviceDecommission $run, int $index, Device $device, User $actor): ?string
    {
        // Remember the policies first: the PC now leaves its groups and loses its own assignments, so reconcile cannot re-apply what
        // the next step removes. Done with plain deletes on purpose: the group "leave" path would queue the same removals a second time.
        $versionIds = $this->policyVersionIds($device->id);
        $groups = DB::table('device_group_memberships')->where('device_id', $device->id)->pluck('device_group_id')->all();
        DB::table('device_group_memberships')->where('device_id', $device->id)->delete();
        DB::table('policy_assignments')->where('target_type', 'device')->where('target_id', $device->id)->delete();
        $this->setStep($run, $index, ['policy_version_ids' => $versionIds, 'left_groups' => $groups]);
        $steps = $run->steps;
        foreach ($steps as $i => $s) {
            if ($s['key'] === 'remove_settings') {
                $steps[$i]['policy_version_ids'] = $versionIds;
            }
        }
        $run->forceFill(['steps' => $steps])->save();

        $packages = $this->installedPackages($device->id);
        $before = $this->stepRunIds($run, $index);
        $queued = 0;
        $notes = [];
        foreach ($packages as $p) {
            $result = app(PackageUninstallService::class)->queueUninstallForDeviceAndVersion($device->id, $p['version'], $p['package'], $actor->id, 90);
            if ((bool) ($result['queued'] ?? false)) {
                $queued++;
            } else {
                $notes[] = $p['package']->name;
            }
        }
        $this->collectRuns($run, $index, $before);
        // One line per fact (the page shows them as lines, and each line is translated on its own).
        $lines = [$queued > 0 ? 'Apps DMS installed that are being uninstalled: '.$queued : 'No apps installed by DMS.'];
        if ($notes !== []) {
            $lines[] = 'No uninstall method is known for: '.implode(', ', array_slice($notes, 0, 5));
        }
        if ($groups !== []) {
            $lines[] = 'Groups the PC left: '.count($groups);
        }

        return implode("\n", $lines);
    }

    private function beginSettings(DeviceDecommission $run, int $index, Device $device, User $actor): ?string
    {
        $before = $this->stepRunIds($run, $index);
        $parts = [];
        $policyJobs = 0;
        foreach ($run->steps[$index]['policy_version_ids'] ?? [] as $versionId) {
            $policyJobs += app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, (string) $versionId, $actor->id);
        }
        if ($policyJobs > 0) {
            $parts[] = 'Policy settings: '.$policyJobs;
        }
        if ($this->hasAppControl($device->id)) {
            app(LockdownPolicyService::class)->removeFromDevice($device, $actor, 'human', 'PC removed from DMS');
            $parts[] = 'Application control';
        }
        if ($this->hadJob($device->id, [PatchRules::JOB_POLICY])) {
            app(PatchJobs::class)->queue($device, PatchRules::JOB_POLICY, ['remove' => true], $actor->id, 120, 70);
            $parts[] = 'The Windows Update policy';
        }
        if ($this->hasSignIn($device)) {
            app(LogonJobService::class)->queue($device, IdentityJobs::LOGON_UNINSTALL, ['reason' => 'PC removed from DMS'], '', $actor->id);
            $parts[] = 'The Windows sign-in package';
        }
        if (app(PrintSyncService::class)->queueRemoveAll($device, $actor->id) !== null) {
            $parts[] = 'The printers DMS added';
        }
        $this->collectRuns($run, $index, $before);

        return $parts === [] ? 'No DMS settings to remove.' : implode("\n", ['Removing:', ...$parts]);
    }

    private function beginFinalPassword(DeviceDecommission $run, int $index, User $actor): ?string
    {
        $account = LapsAccount::query()->find((string) $run->laps_account_id);
        if ($account === null) {
            throw new RuntimeException('The managed local administrator of this PC is no longer known to DMS.');
        }
        $before = $this->stepRunIds($run, $index);
        app(LapsService::class)->queueRotate($account, $actor->id, 'Final password before the PC leaves DMS');
        $this->collectRuns($run, $index, $before);

        return "Setting a new password for the local administrator. It stays viewable after the removal.\nAccount: ".$account->account_name;
    }

    private function beginLeaveDomain(DeviceDecommission $run, int $index, Device $device, User $actor): ?string
    {
        $before = $this->stepRunIds($run, $index);
        $this->queueJob($device, self::JOB_DOMAIN_LEAVE, ['workgroup' => 'WORKGROUP', 'decommission_id' => $run->id], $actor->id, 120, 95);
        $this->collectRuns($run, $index, $before);

        return 'Leaving the domain (the PC joins the workgroup WORKGROUP).';
    }

    private function beginRemoveAgent(DeviceDecommission $run, int $index, Device $device, User $actor): ?string
    {
        $before = $this->stepRunIds($run, $index);
        $this->queueJob($device, 'uninstall_agent', [
            'service_name' => 'DMSAgent',
            'install_dir' => 'C:\\Program Files\\DMS Agent',
            'data_dir' => 'C:\\ProgramData\\DMS',
            'remove_device_certificate' => true,
            'restart_after_seconds' => 60,
            'decommission_id' => $run->id,
        ] + app(AgentUninstallAuthorization::class)->buildAgentUninstallAuthorizationPayload($actor), $actor->id, 60, 80);
        $this->collectRuns($run, $index, $before);

        return 'Removing the DMS agent; the PC restarts a minute later to finish leaving the domain.';
    }

    /** Server side, after the agent removed itself: AD computer account, certificate, assignments, device status. */
    private function serverCleanup(DeviceDecommission $run, int $index, Device $device, User $actor): ?string
    {
        $notes = [];
        $adName = strtoupper(substr((string) preg_replace('/\..*$/', '', (string) $device->hostname), 0, 15));
        try {
            $gpo = app(GpoService::class);
            $gpo->requireManagement();
            try {
                $change = $gpo->deleteComputer($adName, $actor->id);
                $notes[] = $change === null ? 'The computer account was not in AD: '.$adName : 'The computer account was deleted from AD: '.$adName;
            } catch (Throwable $e) {
                throw new RuntimeException("The AD computer account could not be deleted:\n".$adName.': '.$e->getMessage());
            }
        } catch (RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'The AD computer account could not be deleted')) {
                throw $e;
            }
            $notes[] = 'Samba AD is not connected to DMS. Delete this computer account by hand: '.$adName;
        }

        $revoked = app(PkiService::class)->revokeDevice($device->id, 'PC removed from DMS');
        DB::table('device_group_memberships')->where('device_id', $device->id)->delete();
        DB::table('policy_assignments')->where('target_type', 'device')->where('target_id', $device->id)->delete();
        $openRuns = JobRun::query()->where('device_id', $device->id)->whereIn('status', ['pending', 'acked', 'running'])->pluck('id')->all();
        $this->cancelPendingRuns($openRuns);

        $tags = is_array($device->tags) ? $device->tags : [];
        unset($tags['decommission_id']);
        $tags['decommissioned_at'] = now()->toIso8601String();
        $tags['decommissioned_by'] = $actor->id;
        $device->forceFill(['status' => 'decommissioned', 'tags' => $tags])->save();
        if ($revoked > 0) {
            $notes[] = 'The device certificate was revoked.';
        }
        $this->audit->log('device.decommission.server_cleanup', 'device', $device->id, null, ['decommission_id' => $run->id, 'ad_account' => $adName, 'notes' => $notes, 'cancelled_runs' => count($openRuns)], $actor->id);

        return implode("\n", $notes);
    }

    /**
     * done, wait, or a reason the step failed.
     */
    private function check(DeviceDecommission $run, int $index): string
    {
        $step = $run->steps[$index];
        $runs = JobRun::query()->whereIn('id', $step['run_ids'] ?? [])->get();
        $started = isset($step['started_at']) ? \Illuminate\Support\Carbon::parse($step['started_at']) : now();
        $timedOut = $started->lt(now()->subHours(self::STEP_TIMEOUT_HOURS[$step['key']] ?? self::DEFAULT_TIMEOUT_HOURS));

        if ($runs->contains(fn (JobRun $r) => in_array($r->status, ['pending', 'acked', 'running'], true))) {
            return $timedOut ? 'The PC did not finish this step in time (it may be switched off). Switch it on, then retry the step.' : 'wait';
        }
        $failed = $runs->first(fn (JobRun $r) => $r->status !== 'success');
        if ($failed !== null) {
            return $this->failureMessage($failed);
        }

        if ($step['key'] === 'remove_protection') {
            return $this->checkProtection($run, $index, $timedOut);
        }

        return 'done';
    }

    /** The protection commands succeeded: wait until the PC reports the layout or the engine gone (it restarts in between), then the next phase. */
    private function checkProtection(DeviceDecommission $run, int $index, bool $timedOut): string
    {
        $step = $run->steps[$index];
        $phase = $step['phase'] ?? null;
        if ($phase === null) {
            return 'done';
        }
        $state = DeviceProtectionState::query()->where('device_id', $run->device_id)->first();
        $reportedAfter = $state?->reported_at !== null && isset($step['phase_started_at']) && $state->reported_at->gt(\Illuminate\Support\Carbon::parse($step['phase_started_at']));
        $gone = $phase === 'native' ? NativeInstallFacts::layoutRequiredBlock($state) !== null : $state?->engine_installed !== true;
        if (! ($reportedAfter && $gone)) {
            return $timedOut ? 'The PC did not report the protection as removed in time. Check the PC, then retry the step.' : 'wait';
        }

        $done = $step['done_phases'] ?? [];
        $done[] = $phase;
        $this->setStep($run, $index, ['done_phases' => $done, 'phase' => null]);
        $device = Device::query()->withoutGlobalScopes()->find($run->device_id);
        $actor = User::query()->find($run->requested_by);
        if ($device === null || $actor === null) {
            return 'The device or the administrator who started the run no longer exists.';
        }
        $before = $run->steps[$index]['run_ids'] ?? [];
        $message = $this->nextProtectionPhase($run, $index, $device, $actor);
        if (($run->steps[$index]['phase'] ?? null) === null) {
            return 'done';
        }
        $this->setStep($run, $index, ['run_ids' => array_values(array_diff($run->steps[$index]['run_ids'], $before)), 'message' => $message]);

        return 'wait';
    }

    private function failureMessage(JobRun $run): string
    {
        $result = is_array($run->result_payload) ? $run->result_payload : [];
        $code = strtoupper((string) ($result['error_code'] ?? $run->last_error ?? ''));
        if ($code === 'E_UNSUPPORTED') {
            return 'The DMS agent on this PC is too old for this step. Update the agent (Agent delivery), then retry the step.';
        }
        if (in_array($run->status, ['cancelled', 'expired'], true)) {
            return $run->status === 'expired' ? 'The job for this step expired before the PC ran it. Retry the step.' : 'The job for this step was cancelled before the PC ran it. Retry the step.';
        }
        $text = (string) ($result['message'] ?? $result['error'] ?? $run->last_error ?? 'The PC reported a failure.');

        return "The PC reported a failure:\n".mb_substr($text, 0, 400);
    }

    // ------------------------------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------------------------------

    /**
     * Records the job runs of this step's job types that did not exist in $before (a snapshot taken just before the step sent its
     * jobs). Comparing ids, not times: a retry within the same second must not pick up the failed run of the previous attempt.
     *
     * @param  list<string>  $before
     */
    private function collectRuns(DeviceDecommission $run, int $index, array $before, array $extra = []): void
    {
        $ids = array_values(array_diff($this->stepRunIds($run, $index), $before));
        $this->setStep($run, $index, ['run_ids' => array_values(array_unique(array_merge($run->steps[$index]['run_ids'] ?? [], $ids)))] + $extra);
    }

    /** @return list<string> every job run of this PC with one of the step's job types */
    private function stepRunIds(DeviceDecommission $run, int $index): array
    {
        return JobRun::query()
            ->join('jobs', 'jobs.id', '=', 'job_runs.job_id')
            ->where('job_runs.device_id', $run->device_id)
            ->whereIn('jobs.job_type', self::STEP_JOB_TYPES[$run->steps[$index]['key']] ?? [])
            ->pluck('job_runs.id')->map(fn ($id) => (string) $id)->all();
    }

    /** @param  array<string,mixed>  $payload */
    private function queueJob(Device $device, string $type, array $payload, ?int $actorId, int $ttlMinutes, int $priority): DmsJob
    {
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $device->tenant_id,
            'job_type' => $type,
            'status' => 'queued',
            'priority' => $priority,
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_by' => $actorId,
            'expires_at' => now()->addMinutes($ttlMinutes),
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        return $job;
    }

    /** @param  list<string>  $runIds */
    private function cancelPendingRuns(array $runIds): void
    {
        if ($runIds === []) {
            return;
        }
        JobRun::query()->whereIn('id', $runIds)->where('status', 'pending')->update(['status' => 'cancelled', 'finished_at' => now(), 'next_retry_at' => null]);
    }

    private function setStep(DeviceDecommission $run, int $index, array $changes): void
    {
        $steps = $run->steps;
        $steps[$index] = array_replace($steps[$index], $changes);
        $run->forceFill(['steps' => $steps])->save();
    }

    private function stepIndex(DeviceDecommission $run, string $key): ?int
    {
        foreach ($run->steps as $i => $step) {
            if ($step['key'] === $key) {
                return $i;
            }
        }

        return null;
    }

    private function moveOn(DeviceDecommission $run, int $index): void
    {
        $next = $run->steps[$index + 1]['key'] ?? null;
        if ($next === null) {
            $this->finish($run);

            return;
        }
        $run->forceFill(['current_step' => $next])->save();
    }

    private function finish(DeviceDecommission $run): void
    {
        $run->forceFill(['status' => 'completed', 'current_step' => null, 'finished_at' => now()])->save();
        $this->audit->log('device.decommission.completed', 'device', $run->device_id, null, ['decommission_id' => $run->id, 'hostname' => $run->hostname], $run->requested_by);
    }

    private function failStep(DeviceDecommission $run, int $index, string $message): void
    {
        $this->setStep($run, $index, ['status' => 'failed', 'finished_at' => now()->toIso8601String(), 'message' => $message]);
        $run->forceFill(['status' => 'failed', 'last_error' => mb_substr($message, 0, 1000)])->save();
        $this->audit->log('device.decommission.step_failed', 'device', $run->device_id, null, ['decommission_id' => $run->id, 'step' => $run->steps[$index]['key'], 'message' => mb_substr($message, 0, 300)], $run->requested_by);
    }

    private function clearDeviceTag(DeviceDecommission $run): void
    {
        $device = Device::query()->withoutGlobalScopes()->find($run->device_id);
        if ($device === null) {
            return;
        }
        $tags = is_array($device->tags) ? $device->tags : [];
        if (($tags['decommission_id'] ?? null) === $run->id) {
            unset($tags['decommission_id']);
            $device->forceFill(['tags' => $tags])->save();
        }
    }

    /** @return \Illuminate\Support\Collection<int,TempAdminGrant> */
    private function activeGrants(string $deviceId)
    {
        return TempAdminGrant::query()->where('device_id', $deviceId)->whereIn('status', ['active', 'approved', 'requested'])->get();
    }

    /** @return \Illuminate\Support\Collection<int,array{version:PackageVersion,package:PackageModel}> */
    private function installedPackages(string $deviceId)
    {
        $ids = app(PackageUninstallService::class)->installedPackageVersionIdsForDevice($deviceId);
        if ($ids === []) {
            return collect();
        }
        $versions = PackageVersion::query()->whereIn('id', $ids)->get();
        $packages = PackageModel::query()->whereIn('id', $versions->pluck('package_id')->unique()->all())->get()->keyBy('id');

        return $versions->map(fn (PackageVersion $v) => ['version' => $v, 'package' => $packages->get($v->package_id)])->filter(fn (array $p) => $p['package'] !== null)->values();
    }

    /** @return list<string> */
    private function policyVersionIds(string $deviceId): array
    {
        $groupIds = DB::table('device_group_memberships')->where('device_id', $deviceId)->pluck('device_group_id')->all();
        $ids = DB::table('policy_assignments')->where(fn ($q) => $q->where('target_type', 'device')->where('target_id', $deviceId))
            ->when($groupIds !== [], fn ($q) => $q->orWhere(fn ($q2) => $q2->where('target_type', 'group')->whereIn('target_id', $groupIds)))
            ->pluck('policy_version_id')->filter()->unique()->values()->all();

        return array_map('strval', $ids);
    }

    private function hasAppControl(string $deviceId): bool
    {
        try {
            return app(LockdownPolicyService::class)->policyForDevice($deviceId) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    /** @param  list<string>  $types */
    private function hadJob(string $deviceId, array $types, bool $successOnly = true): bool
    {
        return JobRun::query()->join('jobs', 'jobs.id', '=', 'job_runs.job_id')
            ->where('job_runs.device_id', $deviceId)->whereIn('jobs.job_type', $types)
            ->when($successOnly, fn ($q) => $q->where('job_runs.status', 'success'))
            ->exists();
    }

    private function hasSignIn(Device $device): bool
    {
        $health = LogonJobService::healthOf($device);
        if (is_array($health) && (($health['installed'] ?? null) === true)) {
            return true;
        }

        return $this->hadJob($device->id, [IdentityJobs::LOGON_INSTALL]);
    }

    private static function looksLikeDomainController(Device $device): bool
    {
        $tags = is_array($device->tags) ? $device->tags : [];
        $role = $tags['inventory']['device_identity']['domain_role'] ?? $tags['device_identity']['domain_role'] ?? null;
        if (is_numeric($role)) {
            return (int) $role >= 4; // Win32_ComputerSystem.DomainRole 4/5: backup / primary domain controller
        }

        return str_contains(strtolower((string) $device->os_name), 'server') && str_contains(strtoupper((string) $device->hostname), 'DC');
    }
}

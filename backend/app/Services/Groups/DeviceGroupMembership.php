<?php

namespace App\Services\Groups;

use App\Exceptions\PrivilegedExecutionException;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\PolicyVersion;
use App\Services\Packages\PackageUninstallService;
use App\Services\Policies\PolicyDispatchService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Services\Printing\PrintSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adding a device to a group or taking it out, with what follows: a device that joins gets the group's policies and package
 * installs; a device that leaves gets the policy removal profiles, a policy reconcile and the package uninstalls. Used by the
 * group pages and by dynamic groups (DynamicDeviceGroups), so both behave the same.
 */
class DeviceGroupMembership
{
    /** @return array{added:bool,policy_jobs:int,package_runs:int} */
    public function join(string $groupId, string $deviceId, ?int $actor): array
    {
        $exists = DB::table('device_group_memberships')->where('device_group_id', $groupId)->where('device_id', $deviceId)->exists();
        if ($exists) {
            return ['added' => false, 'policy_jobs' => 0, 'package_runs' => 0];
        }
        DB::table('device_group_memberships')->insert(['device_group_id' => $groupId, 'device_id' => $deviceId, 'created_at' => now()]);
        $this->markPrintingDirty($deviceId);

        return ['added' => true] + $this->backfill($groupId, $deviceId, $actor);
    }

    /** @return array{removed:bool,policy_remove_jobs:int,policy_reconcile_jobs:int,package_uninstall_jobs:int} */
    public function leave(string $groupId, string $deviceId, ?int $actor): array
    {
        $versionIds = DB::table('policy_assignments')->where('target_type', 'group')->where('target_id', $groupId)
            ->pluck('policy_version_id')->filter()->unique()->values();
        $deleted = DB::table('device_group_memberships')->where('device_group_id', $groupId)->where('device_id', $deviceId)->delete();
        if ($deleted === 0) {
            return ['removed' => false, 'policy_remove_jobs' => 0, 'policy_reconcile_jobs' => 0, 'package_uninstall_jobs' => 0];
        }
        $this->markPrintingDirty($deviceId);
        $removeJobs = 0;
        foreach ($versionIds as $versionId) {
            $removeJobs += app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($deviceId, (string) $versionId, $actor);
        }

        return [
            'removed' => true,
            'policy_remove_jobs' => $removeJobs,
            'policy_reconcile_jobs' => app(PolicyDispatchService::class)->queuePolicyReconcileForDevice($deviceId, $actor),
            'package_uninstall_jobs' => $this->queuePackageUninstalls($groupId, $deviceId, $actor),
        ];
    }

    /** @return array{policy_jobs:int,package_runs:int} */
    public function backfill(string $groupId, string $deviceId, ?int $actor): array
    {
        $this->markPrintingDirty($deviceId);
        $queuedPolicyJobs = 0;
        $queuedPackageRuns = 0;
        $versionIds = DB::table('policy_assignments')->where('target_type', 'group')->where('target_id', $groupId)
            ->pluck('policy_version_id')->filter()->unique()->values();
        foreach ($versionIds as $versionId) {
            $version = PolicyVersion::query()->find((string) $versionId);
            if (! $version) {
                continue;
            }
            try {
                app(PolicyDispatchService::class)->queueApplyPolicyJob($version, 'device', $deviceId, $actor, true);
            } catch (PrivilegedExecutionException) {
                continue; // a privileged version that is not approved is skipped (the refusal is audited); the group's other policies still apply
            } catch (\DomainException $refused) {
                report($refused); // a stored rule weakens Point and Print (PointAndPrintGuard): skip it, the group's other policies still apply

                continue;
            }
            $queuedPolicyJobs++;
        }

        $latestByPackageVersion = [];
        foreach (DmsJob::query()->where('target_type', 'group')->where('target_id', $groupId)
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'])
            ->orderByDesc('created_at')->get() as $job) {
            $packageVersionId = (string) ((is_array($job->payload) ? $job->payload : [])['package_version_id'] ?? '');
            if ($packageVersionId !== '' && ! array_key_exists($packageVersionId, $latestByPackageVersion)) {
                $latestByPackageVersion[$packageVersionId] = $job;
            }
        }
        foreach ($latestByPackageVersion as $job) {
            if (JobRun::query()->where('job_id', $job->id)->where('device_id', $deviceId)->exists()) {
                continue;
            }
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $deviceId, 'status' => 'pending', 'next_retry_at' => null]);
            $queuedPackageRuns++;
        }

        return ['policy_jobs' => $queuedPolicyJobs, 'package_runs' => $queuedPackageRuns];
    }

    /** The printers of a PC follow its groups: have the printing reconcile look at it again. Never lets a printing problem break a group change. */
    private function markPrintingDirty(string $deviceId): void
    {
        try {
            app(PrintSyncService::class)->markDirty([$deviceId]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function queuePackageUninstalls(string $groupId, string $deviceId, ?int $actor): int
    {
        $versionIds = DmsJob::query()->where('target_type', 'group')->where('target_id', $groupId)
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'])
            ->get(['payload'])
            ->map(fn (DmsJob $job) => (string) ((is_array($job->payload) ? $job->payload : [])['package_version_id'] ?? ''))
            ->filter()->unique()->values();
        if ($versionIds->isEmpty()) {
            return 0;
        }
        $versions = PackageVersion::query()->whereIn('id', $versionIds)->get()->keyBy('id');
        $packages = PackageModel::query()->whereIn('id', $versions->pluck('package_id')->unique()->values())->get()->keyBy('id');
        $count = 0;
        foreach ($versionIds as $versionId) {
            $version = $versions->get($versionId);
            $package = $version ? $packages->get($version->package_id) : null;
            if ($version && $package && (bool) (app(PackageUninstallService::class)->queueUninstallForDeviceAndVersion($deviceId, $version, $package, $actor, 100)['queued'] ?? false)) {
                $count++;
            }
        }

        return $count;
    }
}

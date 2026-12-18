<?php

namespace App\Http\Controllers\Web\Groups;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\AuditLogger;
use App\Services\Packages\PackageDeliveryService;
use App\Services\Packages\PackageUninstallService;
use App\Services\Policies\PolicyCatalogService;
use App\Exceptions\PrivilegedExecutionException;
use App\Services\Policies\PolicyCommandClassifier;
use App\Services\Policies\PolicyDispatchService;
use App\Services\Policies\PrivilegedExecutionService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Services\Policies\PolicyRuleValidator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class GroupController extends Controller
{
    public function groups(): View
    {
        // Search, filter and sort happen in the browser, so one page holds plenty of groups.
        $groups = DeviceGroup::query()->latest('updated_at')->paginate(100);
        $groupIds = $groups->getCollection()->pluck('id');

        // Totals over every group of this organization, not only this page.
        $allIds = DeviceGroup::query()->pluck('id');
        $totals = [
            'members' => (int) \DB::table('device_group_memberships')->whereIn('device_group_id', $allIds)->distinct()->count('device_id'),
            'policies' => (int) \DB::table('policy_assignments')->where('target_type', 'group')->whereIn('target_id', $allIds)->count(),
            'packages' => (int) DmsJob::query()->where('target_type', 'group')->whereIn('target_id', $allIds)
                ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'])->count(),
        ];

        $memberCounts = \DB::table('device_group_memberships')
            ->selectRaw('device_group_id, count(*) as total')
            ->whereIn('device_group_id', $groupIds)
            ->groupBy('device_group_id')
            ->pluck('total', 'device_group_id');
        $policyCounts = \DB::table('policy_assignments')
            ->selectRaw('target_id, count(*) as total')
            ->where('target_type', 'group')
            ->whereIn('target_id', $groupIds)
            ->groupBy('target_id')
            ->pluck('total', 'target_id');
        $packageCounts = DmsJob::query()
            ->selectRaw('target_id, count(*) as total')
            ->where('target_type', 'group')
            ->whereIn('target_id', $groupIds)
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'])
            ->groupBy('target_id')
            ->pluck('total', 'target_id');

        $fleetDots = app(\App\Services\Dashboard\FleetDots::class)->read(auth()->user());

        return view('admin.groups', [
            'groups' => $groups,
            'memberCounts' => $memberCounts,
            'policyCounts' => $policyCounts,
            'packageCounts' => $packageCounts,
            'totals' => $totals,
            // Modern view: the Fleet orbit above the groups (partials/modern-desk/fleet-orbit); null without devices.read.
            'fleetOrbit' => $fleetDots !== null ? \App\Services\Dashboard\FleetOrbit::layout($fleetDots) : null,
            'fleetOrbitTotal' => $fleetDots !== null ? Device::query()->count() : 0,
        ]);
    }

    public function groupsCreate(): View
    {
        return view('admin.groups-create', [
            'devices' => Device::query()->orderBy('hostname')->get(['id', 'hostname']),
        ]);
    }

    public function groupDetail(Request $request, string $groupId): View
    {
        $group = DeviceGroup::query()->findOrFail($groupId);
        $defaultPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');

        $members = \DB::table('device_group_memberships as m')
            ->join('devices as d', 'd.id', '=', 'm.device_id')
            ->where('m.device_group_id', $group->id)
            ->select([
                'm.device_id',
                'm.created_at',
                'd.hostname',
                'd.status',
                'd.last_seen_at',
                'd.agent_version',
            ])
            ->orderBy('d.hostname')
            ->get()
            // Same online/offline rule as the device list (the stored column stays "online" after a PC goes away).
            ->map(function ($member) {
                $member->status = Device::presenceOf($member->status, $member->last_seen_at);

                return $member;
            });
        $availableDevices = Device::query()
            ->whereNotIn('id', function ($query) use ($group) {
                $query->select('device_id')
                    ->from('device_group_memberships')
                    ->where('device_group_id', $group->id);
            })
            ->orderBy('hostname')
            ->get(['id', 'hostname']);

        $policies = \DB::table('policy_assignments as a')
            ->join('policy_versions as pv', 'pv.id', '=', 'a.policy_version_id')
            ->join('policies as p', 'p.id', '=', 'pv.policy_id')
            ->where('a.target_type', 'group')
            ->where('a.target_id', $group->id)
            ->select([
                'a.id as assignment_id',
                'pv.id as policy_version_id',
                'pv.version_number',
                'pv.status as policy_version_status',
                'pv.updated_at',
                'p.id as policy_id',
                'p.name as policy_name',
                'p.slug as policy_slug',
            ])
            ->orderByDesc('pv.updated_at')
            ->get();
        $assignedPolicyVersionIds = $policies
            ->pluck('policy_version_id')
            ->filter()
            ->unique()
            ->values();
        $policyVersionOptions = PolicyVersion::query()
            ->join('policies', 'policies.id', '=', 'policy_versions.policy_id')
            ->when($assignedPolicyVersionIds->isNotEmpty(), function ($query) use ($assignedPolicyVersionIds) {
                $query->whereNotIn('policy_versions.id', $assignedPolicyVersionIds->all());
            })
            ->select([
                'policy_versions.id',
                'policy_versions.version_number',
                'policy_versions.status',
                'policy_versions.updated_at',
                'policies.name as policy_name',
                'policies.slug as policy_slug',
            ])
            ->orderBy('policies.name')
            ->orderByDesc('policy_versions.version_number')
            ->get();

        $groupPackageJobs = DmsJob::query()
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'])
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->orderByDesc('created_at')
            ->limit(300)
            ->get();

        $packageVersionIds = $groupPackageJobs
            ->map(function (DmsJob $job) {
                $payload = is_array($job->payload) ? $job->payload : [];
                return (string) ($payload['package_version_id'] ?? '');
            })
            ->filter(fn ($id) => $id !== '')
            ->unique()
            ->values();
        $packageVersionsById = PackageVersion::query()
            ->whereIn('id', $packageVersionIds)
            ->get(['id', 'package_id', 'version', 'channel'])
            ->keyBy('id');
        $packagesById = PackageModel::query()
            ->whereIn('id', $packageVersionsById->pluck('package_id')->filter()->unique()->values())
            ->get(['id', 'name', 'slug'])
            ->keyBy('id');
        $jobRunSummaryByJob = $this->packageRunSummaries($groupPackageJobs);
        // One row per package version: the newest group job stands for it (a re-run from the job page makes another group job
        // of the same version; its runs are counted in the same row).
        $packages = $groupPackageJobs->unique(function (DmsJob $job) {
            $versionId = (string) ((is_array($job->payload) ? $job->payload : [])['package_version_id'] ?? '');

            return $versionId !== '' ? 'v:'.$versionId : 'j:'.$job->id;
        })->values()->map(function (DmsJob $job) use ($packageVersionsById, $packagesById, $jobRunSummaryByJob) {
            $payload = is_array($job->payload) ? $job->payload : [];
            $versionId = (string) ($payload['package_version_id'] ?? '');
            $version = $packageVersionsById->get($versionId);
            $package = $version ? $packagesById->get($version->package_id) : null;
            $summary = $jobRunSummaryByJob->get($job->id, ['pending' => 0, 'running' => 0, 'acked' => 0, 'success' => 0, 'failed' => 0]);

            return (object) [
                'job_id' => $job->id,
                'job_type' => $job->job_type,
                // From the newest run per PC once there are runs, so a successful re-run does not leave the row "failed".
                'job_status' => $summary['success'] > 0 && $summary['failed'] + $summary['pending'] + $summary['running'] + $summary['acked'] === 0
                    ? 'success' : $job->status,
                'created_at' => $job->created_at,
                'package_name' => $package?->name,
                'package_slug' => $package?->slug,
                'package_version' => $version?->version,
                'package_channel' => $version?->channel,
                'run_summary' => $jobRunSummaryByJob->get($job->id, ['pending' => 0, 'running' => 0, 'acked' => 0, 'success' => 0, 'failed' => 0]),
            ];
        });

        $packageVersionOptions = PackageVersion::query()
            ->join('packages', 'packages.id', '=', 'package_versions.package_id')
            ->when($packageVersionIds->isNotEmpty(), function ($query) use ($packageVersionIds) {
                $query->whereNotIn('package_versions.id', $packageVersionIds->all());
            })
            ->select([
                'package_versions.id',
                'package_versions.package_id',
                'package_versions.version',
                'package_versions.channel',
                'packages.name as package_name',
                'packages.slug as package_slug',
                'packages.package_type',
            ])
            ->orderBy('packages.name')
            ->orderByDesc('package_versions.created_at')
            ->get();

        $kioskPresetMatrix = $this->kioskLockdownPresetMatrix();
        $kioskPresetKeys = collect($kioskPresetMatrix)
            ->flatMap(fn (array $section) => (array) ($section['preset_keys'] ?? []))
            ->filter(fn ($key) => is_string($key) && trim($key) !== '')
            ->unique()
            ->values();
        $kioskPresetSlugMap = collect(app(PolicyCatalogService::class)->policyCatalog())
            ->filter(fn ($item) => is_array($item))
            ->whereIn('key', $kioskPresetKeys->all())
            ->mapWithKeys(fn ($item) => [(string) $item['key'] => (string) ($item['slug'] ?? '')]);
        $assignedKioskPresetKeys = \DB::table('policy_assignments as a')
            ->join('policy_versions as pv', 'pv.id', '=', 'a.policy_version_id')
            ->join('policies as p', 'p.id', '=', 'pv.policy_id')
            ->where('a.target_type', 'group')
            ->where('a.target_id', $group->id)
            ->whereIn('p.slug', $kioskPresetSlugMap->values()->filter()->all())
            ->pluck('p.slug')
            ->unique()
            ->values();
        $assignedKioskPresetMap = $kioskPresetSlugMap
            ->map(fn (string $slug) => $slug !== '' && $assignedKioskPresetKeys->contains($slug))
            ->all();

        return view('admin.group-detail', [
            'group' => $group,
            'ouPaths' => \App\Models\Identity\DirectoryOu::query()->orderBy('path')->limit(1000)->pluck('path'),
            'availableDevices' => $availableDevices,
            'members' => $members,
            'policies' => $policies,
            'packages' => $packages,
            'policyVersionOptions' => $policyVersionOptions,
            'packageVersionOptions' => $packageVersionOptions,
            'defaultPublicBase' => $defaultPublicBase,
            'kioskPresetMatrix' => $kioskPresetMatrix,
            'assignedKioskPresetMap' => $assignedKioskPresetMap,
        ]);
    }

    public function createGroup(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void {
                // DeviceGroup is tenant scoped, so this only compares with the groups of the current tenant.
                if (DeviceGroup::nameTaken((string) $value)) {
                    $fail('A group with this name already exists. Choose a different name.');
                }
            }],
            'description' => ['nullable', 'string', 'max:1000'],
            'device_ids' => ['nullable', 'array'],
            'device_ids.*' => ['uuid'],
            'mode' => ['nullable', 'in:static,dynamic'],
        ], [], [
            'name' => __('Group name'),
            'description' => __('Description'),
            'device_ids' => __('Members'),
        ]);

        // A dynamic group takes its members from a rule (same fields as the group page), so the rule is checked before anything is saved.
        $dynamicRule = null;
        if (($data['mode'] ?? 'static') === 'dynamic') {
            $conditions = [];
            $ops = (array) $request->input('rule_op', []);
            $values = (array) $request->input('rule_value', []);
            foreach ((array) $request->input('rule_attribute', []) as $i => $attr) {
                $conditions[] = ['attribute' => (string) $attr, 'op' => (string) ($ops[$i] ?? 'equals'), 'value' => (string) ($values[$i] ?? '')];
            }
            try {
                $dynamicRule = app(\App\Services\Groups\DynamicDeviceGroups::class)->validate(['match' => $request->input('match', 'all'), 'conditions' => $conditions]);
            } catch (\RuntimeException $e) {
                return back()->withInput()->withErrors(['group' => $e->getMessage()]);
            }
        }

        $group = DeviceGroup::query()->create([
            'id' => (string) Str::uuid(),
            'name' => trim($data['name']),
            'description' => $data['description'] ?? null,
            'dynamic_rule' => $dynamicRule,
        ]);

        if ($dynamicRule !== null) {
            $data['device_ids'] = [];
            $result = app(\App\Services\Groups\DynamicDeviceGroups::class)->sync($group->fresh(), false, $request->user()?->id);
        }

        if (! empty($data['device_ids'])) {
            foreach ($data['device_ids'] as $deviceId) {
                \DB::table('device_group_memberships')->insert([
                    'device_group_id' => $group->id,
                    'device_id' => $deviceId,
                    'created_at' => now(),
                ]);
            }
        }

        $auditLogger->log('group.create.web', 'device_group', $group->id, null, $group->toArray(), $request->user()?->id);

        return redirect()->route('admin.groups')->with('status', 'Group created.');
    }

    public function deleteGroup(Request $request, string $groupId, AuditLogger $auditLogger): RedirectResponse
    {
        $group = DeviceGroup::query()->findOrFail($groupId);
        $before = $group->toArray();

        $deviceIds = \DB::table('device_group_memberships')
            ->where('device_group_id', $group->id)
            ->pluck('device_id')
            ->filter()
            ->unique()
            ->values();

        $groupPolicyVersionIds = \DB::table('policy_assignments')
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->pluck('policy_version_id')
            ->filter()
            ->unique()
            ->values();

        $queuedPolicyRemove = 0;
        $queuedPolicyReconcile = 0;
        $queuedPackageUninstalls = 0;
        foreach ($deviceIds as $deviceId) {
            foreach ($groupPolicyVersionIds as $policyVersionId) {
                $queuedPolicyRemove += app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice((string) $deviceId, (string) $policyVersionId, $request->user()?->id);
            }
            $queuedPolicyReconcile += app(PolicyDispatchService::class)->queuePolicyReconcileForDevice((string) $deviceId, $request->user()?->id);
            $queuedPackageUninstalls += $this->queueGroupPackageUninstallsForDevice($group->id, (string) $deviceId, $request->user()?->id);
        }

        $groupJobIds = DmsJob::query()
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->pluck('id')
            ->values();

        \DB::transaction(function () use ($group, $groupJobIds) {
            \DB::table('device_group_memberships')->where('device_group_id', $group->id)->delete();
            \DB::table('policy_assignments')->where('target_type', 'group')->where('target_id', $group->id)->delete();
            if ($groupJobIds->isNotEmpty()) {
                \DB::table('job_events')->whereIn('job_run_id', function ($query) use ($groupJobIds) {
                    $query->select('id')->from('job_runs')->whereIn('job_id', $groupJobIds);
                })->delete();
                \DB::table('job_runs')->whereIn('job_id', $groupJobIds)->delete();
                \DB::table('jobs')->whereIn('id', $groupJobIds)->delete();
            }
            DeviceGroup::query()->where('id', $group->id)->delete();
        });

        $auditLogger->log('group.delete.web', 'device_group', $group->id, $before, [
            'members_removed' => $deviceIds->count(),
            'policy_assignments_removed' => $groupPolicyVersionIds->count(),
            'group_jobs_removed' => $groupJobIds->count(),
            'queued_policy_remove_jobs' => $queuedPolicyRemove,
            'queued_policy_reconcile_jobs' => $queuedPolicyReconcile,
            'queued_package_uninstall_jobs' => $queuedPackageUninstalls,
        ], $request->user()?->id);

        return redirect()->route('admin.groups')->with(
            'status',
            "Group deleted. Queued {$queuedPolicyRemove} policy remove job(s), {$queuedPolicyReconcile} policy reconcile job(s), and {$queuedPackageUninstalls} package uninstall job(s)."
        );
    }

    public function bulkAssignGroupMembers(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'device_group_id' => ['required', 'uuid'],
            'device_ids' => ['required', 'array', 'min:1'],
            'device_ids.*' => ['uuid'],
        ]);
        $target = DeviceGroup::query()->find($data['device_group_id']);
        if ($target !== null && \App\Services\Groups\DynamicDeviceGroups::isDynamic($target)) {
            return back()->withErrors(['group' => 'The members of a dynamic group follow its rule. Change the rule instead.']);
        }

        $inserted = 0;
        $queuedPolicyJobs = 0;
        $queuedPackageRuns = 0;
        foreach ($data['device_ids'] as $deviceId) {
            $exists = \DB::table('device_group_memberships')
                ->where('device_group_id', $data['device_group_id'])
                ->where('device_id', $deviceId)
                ->exists();
            if ($exists) {
                continue;
            }

            \DB::table('device_group_memberships')->insert([
                'device_group_id' => $data['device_group_id'],
                'device_id' => $deviceId,
                'created_at' => now(),
            ]);
            $inserted++;

            $backfill = $this->backfillGroupAssignmentsForDevice($data['device_group_id'], $deviceId, $request->user()?->id);
            $queuedPolicyJobs += $backfill['policy_jobs'];
            $queuedPackageRuns += $backfill['package_runs'];
        }

        $auditLogger->log('group.bulk_assign.web', 'device_group', $data['device_group_id'], null, [
            'inserted' => $inserted,
            'device_count' => count($data['device_ids']),
            'queued_policy_jobs' => $queuedPolicyJobs,
            'queued_package_runs' => $queuedPackageRuns,
        ], $request->user()?->id);

        return back()->with('status', "Bulk group assignment complete. Added {$inserted} device(s), queued {$queuedPolicyJobs} policy job(s), {$queuedPackageRuns} package run(s).");
    }

    public function addGroupMember(Request $request, string $groupId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'uuid', 'exists:devices,id'],
        ], [], ['device_id' => trans('validation.labels.pc_to_add')]);

        $group = DeviceGroup::query()->findOrFail($groupId);
        if (\App\Services\Groups\DynamicDeviceGroups::isDynamic($group)) {
            return back()->withErrors(['group' => 'The members of a dynamic group follow its rule. Change the rule instead.']);
        }
        $exists = \DB::table('device_group_memberships')
            ->where('device_group_id', $group->id)
            ->where('device_id', $data['device_id'])
            ->exists();

        if (! $exists) {
            \DB::table('device_group_memberships')->insert([
                'device_group_id' => $group->id,
                'device_id' => $data['device_id'],
                'created_at' => now(),
            ]);
        }

        $backfill = ['policy_jobs' => 0, 'package_runs' => 0];
        if (! $exists) {
            $backfill = $this->backfillGroupAssignmentsForDevice($group->id, $data['device_id'], $request->user()?->id);
        }

        $auditLogger->log('group.member.add.web', 'device_group', $group->id, null, [
            'device_id' => $data['device_id'],
            'created' => ! $exists,
            'queued_policy_jobs' => $backfill['policy_jobs'],
            'queued_package_runs' => $backfill['package_runs'],
        ], $request->user()?->id);

        if ($exists) {
            return back()->with('status', 'Device is already in group.');
        }

        return back()->with('status', "Device added to group. Queued {$backfill['policy_jobs']} policy job(s) and {$backfill['package_runs']} package run(s).");
    }

    public function removeGroupMember(Request $request, string $groupId, string $deviceId, AuditLogger $auditLogger): RedirectResponse
    {
        $group = DeviceGroup::query()->findOrFail($groupId);
        if (\App\Services\Groups\DynamicDeviceGroups::isDynamic($group)) {
            return back()->withErrors(['group' => 'The members of a dynamic group follow its rule. Change the rule instead.']);
        }
        $left = app(\App\Services\Groups\DeviceGroupMembership::class)->leave($group->id, $deviceId, $request->user()?->id);
        $deleted = $left['removed'] ? 1 : 0;
        $queuedPolicyRemove = $left['policy_remove_jobs'];
        $queuedPolicyReconcile = $left['policy_reconcile_jobs'];
        $queuedPackageUninstalls = $left['package_uninstall_jobs'];

        $auditLogger->log('group.member.remove.web', 'device_group', $group->id, null, [
            'device_id' => $deviceId,
            'deleted' => $deleted > 0,
            'queued_policy_remove_jobs' => $queuedPolicyRemove,
            'queued_policy_reconcile_jobs' => $queuedPolicyReconcile,
            'queued_package_uninstall_jobs' => $queuedPackageUninstalls,
        ], $request->user()?->id);

        if ($deleted > 0) {
            return back()->with('status', "Device removed from group. Queued {$queuedPolicyRemove} policy remove job(s), {$queuedPolicyReconcile} policy reconcile job(s), and {$queuedPackageUninstalls} uninstall job(s).");
        }

        return back()->with('status', 'Device was not a member of this group.');
    }

    /** Sets, changes or clears the membership rule of a group, then makes the members follow it. */
    public function saveDynamicRule(Request $request, string $groupId, \App\Services\Groups\DynamicDeviceGroups $dynamic, AuditLogger $auditLogger): RedirectResponse
    {
        $group = DeviceGroup::query()->findOrFail($groupId);
        if (\App\Services\Groups\OuTargetGroups::isOuGroup($group)) {
            return back()->withErrors(['group' => 'DMS keeps this group for policies assigned to an OU; its rule cannot be changed. Assign the policy to another OU instead.']);
        }
        $before = $group->dynamic_rule;
        if ($request->input('mode') === 'static') {
            $group->forceFill(['dynamic_rule' => null])->save();
            $auditLogger->log('group.dynamic.rule_cleared', 'device_group', $group->id, ['rule' => $before], null, $request->user()?->id);

            return back()->with('status', 'The group is static again. Its members stay until you remove them.');
        }
        $attrs = (array) $request->input('rule_attribute', []);
        $ops = (array) $request->input('rule_op', []);
        $values = (array) $request->input('rule_value', []);
        $conditions = [];
        foreach ($attrs as $i => $attr) {
            $conditions[] = ['attribute' => (string) $attr, 'op' => (string) ($ops[$i] ?? 'equals'), 'value' => (string) ($values[$i] ?? '')];
        }
        try {
            $rule = $dynamic->validate(['match' => $request->input('match', 'all'), 'conditions' => $conditions]);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['group' => $e->getMessage()]);
        }
        $group->forceFill(['dynamic_rule' => $rule])->save();
        $auditLogger->log('group.dynamic.rule_saved', 'device_group', $group->id, ['rule' => $before], ['rule' => $rule], $request->user()?->id);
        $result = $dynamic->sync($group->fresh(), false, $request->user()?->id);
        if ($result['aborted'] !== null) {
            return back()->withErrors(['group' => 'Rule saved. '.$result['aborted']]);
        }

        return back()->with('status', 'Rule saved: '.$result['added'].' device(s) joined, '.$result['removed'].' left. Their policies and packages were queued.');
    }

    public function syncDynamic(Request $request, string $groupId, \App\Services\Groups\DynamicDeviceGroups $dynamic): RedirectResponse
    {
        $group = DeviceGroup::query()->findOrFail($groupId);
        $force = $request->boolean('force');
        if ($force && trim((string) $request->input('confirm')) !== 'SYNC') {
            return back()->withErrors(['confirm' => 'Type SYNC to run past the safety limit.']);
        }
        $result = $dynamic->sync($group, $force, $request->user()?->id);
        if ($result['aborted'] !== null) {
            return back()->withErrors(['group' => $result['aborted']]);
        }

        return back()->with('status', 'Members updated: '.$result['added'].' joined, '.$result['removed'].' left.');
    }

    public function removeGroupPolicyAssignment(Request $request, string $groupId, string $assignmentId, AuditLogger $auditLogger): RedirectResponse
    {
        $group = DeviceGroup::query()->findOrFail($groupId);
        $assignment = \DB::table('policy_assignments')
            ->where('id', $assignmentId)
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->first();

        if (! $assignment) {
            return back()->withErrors(['group_policy' => 'Policy assignment not found for this group.']);
        }

        $removedPolicyVersionId = (string) ($assignment->policy_version_id ?? '');
        $deviceIds = \DB::table('device_group_memberships')
            ->where('device_group_id', $group->id)
            ->pluck('device_id')
            ->filter()
            ->unique()
            ->values();

        \DB::table('policy_assignments')->where('id', $assignmentId)->delete();
        $cleanupQueued = 0;
        if ($removedPolicyVersionId !== '' && $deviceIds->isNotEmpty()) {
            foreach ($deviceIds as $deviceId) {
                $cleanupQueued += app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice((string) $deviceId, $removedPolicyVersionId, $request->user()?->id);
            }
        }
        $queued = app(PolicyDispatchService::class)->queuePolicyReconcileForTarget('group', $group->id, $request->user()?->id);

        $auditLogger->log('group.policy_assignment.remove.web', 'policy_assignment', $assignmentId, (array) $assignment, [
            'queued_policy_remove_jobs' => $cleanupQueued,
            'queued_policy_reconcile_jobs' => $queued,
        ], $request->user()?->id);

        return back()->with('status', "Policy removed from group. Queued {$cleanupQueued} remove policy job(s) and {$queued} reconcile job(s).");
    }

    public function addGroupPolicyAssignment(Request $request, string $groupId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'policy_version_id' => ['required', 'uuid', 'exists:policy_versions,id'],
            'queue_now' => ['nullable', 'boolean'],
            'confirm_wide_scope' => ['nullable', 'boolean'],
        ], [], ['policy_version_id' => trans('validation.labels.policy_version')]);

        $group = DeviceGroup::query()->findOrFail($groupId);
        $policyVersion = PolicyVersion::query()->findOrFail($data['policy_version_id']);
        $scopeConfirmed = (bool) ($data['confirm_wide_scope'] ?? false);
        if ($request->boolean('queue_now')) {
            // Refused before the assignment exists: a privileged version needs a password-confirmed approval and a confirmed scope.
            app(\App\Services\Policies\PrivilegedExecutionService::class)->assertDispatchable($policyVersion, 'group', $group->id, $request->user()?->id, $scopeConfirmed);
        }

        $existing = \DB::table('policy_assignments')
            ->where('policy_version_id', $policyVersion->id)
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->first();

        $created = false;
        $assignmentId = $existing->id ?? null;
        if (! $existing) {
            $assignmentId = (string) Str::uuid();
            \DB::table('policy_assignments')->insert([
                'id' => $assignmentId,
                'policy_version_id' => $policyVersion->id,
                'target_type' => 'group',
                'target_id' => $group->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $created = true;
        }

        $queued = false;
        if ($request->boolean('queue_now')) {
            app(PolicyDispatchService::class)->queueApplyPolicyJob($policyVersion, 'group', $group->id, $request->user()?->id, $scopeConfirmed);
            $queued = true;
        }

        $auditLogger->log('group.policy_assignment.add.web', 'policy_assignment', (string) $assignmentId, null, [
            'group_id' => $group->id,
            'policy_version_id' => $policyVersion->id,
            'created_assignment' => $created,
            'queued_apply_job' => $queued,
        ], $request->user()?->id);

        if ($created && $queued) {
            return back()->with('status', 'Policy assigned to group and apply job queued.');
        }
        if ($created) {
            return back()->with('status', 'Policy assigned to group.');
        }
        if ($queued) {
            return back()->with('status', 'Policy assignment already exists. Apply job queued.');
        }

        return back()->with('status', 'Policy assignment already exists.');
    }

    public function applyGroupKioskLockdown(Request $request, string $groupId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'queue_now' => ['nullable', 'boolean'],
            'include_app_controls' => ['nullable', 'boolean'],
            'include_usb_lock' => ['nullable', 'boolean'],
            'include_local_admin_restriction' => ['nullable', 'boolean'],
            'include_shell_lock' => ['nullable', 'boolean'],
            'include_taskmgr_lock' => ['nullable', 'boolean'],
            'include_control_panel_lock' => ['nullable', 'boolean'],
            'confirm_wide_scope' => ['nullable', 'boolean'],
        ]);
        $scopeConfirmed = (bool) ($data['confirm_wide_scope'] ?? false);

        $group = DeviceGroup::query()->findOrFail($groupId);
        $queueNow = $request->boolean('queue_now');
        $matrix = $this->kioskLockdownPresetMatrix();

        $selectedKeys = collect($matrix)
            ->filter(function (array $section) use ($data) {
                $toggle = (string) ($section['toggle'] ?? '');
                if ($toggle === '') {
                    return false;
                }
                return (bool) ($data[$toggle] ?? false);
            })
            ->flatMap(fn (array $section) => (array) ($section['preset_keys'] ?? []))
            ->filter(fn ($key) => is_string($key) && trim($key) !== '')
            ->map(fn ($key) => trim((string) $key))
            ->unique()
            ->values();

        if ($selectedKeys->isEmpty()) {
            return back()->withErrors(['group_policy' => 'Select at least one kiosk control section.']);
        }

        $catalogByKey = collect(app(PolicyCatalogService::class)->policyCatalog())
            ->filter(fn ($item) => is_array($item))
            ->keyBy(fn ($item) => (string) ($item['key'] ?? ''));

        $createdPolicies = 0;
        $createdVersions = 0;
        $createdAssignments = 0;
        $queuedJobs = 0;
        $appliedKeys = [];
        $missingKeys = [];
        $errors = [];

        foreach ($selectedKeys as $presetKey) {
            $catalogItem = $catalogByKey->get((string) $presetKey);
            if (! is_array($catalogItem)) {
                $missingKeys[] = (string) $presetKey;
                continue;
            }

            try {
                $ensured = $this->ensureCatalogPresetPolicyVersion($catalogItem, $request->user()?->id);
            } catch (PrivilegedExecutionException $exception) {
                $errors[] = (string) $presetKey.': '.$exception->getMessage();
                continue;
            }
            $version = $ensured['version'] ?? null;
            if (! $version instanceof PolicyVersion) {
                $errors[] = 'Failed to prepare policy preset: '.(string) $presetKey
                    .(isset($ensured['error']) ? ' ('.$ensured['error'].')' : '');
                continue;
            }

            if ((bool) ($ensured['policy_created'] ?? false)) {
                $createdPolicies++;
            }
            if ((bool) ($ensured['version_created'] ?? false)) {
                $createdVersions++;
            }

            if ($queueNow) {
                try {
                    app(PrivilegedExecutionService::class)->assertDispatchable($version, 'group', $group->id, $request->user()?->id, $scopeConfirmed);
                } catch (PrivilegedExecutionException $exception) {
                    $errors[] = (string) $presetKey.': '.$exception->getMessage();
                    continue;
                }
            }
            $created = app(PolicyDispatchService::class)->createPolicyAssignment($version->id, 'group', $group->id);
            if ($created) {
                $createdAssignments++;
            }

            if ($queueNow) {
                app(PolicyDispatchService::class)->queueApplyPolicyJob($version, 'group', $group->id, $request->user()?->id, $scopeConfirmed);
                $queuedJobs++;
            }

            $appliedKeys[] = (string) $presetKey;
        }

        $auditLogger->log('group.kiosk_lockdown.apply.web', 'device_group', $group->id, null, [
            'selected_keys' => $selectedKeys->all(),
            'applied_keys' => $appliedKeys,
            'missing_keys' => $missingKeys,
            'errors' => $errors,
            'created_policies' => $createdPolicies,
            'created_versions' => $createdVersions,
            'created_assignments' => $createdAssignments,
            'queued_jobs' => $queuedJobs,
            'queue_now' => $queueNow,
        ], $request->user()?->id);

        if ($errors !== []) {
            return back()->withErrors([
                'group_policy' => 'Kiosk lockdown partially applied. '.implode(' | ', array_unique($errors)),
            ]);
        }

        $status = "Kiosk lockdown bundle applied. Presets: ".count($appliedKeys).", new policies: {$createdPolicies}, new versions: {$createdVersions}, new assignments: {$createdAssignments}.";
        if ($queueNow) {
            $status .= " Queued {$queuedJobs} apply job(s).";
        }
        if ($missingKeys !== []) {
            $status .= ' Missing presets: '.implode(', ', $missingKeys).'.';
        }

        return back()->with('status', $status);
    }

    public function addGroupPackageAssignment(Request $request, string $groupId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'package_version_id' => ['required', 'uuid', 'exists:package_versions,id'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'stagger_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'expires_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'public_base_url' => ['nullable', 'url'],
        ], [], [
            'package_version_id' => trans('validation.labels.package_version'),
            'priority' => trans('validation.labels.priority'),
            'stagger_seconds' => trans('validation.labels.stagger_between_pcs'),
            'expires_hours' => trans('validation.labels.link_valid_hours'),
            'public_base_url' => trans('validation.labels.server_address'),
        ]);

        $group = DeviceGroup::query()->findOrFail($groupId);
        $version = PackageVersion::query()->findOrFail((string) $data['package_version_id']);
        $existingAssignment = DmsJob::query()
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'])
            ->get(['id', 'payload'])
            ->first(function (DmsJob $job) use ($version) {
                $payload = is_array($job->payload) ? $job->payload : [];
                return (string) ($payload['package_version_id'] ?? '') === $version->id;
            });
        if ($existingAssignment) {
            return back()->with('status', 'Package assignment already exists.');
        }
        $package = PackageModel::query()->findOrFail($version->package_id);
        $installArgs = is_array($version->install_args) ? $version->install_args : [];
        $detection = app(PackageDeliveryService::class)->normalizeDetectionRule(is_array($version->detection_rules) ? $version->detection_rules : []);
        $priority = (int) ($data['priority'] ?? 100);
        $staggerSeconds = (int) ($data['stagger_seconds'] ?? 0);

        $payload = [
            'package_id' => $package->id,
            'package_version_id' => $version->id,
        ];
        if ($detection !== null) {
            $payload['detection'] = $detection;
        }

        $jobType = '';
        if ($package->package_type === 'winget') {
            $wingetId = (string) ($installArgs['winget_id'] ?? $package->slug);
            if ($wingetId === '') {
                return back()->withErrors(['group_package' => 'Winget package requires install_args_json {"winget_id":"..."} or a valid package slug.'])->withInput();
            }
            $jobType = 'install_package';
            $payload['winget_id'] = $wingetId;
            $payload += \App\Services\Packages\PackagePayloadBuilder::wingetOptions(is_array($installArgs ?? null) ? $installArgs : []);
        } elseif ($package->package_type === 'config_file') {
            $file = PackageFile::query()->where('package_version_id', $version->id)->first();
            if (! $file) {
                return back()->withErrors(['group_package' => 'Config file package requires an artifact or source URI with SHA256.'])->withInput();
            }

            $requestPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
            $publicBaseUrl = rtrim((string) ($data['public_base_url'] ?? $requestPublicBase), '/');
            if (app(PackageDeliveryService::class)->isLocalOnlyHost($publicBaseUrl)) {
                return back()->withErrors([
                    'group_package' => 'Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
                ])->withInput();
            }

            $downloadUrl = app(PackageDeliveryService::class)->resolvePackageArtifactDownloadUrl(
                $request,
                $file,
                (int) ($data['expires_hours'] ?? 24),
                $publicBaseUrl
            );
            $configuredTargetPath = trim((string) ($installArgs['config_target_path'] ?? ''));
            if ($configuredTargetPath === '') {
                return back()->withErrors(['group_package' => 'Config file package requires install_args_json {"config_target_path":"C:\\\\path\\\\config.json"}'])->withInput();
            }
            $targetPath = app(PackageDeliveryService::class)->resolveConfigDeployTargetPath($configuredTargetPath, (string) $file->file_name);

            $jobType = 'install_exe';
            $payload['path'] = 'powershell.exe';
            $payload['silent_args'] = app(PackageDeliveryService::class)->buildConfigFilePushPowerShellArgs(
                $downloadUrl,
                strtolower((string) $file->sha256),
                $targetPath,
                (bool) ($installArgs['backup_existing'] ?? true),
                isset($installArgs['restart_service']) ? trim((string) $installArgs['restart_service']) : null
            );
            $payload['file_name'] = $file->file_name;
            $payload = app(\App\Services\Packages\PackageIntegrity::class)->apply($payload, $file);
            $payload['config_target_path'] = $targetPath;
        } elseif ($package->package_type === 'archive_bundle') {
            $file = PackageFile::query()->where('package_version_id', $version->id)->first();
            if (! $file) {
                return back()->withErrors(['group_package' => 'Archive bundle package requires an artifact or source URI with SHA256.'])->withInput();
            }

            $requestPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
            $publicBaseUrl = rtrim((string) ($data['public_base_url'] ?? $requestPublicBase), '/');
            if (app(PackageDeliveryService::class)->isLocalOnlyHost($publicBaseUrl)) {
                return back()->withErrors([
                    'group_package' => 'Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
                ])->withInput();
            }

            $downloadUrl = app(PackageDeliveryService::class)->resolvePackageArtifactDownloadUrl(
                $request,
                $file,
                (int) ($data['expires_hours'] ?? 24),
                $publicBaseUrl
            );
            $extractTo = trim((string) (
                $installArgs['extract_to']
                ?? $installArgs['target_dir']
                ?? $installArgs['install_dir']
                ?? ''
            ));
            if ($extractTo === '') {
                return back()->withErrors(['group_package' => 'Archive bundle deploy requires install_args_json {"extract_to":"C:\\\\path\\\\folder"}'])->withInput();
            }
            $extension = strtolower(pathinfo((string) $file->file_name, PATHINFO_EXTENSION));
            if ($extension !== 'zip') {
                return back()->withErrors(['group_package' => 'Archive bundle currently supports .zip artifacts only.'])->withInput();
            }

            $jobType = 'install_archive';
            $payload['download_url'] = $downloadUrl;
            $payload = app(\App\Services\Packages\PackageIntegrity::class)->apply($payload, $file);
            $payload['file_name'] = (string) $file->file_name;
            $payload['extract_to'] = $extractTo;
            $payload['clean_target'] = (bool) ($installArgs['clean_target'] ?? false);
            $payload['strip_top_level'] = (bool) ($installArgs['strip_top_level'] ?? false);
            if (! empty($installArgs['post_install_command'])) {
                $payload['post_install_command'] = (string) $installArgs['post_install_command'];
            }
            if (array_key_exists('keep_artifact', $installArgs)) {
                $payload['keep_artifact'] = (bool) $installArgs['keep_artifact'];
            }
        } else {
            $file = PackageFile::query()->where('package_version_id', $version->id)->first();
            if (! $file) {
                return back()->withErrors(['group_package' => 'No package artifact found for this version. Upload a file or configure source URI first.'])->withInput();
            }

            $requestPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
            $publicBaseUrl = rtrim((string) ($data['public_base_url'] ?? $requestPublicBase), '/');
            if (app(PackageDeliveryService::class)->isLocalOnlyHost($publicBaseUrl)) {
                return back()->withErrors([
                    'group_package' => 'Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
                ])->withInput();
            }

            $downloadUrl = app(PackageDeliveryService::class)->resolvePackageArtifactDownloadUrl(
                $request,
                $file,
                (int) ($data['expires_hours'] ?? 24),
                $publicBaseUrl
            );
            $extension = strtolower(pathinfo($file->file_name, PATHINFO_EXTENSION));
            if (! in_array($extension, ['msi', 'exe'], true) && in_array((string) $package->package_type, ['msi', 'exe'], true) && $extension === '') {
                // Extensionless artifact (e.g. "download"): fall back to the package type.
                $extension = (string) $package->package_type;
                $file->file_name = $file->file_name.'.'.$extension;
            }
            if ($extension === 'msi') {
                $jobType = 'install_msi';
                $payload['msi_args'] = (string) ($installArgs['msi_args'] ?? '/qn /norestart');
            } elseif ($extension === 'exe') {
                $jobType = 'install_exe';
                $payload['silent_args'] = (string) ($installArgs['silent_args'] ?? '/S');
            } else {
                return back()->withErrors([
                    'group_package' => 'Only .msi and .exe artifacts are supported for group package deploy.',
                ])->withInput();
            }

            $payload['download_url'] = $downloadUrl;
            $payload = app(\App\Services\Packages\PackageIntegrity::class)->apply($payload, $file);
            $payload['file_name'] = $file->file_name;
        }

        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => $jobType,
            'status' => 'queued',
            'priority' => $priority,
            'payload' => $payload,
            'target_type' => 'group',
            'target_id' => $group->id,
            'created_by' => $request->user()?->id,
        ]);

        $deviceIds = \DB::table('device_group_memberships')
            ->where('device_group_id', $group->id)
            ->pluck('device_id');

        $createdRuns = 0;
        $index = 0;
        foreach ($deviceIds as $deviceId) {
            JobRun::query()->create([
                'id' => (string) Str::uuid(),
                'job_id' => $job->id,
                'device_id' => $deviceId,
                'status' => 'pending',
                'next_retry_at' => $staggerSeconds > 0 ? now()->addSeconds($index * $staggerSeconds) : null,
            ]);
            $createdRuns++;
            $index++;
        }

        $auditLogger->log('group.package_assignment.add.web', 'job', $job->id, null, [
            'group_id' => $group->id,
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'job_type' => $jobType,
            'created_runs' => $createdRuns,
        ], $request->user()?->id);

        return back()->with('status', "Package assigned to group and deployment queued. Runs: {$createdRuns}.");
    }

    public function removeGroupPackageAssignment(Request $request, string $groupId, string $jobId, AuditLogger $auditLogger): RedirectResponse
    {
        $group = DeviceGroup::query()->findOrFail($groupId);
        $job = DmsJob::query()
            ->where('id', $jobId)
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'])
            ->first();

        if (! $job) {
            return back()->withErrors(['group_package' => 'Group package assignment not found.']);
        }

        $payload = is_array($job->payload) ? $job->payload : [];
        $packageVersionId = (string) ($payload['package_version_id'] ?? '');
        if ($packageVersionId === '') {
            return back()->withErrors(['group_package' => 'Assignment payload missing package_version_id.']);
        }

        $version = PackageVersion::query()->find($packageVersionId);
        if (! $version) {
            return back()->withErrors(['group_package' => 'Package version not found for this assignment.']);
        }
        $package = PackageModel::query()->find($version->package_id);
        if (! $package) {
            return back()->withErrors(['group_package' => 'Package not found for this assignment.']);
        }

        $deviceIds = \DB::table('device_group_memberships')
            ->where('device_group_id', $group->id)
            ->pluck('device_id')
            ->values()
            ->all();

        $queuedUninstalls = 0;
        $uninstallErrors = [];
        foreach ($deviceIds as $deviceId) {
            $result = app(PackageUninstallService::class)->queueUninstallForDeviceAndVersion((string) $deviceId, $version, $package, $request->user()?->id, 100);
            if ((bool) ($result['queued'] ?? false)) {
                $queuedUninstalls++;
                continue;
            }
            $uninstallErrors[] = (string) ($result['error'] ?? 'unknown');
        }

        $before = $job->toArray();
        // Every group job of this package version goes (a re-run made another one): the PCs are uninstalled once, above.
        $sameVersionJobIds = DmsJob::query()
            ->where('target_type', 'group')
            ->where('target_id', $group->id)
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'])
            ->get(['id', 'payload'])
            ->filter(fn (DmsJob $j) => (string) ((is_array($j->payload) ? $j->payload : [])['package_version_id'] ?? '') === $packageVersionId)
            ->pluck('id')
            ->push($job->id)
            ->unique()
            ->values()
            ->all();
        \DB::transaction(function () use ($sameVersionJobIds) {
            JobRun::query()->whereIn('job_id', $sameVersionJobIds)->delete();
            DmsJob::query()->whereIn('id', $sameVersionJobIds)->delete();
        });

        $auditLogger->log('group.package_assignment.remove.web', 'job', $jobId, $before, [
            'group_id' => $group->id,
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'member_count' => count($deviceIds),
            'queued_uninstall_jobs' => $queuedUninstalls,
            'uninstall_errors' => $uninstallErrors,
        ], $request->user()?->id);

        if ($uninstallErrors !== []) {
            return back()->withErrors([
                'group_package' => "Package assignment removed. Uninstall queued: {$queuedUninstalls}. Some devices could not queue uninstall: ".implode('; ', array_unique($uninstallErrors)),
            ]);
        }

        return back()->with('status', "Package removed from group. Queued {$queuedUninstalls} uninstall job(s) to current group devices.");
    }

    private function queueGroupPackageUninstallsForDevice(string $groupId, string $deviceId, ?int $createdBy): int
    {
        return app(\App\Services\Groups\DeviceGroupMembership::class)->queuePackageUninstalls($groupId, $deviceId, $createdBy);
    }

    private function kioskLockdownPresetMatrix(): array
    {
        return [
            'app_controls' => [
                'label' => 'App Controls (AppLocker path + Store restrictions)',
                'toggle' => 'include_app_controls',
                'preset_keys' => ['kiosk_applocker_service_enforced', 'lab_disable_store', 'lab_disable_consumer_features'],
            ],
            'usb_lock' => [
                'label' => 'USB storage restrictions',
                'toggle' => 'include_usb_lock',
                'preset_keys' => ['block_usb_storage'],
            ],
            'local_admin' => [
                'label' => 'Local admin rights restriction',
                'toggle' => 'include_local_admin_restriction',
                'preset_keys' => ['lab_local_admin_restriction'],
            ],
            'shell_lock' => [
                'label' => 'Shell lock (Explorer-only shell)',
                'toggle' => 'include_shell_lock',
                'preset_keys' => ['kiosk_shell_explorer_only'],
            ],
            'taskmgr_lock' => [
                'label' => 'Disable Task Manager',
                'toggle' => 'include_taskmgr_lock',
                'preset_keys' => ['lab_exam_mode_taskmgr_off'],
            ],
            'control_panel_lock' => [
                'label' => 'Disable Control Panel',
                'toggle' => 'include_control_panel_lock',
                'preset_keys' => ['disable_control_panel'],
            ],
        ];
    }

    private function ensureCatalogPresetPolicyVersion(array $catalogItem, ?int $createdBy): array
    {
        $name = trim((string) ($catalogItem['name'] ?? ''));
        $slug = trim((string) ($catalogItem['slug'] ?? ''));
        $category = trim((string) ($catalogItem['category'] ?? 'general'));
        $ruleType = trim((string) ($catalogItem['rule_type'] ?? ''));
        $ruleConfig = is_array($catalogItem['rule_json'] ?? null) ? $catalogItem['rule_json'] : [];
        $removeRules = is_array($catalogItem['remove_rules'] ?? null) ? $catalogItem['remove_rules'] : [];

        if ($slug === '' || $ruleType === '') {
            return ['version' => null, 'policy_created' => false, 'version_created' => false];
        }

        $validationError = app(PolicyRuleValidator::class)->validateRuleConfig($ruleType, $ruleConfig);
        if ($validationError !== null) {
            return ['version' => null, 'policy_created' => false, 'version_created' => false, 'error' => $validationError];
        }

        // A preset whose command text is not exactly the shipped text (an edited or custom preset) is privileged: only people with
        // policies.privileged_execute may turn it into a version, and it still needs a password-confirmed approval before it is sent.
        $privileged = app(PrivilegedExecutionService::class);
        $presetRules = [['type' => $ruleType, 'config' => $ruleConfig, 'enforce' => true]];
        $privileged->assertMayAuthor(auth()->user(), $presetRules, $removeRules);

        $policyCreated = false;
        $policy = Policy::query()->where('slug', $slug)->first();
        if (! $policy) {
            $policy = Policy::query()->create([
                'id' => (string) Str::uuid(),
                'name' => $name !== '' ? $name : Str::headline(str_replace('-', ' ', $slug)),
                'slug' => $slug,
                'category' => $category !== '' ? $category : 'general',
                'status' => 'active',
            ]);
            $policyCreated = true;
        }

        $existingVersion = PolicyVersion::query()
            ->where('policy_id', $policy->id)
            ->orderByDesc('version_number')
            ->get()
            ->first(function (PolicyVersion $version) use ($ruleType, $ruleConfig) {
                $rule = PolicyRule::query()
                    ->where('policy_version_id', $version->id)
                    ->orderBy('order_index')
                    ->first();
                if (! $rule) {
                    return false;
                }
                if (strcasecmp((string) $rule->rule_type, $ruleType) !== 0) {
                    return false;
                }
                $current = $this->normalizeConfigForComparison(is_array($rule->rule_config) ? $rule->rule_config : []);
                $expected = $this->normalizeConfigForComparison($ruleConfig);
                return $current === $expected;
            });

        if ($existingVersion) {
            if ($removeRules !== []) {
                app(PolicyRemovalRuleBuilder::class)->upsertPolicyRemovalProfile($existingVersion->id, $ruleType, $ruleConfig, $createdBy, $removeRules);
            }
            return ['version' => $existingVersion, 'policy_created' => $policyCreated, 'version_created' => false];
        }

        $nextVersionNumber = (int) (PolicyVersion::query()->where('policy_id', $policy->id)->max('version_number') ?? 0) + 1;
        $version = PolicyVersion::query()->create([
            'id' => (string) Str::uuid(),
            'policy_id' => $policy->id,
            'version_number' => $nextVersionNumber,
            'status' => 'active',
            'created_by' => $createdBy,
            'published_at' => now(),
        ]);

        PolicyRule::query()->create([
            'id' => (string) Str::uuid(),
            'policy_version_id' => $version->id,
            'order_index' => 0,
            'rule_type' => $ruleType,
            'rule_config' => $ruleConfig,
            'enforce' => true,
        ]);
        app(PolicyRemovalRuleBuilder::class)->upsertPolicyRemovalProfile($version->id, $ruleType, $ruleConfig, $createdBy, $removeRules);
        $analysis = $privileged->noteEdited($version, $createdBy);
        if ($analysis['class'] === PolicyCommandClassifier::PRIVILEGED) {
            $privileged->requestApproval($version, auth()->user(), 'Opened automatically when the catalog preset was turned into a version.');
        }

        return ['version' => $version, 'policy_created' => $policyCreated, 'version_created' => true];
    }

    private function normalizeConfigForComparison(mixed $value): mixed
    {
        if (is_array($value)) {
            $isList = array_is_list($value);
            if ($isList) {
                return array_map(fn ($item) => $this->normalizeConfigForComparison($item), $value);
            }

            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[(string) $key] = $this->normalizeConfigForComparison($item);
            }
            ksort($normalized);
            return $normalized;
        }

        if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
            return $value;
        }

        return (string) $value;
    }

    /**
     * Run counts per group package job, from the newest run per PC. A "Re-run" on a PC page makes a new job aimed at that PC
     * with the same package version: its run replaces the PC's older run of the group job (otherwise a re-run that installed
     * the package left the group row "failed"; seen on the TESTPC lab).
     *
     * @param  \Illuminate\Support\Collection<int,DmsJob>  $groupJobs
     * @return \Illuminate\Support\Collection<string,array{pending:int,running:int,acked:int,success:int,failed:int}>
     */
    private function packageRunSummaries(\Illuminate\Support\Collection $groupJobs): \Illuminate\Support\Collection
    {
        $versionOf = fn (DmsJob $j): string => (string) ((is_array($j->payload) ? $j->payload : [])['package_version_id'] ?? '');
        $runs = JobRun::query()->whereIn('job_id', $groupJobs->pluck('id'))->get(['job_id', 'device_id', 'status', 'updated_at'])->groupBy('job_id');
        $deviceIds = $runs->flatten(1)->pluck('device_id')->unique()->values()->all();
        $reruns = collect();
        if ($deviceIds !== []) {
            $rerunJobs = DmsJob::query()->whereIn('job_type', $groupJobs->pluck('job_type')->unique()->all())->where('target_type', 'device')
                ->whereIn('target_id', $deviceIds)->get(['id', 'payload']);
            $versionByJob = $rerunJobs->mapWithKeys(fn (DmsJob $j) => [(string) $j->id => $versionOf($j)]);
            $reruns = $rerunJobs->isEmpty() ? collect() : JobRun::query()->whereIn('job_id', $rerunJobs->pluck('id'))->get(['job_id', 'device_id', 'status', 'updated_at'])
                ->map(fn (JobRun $r) => tap($r, fn ($r) => $r->setAttribute('version_id', $versionByJob[(string) $r->job_id] ?? '')));
        }

        return $groupJobs->mapWithKeys(function (DmsJob $job) use ($runs, $reruns, $versionOf, $groupJobs) {
            $version = $versionOf($job);
            $own = $version === ''
                ? $runs->get($job->id, collect())
                : $groupJobs->filter(fn (DmsJob $j) => $versionOf($j) === $version)->flatMap(fn (DmsJob $j) => $runs->get($j->id, collect()));
            $mine = $version === '' ? collect() : $reruns->filter(fn (JobRun $r) => $r->getAttribute('version_id') === $version && $own->contains('device_id', $r->device_id));
            $newest = $own->concat($mine)->sortByDesc(fn (JobRun $r) => (string) $r->updated_at)->unique('device_id');
            $count = fn (string $status): int => $newest->filter(fn (JobRun $r) => strtolower((string) $r->status) === $status)->count();

            return [(string) $job->id => ['pending' => $count('pending'), 'running' => $count('running'), 'acked' => $count('acked'), 'success' => $count('success'), 'failed' => $count('failed')]];
        });
    }

    private function backfillGroupAssignmentsForDevice(string $groupId, string $deviceId, ?int $createdBy): array
    {
        return app(\App\Services\Groups\DeviceGroupMembership::class)->backfill($groupId, $deviceId, $createdBy);
    }
}

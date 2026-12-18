<?php

namespace App\Http\Controllers\Web\Devices;

use App\Http\Controllers\Controller;
use App\Models\AgentRelease;
use App\Models\AuditLog;
use App\Models\ComplianceResult;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\EnrollmentToken;
use App\Models\JobEvent;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Policy;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Devices\AgentUninstallAuthorization;
use App\Services\Packages\PackageUninstallService;
use App\Services\Policies\PolicyDispatchService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DeviceController extends Controller
{
    use ReadsControlPlaneSettings;

    public function devices(Request $request): View|RedirectResponse
    {
        $search = trim((string) $request->query('q', ''));

        $devicesQuery = Device::query();
        if ($search !== '') {
            $devicesQuery->where(function ($query) use ($search) {
                $like = '%'.$search.'%';
                $query->where('hostname', 'like', $like)
                    ->orWhere('id', 'like', $like)
                    ->orWhere('meshcentral_device_id', 'like', $like)
                    ->orWhere('os_name', 'like', $like)
                    ->orWhere('os_version', 'like', $like);
            });
        }

        // Per status, how many devices match the search (whatever the status filter): what each status chip would list.
        $cutoffNow = now()->subMinutes(Device::onlineWindowMinutes());
        $countBase = (clone $devicesQuery)->reorder();
        $statusTotals = [
            'pending' => (clone $countBase)->where('status', 'pending')->count(),
            'quarantined' => (clone $countBase)->where('status', 'quarantined')->count(),
            'online' => (clone $countBase)->whereNotIn('status', ['pending', 'quarantined'])->where('last_seen_at', '>', $cutoffNow)->count(),
        ];
        $statusTotals['all'] = (clone $countBase)->count();
        $statusTotals['offline'] = max(0, $statusTotals['all'] - $statusTotals['pending'] - $statusTotals['quarantined'] - $statusTotals['online']);

        // Status filter: "online"/"offline" use the same check-in window as the status shown on each card.
        $status = (string) $request->query('status', '');
        if (! in_array($status, ['online', 'offline', 'pending', 'quarantined'], true)) {
            $status = '';
        }
        if ($status === 'pending' || $status === 'quarantined') {
            $devicesQuery->where('status', $status);
        } elseif ($status !== '') {
            $cutoff = now()->subMinutes(Device::onlineWindowMinutes());
            $devicesQuery->whereNotIn('status', ['pending', 'quarantined']);
            if ($status === 'online') {
                $devicesQuery->where('last_seen_at', '>', $cutoff);
            } else {
                $devicesQuery->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<=', $cutoff));
            }
        }

        $sort = (string) $request->query('sort', '');
        if (! in_array($sort, ['hostname', 'last_seen'], true)) {
            $sort = '';
        }
        $dir = strtolower((string) $request->query('dir', '')) === 'asc' ? 'asc' : 'desc';
        if ($sort === 'hostname' && ! $request->filled('dir')) {
            $dir = 'asc';
        }
        if ($sort === 'hostname') {
            $devicesQuery->orderBy('hostname', $dir);
        } elseif ($sort === 'last_seen') {
            $devicesQuery->orderBy('last_seen_at', $dir);
        } else {
            $devicesQuery->latest('updated_at');
        }

        // A page past the end (an old bookmark, a hand-typed number) goes to the last page instead of showing an empty list that
        // reads like a fleet without devices.
        $matching = (clone $devicesQuery)->reorder()->count();
        $lastPage = max(1, (int) ceil($matching / 20));
        if ($matching > 0 && (int) $request->query('page', 1) > $lastPage) {
            return redirect()->route('admin.devices', array_merge($request->query(), ['page' => $lastPage]));
        }

        $page = $devicesQuery
                ->addSelect([
                    'failed_runs' => JobRun::query()
                        ->selectRaw('count(*)')
                        ->whereColumn('device_id', 'devices.id')
                        ->where('status', 'failed'),
                    'pending_retries' => JobRun::query()
                        ->selectRaw('count(*)')
                        ->whereColumn('device_id', 'devices.id')
                        ->where('status', 'pending')
                        ->whereNotNull('next_retry_at'),
                ])
                ->paginate(20)
                ->withQueryString();

        return view('admin.devices', [
            'statusFilter' => $status,
            'sortKey' => $sort,
            'sortDir' => $dir,
            'devices' => $page,
            // The group names of the devices on this page (one bounded query), for the Modern view's cards.
            'deviceGroupNames' => $this->groupNamesFor($page->getCollection()->pluck('id')->all()),
            'searchQuery' => $search,
            // The tile shows the whole fleet, not the size of the current search or filter.
            'fleetTotal' => Device::query()->count(),
            'statusTotals' => $statusTotals,
        ]);
    }

    /**
     * Group names per device id for a handful of devices (a page of the list, or one device page): [deviceId => [[id, name], ...]].
     *
     * @param  array<int,string>  $deviceIds
     * @return array<string,array<int,array{id:string,name:string}>>
     */
    private function groupNamesFor(array $deviceIds): array
    {
        if ($deviceIds === []) {
            return [];
        }
        $out = [];
        $rows = \DB::table('device_group_memberships as m')
            ->join('device_groups as g', 'g.id', '=', 'm.device_group_id')
            ->whereIn('m.device_id', $deviceIds)
            ->orderBy('g.name')
            ->get(['m.device_id', 'g.id', 'g.name']);
        foreach ($rows as $row) {
            $out[(string) $row->device_id][] = ['id' => (string) $row->id, 'name' => (string) $row->name];
        }

        return $out;
    }

    public function enrollDevices(): View
    {
        $defaultPublicBase = rtrim(request()->getSchemeAndHttpHost().request()->getBaseUrl(), '/');
        $defaultApiBase = $defaultPublicBase.'/api/v1';
        // Arriving from Network > Unknown devices ("How to enroll"): show which device the operator picked. Display only, validated.
        $ip = (string) request()->query('ip', '');
        $mac = strtoupper((string) request()->query('mac', ''));
        $fromNetwork = filter_var($ip, FILTER_VALIDATE_IP) !== false
            ? ['ip' => $ip, 'mac' => preg_match('/^([0-9A-F]{2}[-:]){5}[0-9A-F]{2}$/', $mac) === 1 ? $mac : null]
            : null;

        return view('admin.enroll-devices', [
            'fromNetwork' => $fromNetwork,
            'recent_tokens' => EnrollmentToken::query()
                ->latest('created_at')
                ->limit(5)
                ->get(['id', 'expires_at', 'created_at', 'used_by_device_id', 'created_by']),
            'releases' => AgentRelease::query()->latest('created_at')->get(),
            'activeRelease' => AgentRelease::query()->where('is_active', true)->first(),
            'generated' => session('agent_generated'),
            'connectivity' => session('agent_connectivity'),
            'defaultApiBase' => $defaultApiBase,
            'defaultPublicBase' => $defaultPublicBase,
        ]);
    }

    public function deviceDetail(string $deviceId): View
    {
        $device = Device::query()->findOrFail($deviceId);
        $groupIds = \DB::table('device_group_memberships')
            ->where('device_id', $device->id)
            ->pluck('device_group_id')
            ->all();

        $effectivePolicyAssignments = \DB::table('policy_assignments as a')
            ->join('policy_versions as pv', 'pv.id', '=', 'a.policy_version_id')
            ->join('policies as p', 'p.id', '=', 'pv.policy_id')
            ->where(function ($query) use ($device, $groupIds) {
                $query->where(function ($deviceQuery) use ($device) {
                    $deviceQuery->where('a.target_type', 'device')->where('a.target_id', $device->id);
                });
                if ($groupIds !== []) {
                    $query->orWhere(function ($groupQuery) use ($groupIds) {
                        $groupQuery->where('a.target_type', 'group')->whereIn('a.target_id', $groupIds);
                    });
                }
            })
            ->select([
                'a.id as assignment_id',
                'a.target_type',
                'a.target_id',
                'a.updated_at as assignment_updated_at',
                'pv.id as policy_version_id',
                'pv.version_number',
                'pv.status as policy_version_status',
                'p.id as policy_id',
                'p.name as policy_name',
                'p.slug as policy_slug',
            ])
            ->orderByDesc('a.updated_at')
            ->get();

        $recentRuns = JobRun::query()
            ->where('device_id', $device->id)
            ->latest('updated_at')
            ->limit(600)
            ->get();
        $relatedJobs = DmsJob::query()
            ->whereIn('id', $recentRuns->pluck('job_id')->unique()->values())
            ->get()
            ->keyBy('id');

        $policyRunByVersion = [];
        $packageRunByVersion = [];
        foreach ($recentRuns as $run) {
            $job = $relatedJobs->get($run->job_id);
            if (! $job) {
                continue;
            }
            $payload = is_array($job->payload) ? $job->payload : [];

            if ($job->job_type === 'apply_policy') {
                $policyVersionId = (string) ($payload['policy_version_id'] ?? '');
                if ($policyVersionId !== '' && ! array_key_exists($policyVersionId, $policyRunByVersion)) {
                    $policyRunByVersion[$policyVersionId] = $run;
                }
                continue;
            }

            if (! in_array($job->job_type, ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive', 'uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'], true)) {
                continue;
            }
            $packageVersionId = (string) ($payload['package_version_id'] ?? '');
            // The id is looked up in a uuid column below: a payload value that is not a uuid (a winget id, a typo) made PostgreSQL fail with 22P02 and the whole page with a 500.
            if ($packageVersionId !== '' && \Illuminate\Support\Str::isUuid($packageVersionId) && ! array_key_exists($packageVersionId, $packageRunByVersion)) {
                $packageRunByVersion[$packageVersionId] = (object) [
                    'run' => $run,
                    'job' => $job,
                ];
            }
        }

        $effectivePolicies = $effectivePolicyAssignments
            ->unique('policy_version_id')
            ->values()
            ->map(function ($assignment) use ($policyRunByVersion) {
                $run = $policyRunByVersion[$assignment->policy_version_id] ?? null;
                return (object) [
                    'assignment_id' => $assignment->assignment_id,
                    'policy_name' => $assignment->policy_name,
                    'policy_slug' => $assignment->policy_slug,
                    'policy_version_id' => $assignment->policy_version_id,
                    'version_number' => $assignment->version_number,
                    'assignment_source' => $assignment->target_type,
                    'policy_version_status' => $assignment->policy_version_status,
                    'last_run_status' => $run?->status ?? 'assigned',
                    'last_run_error' => $run?->last_error ?? null,
                    'last_run_id' => $run?->id,
                    'last_run_at' => $run?->updated_at,
                ];
            });
        $tags = is_array($device->tags) ? $device->tags : [];
        $runtimeDiagnostics = $this->normalizeRuntimeDiagnostics(
            is_array($tags['runtime_diagnostics'] ?? null) ? $tags['runtime_diagnostics'] : null
        );

        $packageVersions = PackageVersion::query()
            ->whereIn('id', array_keys($packageRunByVersion))
            ->get(['id', 'package_id', 'version', 'channel'])
            ->keyBy('id');
        $packages = PackageModel::query()
            ->whereIn('id', $packageVersions->pluck('package_id')->unique()->values())
            ->get(['id', 'name', 'slug', 'package_type'])
            ->keyBy('id');

        $devicePackages = collect($packageRunByVersion)->map(function ($item, $packageVersionId) use ($packageVersions, $packages) {
            $version = $packageVersions->get($packageVersionId);
            $package = $version ? $packages->get($version->package_id) : null;
            $resultPayload = is_array($item->run->result_payload) ? $item->run->result_payload : [];
            $alreadyInstalled = (bool) ($resultPayload['already_installed'] ?? false);

            return (object) [
                'package_id' => $package?->id,
                'package_version_id' => $version?->id,
                'package_name' => $package?->name ?? 'Unknown package',
                'package_slug' => $package?->slug ?? '-',
                'package_type' => $package?->package_type ?? '-',
                'version' => $version?->version ?? '-',
                'channel' => $version?->channel ?? '-',
                'job_type' => $item->job->job_type,
                'status' => $item->run->status,
                'already_installed' => $alreadyInstalled,
                'last_error' => $item->run->last_error,
                'run_id' => $item->run->id,
                'updated_at' => $item->run->updated_at,
            ];
        })
            ->filter(function ($row) {
                $isUninstall = in_array((string) ($row->job_type ?? ''), ['uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'], true);
                $isSuccess = strtolower((string) ($row->status ?? '')) === 'success';
                // If uninstall succeeded, package is no longer on this device.
                return ! ($isUninstall && $isSuccess);
            })
            ->sortByDesc(fn ($row) => $row->updated_at)
            ->values();

        return view('admin.device-detail', [
            'device' => $device,
            'job_runs' => JobRun::query()
                ->where('device_id', $device->id)
                ->latest('updated_at')
                ->limit(50)
                ->get(),
            'compliance' => ComplianceResult::query()
                ->where('device_id', $device->id)
                ->latest('checked_at')
                ->limit(50)
                ->get(),
            'audit' => AuditLog::query()
                ->where('actor_device_id', $device->id)
                ->orWhere(fn ($query) => $query->where('entity_type', 'device')->where('entity_id', $device->id))
                ->latest('id')
                ->limit(80)
                ->get(),
            'assigned_policy_versions' => \DB::table('policy_assignments')
                ->where(function ($query) use ($device) {
                    $query->where('target_type', 'device')->where('target_id', $device->id);
                })
                ->latest('updated_at')
                ->limit(20)
                ->get(),
            'effective_policies' => $effectivePolicies,
            'device_packages' => $devicePackages,
            'protection_card' => $this->workstationProtectionCard($device),
            'device_groups' => $this->groupNamesFor([$device->id])[(string) $device->id] ?? [],
        ]);
    }

    /**
     * Compact Workstation Protection summary for the device page: the same effective status the protection pages show
     * (offline computed, never derived from the legacy uwf policy), or null for users without protection.view.
     *
     * @return array<string,mixed>|null
     */
    private function workstationProtectionCard(Device $device): ?array
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->hasPermission('protection.view')) {
            return null;
        }

        $row = app(\App\Services\Protection\Queries\ProtectionDeviceQuery::class)->builder()->where('devices.id', $device->id)->first();
        if ($row === null) {
            return null;
        }

        $card = \App\Services\Protection\ProtectionPresenter::deviceRow($row->getAttributes());
        $pending = \App\Models\DeviceProtectionState::query()->where('device_id', $device->id)->value('pending');
        $card['pending'] = is_array($pending) ? $pending : null;

        return $card;
    }

    public function removeDevicePolicyAssignment(Request $request, string $deviceId, string $assignmentId, AuditLogger $auditLogger): RedirectResponse
    {
        try {
            $device = Device::query()->findOrFail($deviceId);
            $assignment = \DB::table('policy_assignments')
                ->where('id', $assignmentId)
                ->where('target_type', 'device')
                ->where('target_id', $device->id)
                ->first();

            if (! $assignment) {
                return back()->withErrors(['device_policy' => 'Policy assignment not found for this device.']);
            }

            $removedPolicyVersionId = (string) ($assignment->policy_version_id ?? '');
            \DB::table('policy_assignments')->where('id', $assignmentId)->delete();
            $cleanupQueued = $removedPolicyVersionId !== ''
                ? app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($device->id, $removedPolicyVersionId, $request->user()?->id)
                : 0;
            $queued = app(PolicyDispatchService::class)->queuePolicyReconcileForDevice($device->id, $request->user()?->id);

            $auditLogger->log('device.policy_assignment.remove.web', 'policy_assignment', $assignmentId, (array) $assignment, [
                'device_id' => $device->id,
                'queued_policy_remove_jobs' => $cleanupQueued,
                'queued_policy_reconcile_jobs' => $queued,
            ], $request->user()?->id);

            $status = "Policy removed from device. Queued {$queued} reconcile job(s).";
            if ($cleanupQueued > 0) {
                $status .= " Queued {$cleanupQueued} remove policy job(s).";
            }

            return back()->with('status', $status);
        } catch (\Throwable $e) {
            report($e);
            return back()->withErrors([
                'device_policy' => 'Failed to remove policy assignment. Check logs for details.',
            ]);
        }
    }

    public function deviceDetailLive(string $deviceId): JsonResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $onlineWindowMinutes = max(1, (int) ($this->settingInt('jobs.online_window_minutes', 2)));
        $rawStatus = strtolower((string) ($device->status ?? 'offline'));
        $currentStatus = $rawStatus;
        if (! in_array($rawStatus, ['pending', 'quarantined'], true)) {
            $isFresh = $device->last_seen_at !== null
                && $device->last_seen_at->gt(now()->subMinutes($onlineWindowMinutes));
            $currentStatus = $isFresh ? 'online' : 'offline';
        }

        $jobRuns = JobRun::query()
            ->where('device_id', $device->id)
            ->latest('updated_at')
            ->limit(20)
            ->get();

        $tags = is_array($device->tags) ? $device->tags : [];
        $runtimeDiagnostics = $this->normalizeRuntimeDiagnostics(
            is_array($tags['runtime_diagnostics'] ?? null) ? $tags['runtime_diagnostics'] : null
        );

        return response()->json([
            'device' => [
                'id' => $device->id,
                'hostname' => $device->hostname,
                'status' => $currentStatus,
                'raw_status' => $device->status,
                'agent_version' => $device->agent_version,
                'agent_build' => (string) ($tags['agent_build'] ?? 'unknown'),
                'inventory' => is_array($tags['inventory'] ?? null) ? $tags['inventory'] : null,
                'inventory_updated_at' => (string) ($tags['inventory_updated_at'] ?? ''),
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                'last_seen_human' => $device->last_seen_at ? $device->last_seen_at->diffForHumans() : 'never',
            ],
            'job_runs' => $jobRuns->map(function (JobRun $run) {
                $resultPayload = is_array($run->result_payload) ? $run->result_payload : [];
                return [
                    'id' => $run->id,
                    'status' => $run->status,
                    'attempt_count' => (int) ($run->attempt_count ?? 0),
                    'next_retry_at' => $run->next_retry_at?->toDateTimeString(),
                    'next_retry_label' => $run->next_retry_at?->isoFormat('YYYY-MM-DD HH:mm'),
                    'last_error' => (string) ($run->last_error ?? ''),
                    'already_installed' => (bool) ($resultPayload['already_installed'] ?? false),
                    'updated_at' => $run->updated_at?->toDateTimeString(),
                ];
            })->values(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    private function normalizeRuntimeDiagnostics(?array $runtimeDiagnostics): array
    {
        if (! is_array($runtimeDiagnostics)) {
            return [];
        }

        $normalized = $runtimeDiagnostics;
        $boolKeys = [
            'uwf_feature_enabled',
            'uwf_filter_enabled',
            'uwf_filter_next_enabled',
            'uwf_volume_c_protected',
            'uwf_volume_c_next_protected',
            'signature_bypass_enabled',
            'signature_debug_enabled',
        ];
        foreach ($boolKeys as $key) {
            if (! array_key_exists($key, $normalized)) {
                continue;
            }
            if (! is_bool($normalized[$key])) {
                $normalized[$key] = null;
            }
        }

        $lastError = strtolower(trim((string) ($normalized['uwf_last_check_error'] ?? '')));
        $cfgExit = array_key_exists('uwf_get_config_exit_code', $normalized)
            ? (int) $normalized['uwf_get_config_exit_code']
            : null;
        $volExit = array_key_exists('uwf_volume_c_exit_code', $normalized)
            ? (int) $normalized['uwf_volume_c_exit_code']
            : null;

        $cfgTimedOut = str_contains($lastError, 'cfg: timeout')
            || (($cfgExit !== null && $cfgExit !== 0) && str_contains($lastError, 'timeout'));
        $volTimedOut = str_contains($lastError, 'vol: timeout')
            || (($volExit !== null && $volExit !== 0) && str_contains($lastError, 'timeout'));

        if ($cfgTimedOut) {
            $normalized['uwf_filter_enabled'] = null;
            $normalized['uwf_filter_next_enabled'] = null;
        }

        if ($volTimedOut) {
            $normalized['uwf_volume_c_protected'] = null;
            $normalized['uwf_volume_c_next_protected'] = null;
        }

        return $normalized;
    }

    public function updateDevice(Request $request, string $deviceId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:pending,online,offline,quarantined'],
            'meshcentral_device_id' => ['nullable', 'string', 'max:255'],
        ]);

        $device = Device::query()->findOrFail($deviceId);
        $before = $device->toArray();
        $device->update($data);

        $auditLogger->log('device.update.web', 'device', $device->id, $before, $device->toArray(), $request->user()?->id);

        return back()->with('status', 'Device updated.');
    }

    public function reenrollDevice(Request $request, string $deviceId, AuditLogger $auditLogger): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $before = $device->toArray();

        Device::query()->where('id', $deviceId)->update([
            'status' => 'pending',
            'last_seen_at' => null,
        ]);
        \DB::table('device_identities')->where('device_id', $deviceId)->update([
            'revoked' => true,
            'revoked_at' => now(),
            'updated_at' => now(),
        ]);
        // The device's client certificates (mTLS) must stop working together with its signing identity.
        app(\App\Services\Pki\PkiService::class)->revokeDevice($deviceId, 'Device re-enrolled');

        $rawToken = Str::random(64);
        EnrollmentToken::query()->create([
            'id' => (string) Str::uuid(),
            'token_hash' => hash('sha256', $rawToken),
            'expires_at' => now()->addHours(24),
            'created_by' => $request->user()?->id,
            'used_by_device_id' => null,
        ]);

        $after = Device::query()->findOrFail($deviceId)->toArray();
        $auditLogger->log('device.reenroll.web', 'device', $deviceId, $before, $after, $request->user()?->id);

        return back()->with('status', 'Re-enrollment token generated for '.$device->hostname.': '.$rawToken);
    }

    public function deleteDevice(Request $request, string $deviceId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'admin_password' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        if (! $user || ! Hash::check((string) $data['admin_password'], (string) $user->password)) {
            return back()->withErrors([
                'device_delete' => 'Admin password is incorrect.',
            ]);
        }

        $device = Device::query()->findOrFail($deviceId);
        $before = $device->toArray();

        $payload = [
            'service_name' => 'DMSAgent',
            'install_dir' => 'C:\\Program Files\\DMS Agent',
            'data_dir' => 'C:\\ProgramData\\DMS',
            'delete_device_after_uninstall' => true,
        ] + app(AgentUninstallAuthorization::class)->buildAgentUninstallAuthorizationPayload($user);
        $cleanupPoliciesQueued = 0;
        $cleanupPackagesQueued = 0;
        if ($this->settingBool('devices.delete_cleanup_before_uninstall', false)) {
            $cleanup = $this->queueDeleteCleanupForDevice($device->id, $user->id);
            $cleanupPoliciesQueued = (int) ($cleanup['policy_remove_jobs'] ?? 0);
            $cleanupPackagesQueued = (int) ($cleanup['package_uninstall_jobs'] ?? 0);
            $payload['cleanup_before_uninstall'] = true;
        }

        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'uninstall_agent',
            'status' => 'queued',
            'priority' => 80,
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_by' => $user->id,
        ]);

        JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $job->id,
            'device_id' => $device->id,
            'status' => 'pending',
            'next_retry_at' => null,
        ]);

        $tags = is_array($device->tags) ? $device->tags : [];
        $tags['deletion_requested_at'] = now()->toIso8601String();
        $tags['deletion_requested_by'] = $user->id;
        $device->update([
            'status' => 'quarantined',
            'tags' => $tags,
        ]);

        $after = $device->fresh()?->toArray();
        $auditLogger->log('device.delete.requested.web', 'device', $deviceId, $before, $after, $user->id);
        $auditLogger->log('device.delete.cleanup.web', 'device', $deviceId, null, [
            'cleanup_enabled' => (bool) ($payload['cleanup_before_uninstall'] ?? false),
            'queued_policy_remove_jobs' => $cleanupPoliciesQueued,
            'queued_package_uninstall_jobs' => $cleanupPackagesQueued,
            'agent_uninstall_job_id' => $job->id,
        ], $user->id);

        $status = 'Device deletion requested. Agent uninstall job queued; record will auto-delete after uninstall succeeds on target.';
        if (($payload['cleanup_before_uninstall'] ?? false) === true) {
            $status .= " Queued {$cleanupPoliciesQueued} policy remove job(s) and {$cleanupPackagesQueued} package uninstall job(s) before uninstall.";
        }

        return back()->with('status', $status);
    }

    public function forceDeleteDevice(Request $request, string $deviceId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'admin_password' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        if (! $user || ! Hash::check((string) $data['admin_password'], (string) $user->password)) {
            return back()->withErrors([
                'device_force_delete' => 'Admin password is incorrect.',
            ]);
        }

        $device = Device::query()->findOrFail($deviceId);
        $before = $device->toArray();

        $deletedCounts = $this->purgeDeviceRecordForAdmin($device->id);

        $auditLogger->log('device.force_delete.web', 'device', $deviceId, $before, [
            'deleted' => true,
            'mode' => 'force',
            'counts' => $deletedCounts,
        ], $user->id);

        return back()->with('status', 'Device force-deleted from server data. Related device records were purged immediately.');
    }

    public function createEnrollmentToken(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'expires_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
        ]);

        $rawToken = Str::random(64);
        $token = EnrollmentToken::query()->create([
            'id' => (string) Str::uuid(),
            'token_hash' => hash('sha256', $rawToken),
            'expires_at' => now()->addHours((int) ($data['expires_hours'] ?? 24)),
            'created_by' => $request->user()?->id,
        ]);

        $auditLogger->log('enrollment_token.create.web', 'enrollment_token', $token->id, null, ['expires_at' => $token->expires_at], $request->user()?->id);

        return back()->with('status', 'Enrollment token created: '.$rawToken);
    }

    public function uninstallDevicePackage(Request $request, string $deviceId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'package_version_id' => ['required', 'uuid', 'exists:package_versions,id'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $device = Device::query()->findOrFail($deviceId);
        $version = PackageVersion::query()->findOrFail((string) $data['package_version_id']);
        $package = PackageModel::query()->findOrFail($version->package_id);
        $queued = app(PackageUninstallService::class)->queueUninstallForDeviceAndVersion($device->id, $version, $package, $request->user()?->id, (int) ($data['priority'] ?? 100));
        if (! $queued['queued']) {
            return back()->withErrors(['device_package' => (string) ($queued['error'] ?? 'Unable to queue uninstall job.')]);
        }
        $jobId = (string) ($queued['job_id'] ?? '');

        $auditLogger->log('package.uninstall.device.web', 'job', $jobId, null, [
            'device_id' => $device->id,
            'package_id' => $package->id,
            'package_version_id' => $version->id,
            'job_type' => $queued['job_type'] ?? null,
        ], $request->user()?->id);

        return back()->with('status', 'Uninstall job queued for device.');
    }

    public function uninstallDeviceAgent(Request $request, string $deviceId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'admin_password' => ['required', 'string', 'max:255'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $user = $request->user();
        if (! $user || ! Hash::check((string) $data['admin_password'], (string) $user->password)) {
            return back()->withErrors([
                'agent_uninstall' => 'Admin password is incorrect.',
            ]);
        }

        $device = Device::query()->findOrFail($deviceId);
        $payload = [
            'service_name' => 'DMSAgent',
            'install_dir' => 'C:\\Program Files\\DMS Agent',
            'data_dir' => 'C:\\ProgramData\\DMS',
        ] + app(AgentUninstallAuthorization::class)->buildAgentUninstallAuthorizationPayload($user);

        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'uninstall_agent',
            'status' => 'queued',
            'priority' => (int) ($data['priority'] ?? 100),
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
            'created_by' => $user->id,
        ]);

        JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $job->id,
            'device_id' => $device->id,
            'status' => 'pending',
            'next_retry_at' => null,
        ]);

        $auditLogger->log('agent.uninstall.device.web', 'job', $job->id, null, [
            'device_id' => $device->id,
            'job_type' => 'uninstall_agent',
            'queued_by' => $user->id,
        ], $user->id);

        return back()->with('status', 'Agent uninstall job queued for device.');
    }

    public function rebootDevice(Request $request, string $deviceId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'admin_password' => ['required', 'string', 'max:255'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $user = $request->user();
        if (! $user || ! Hash::check((string) $data['admin_password'], (string) $user->password)) {
            return back()->withErrors([
                'device_reboot' => 'Admin password is incorrect.',
            ]);
        }

        $device = Device::query()->findOrFail($deviceId);
        // A restart is a typed `power_action` job (signed envelope, fixed shutdown.exe arguments on the agent), created by the
        // protection command service: it never depends on run_command, which agents refuse unless a signed policy enables it.
        try {
            $result = app(\App\Services\Protection\ProtectionCommandService::class)->submit(new \App\Services\Protection\CommandSubmission(
                action: \App\Services\Protection\ProtectionActionCatalog::POWER,
                params: ['action' => 'restart', 'delay_seconds' => 0, 'message' => 'DMS: an administrator requested a restart of this computer.'],
                deviceIds: [$device->id],
                reason: 'Reboot requested from the device page.',
                origin: 'human',
                requestedBy: $user->id,
            ));
        } catch (\App\Exceptions\ProtectionException $e) {
            return back()->withErrors(['device_reboot' => $e->getMessage()]);
        }

        $command = $result->commands[0] ?? null;
        if ($command === null) {
            $skip = $result->skipped[0] ?? null;

            return back()->withErrors(['device_reboot' => (string) ($skip['reason'] ?? 'The restart could not be queued.')]);
        }

        $auditLogger->log('device.reboot.web', 'protection_command', $command->id, null, [
            'device_id' => $device->id,
            'job_type' => 'power_action',
            'action' => 'restart',
            'command_id' => $command->id,
        ], $user->id);

        return back()->with('status', 'Reboot job queued for device.');
    }

    private function queueDeleteCleanupForDevice(string $deviceId, ?int $createdBy): array
    {
        $policyVersionIds = collect();
        $policyVersionIds = $policyVersionIds->merge(
            \DB::table('policy_assignments')
                ->where('target_type', 'device')
                ->where('target_id', $deviceId)
                ->pluck('policy_version_id')
        );

        $groupIds = \DB::table('device_group_memberships')
            ->where('device_id', $deviceId)
            ->pluck('device_group_id');
        if ($groupIds->isNotEmpty()) {
            $policyVersionIds = $policyVersionIds->merge(
                \DB::table('policy_assignments')
                    ->where('target_type', 'group')
                    ->whereIn('target_id', $groupIds)
                    ->pluck('policy_version_id')
            );
        }

        $policyRemoveCount = 0;
        foreach ($policyVersionIds->filter()->unique()->values() as $policyVersionId) {
            $policyRemoveCount += app(PolicyRemovalRuleBuilder::class)->queuePolicyRemovalProfileForDevice($deviceId, (string) $policyVersionId, $createdBy);
        }

        $packageUninstallCount = 0;
        $installedVersionIds = app(PackageUninstallService::class)->installedPackageVersionIdsForDevice($deviceId);
        if ($installedVersionIds !== []) {
            $versions = PackageVersion::query()->whereIn('id', $installedVersionIds)->get()->keyBy('id');
            $packages = PackageModel::query()
                ->whereIn('id', $versions->pluck('package_id')->unique()->values())
                ->get()
                ->keyBy('id');
            foreach ($installedVersionIds as $versionId) {
                $version = $versions->get($versionId);
                if (! $version) {
                    continue;
                }
                $package = $packages->get($version->package_id);
                if (! $package) {
                    continue;
                }
                $queued = app(PackageUninstallService::class)->queueUninstallForDeviceAndVersion($deviceId, $version, $package, $createdBy, 90);
                if ((bool) ($queued['queued'] ?? false)) {
                    $packageUninstallCount++;
                }
            }
        }

        return [
            'policy_remove_jobs' => $policyRemoveCount,
            'package_uninstall_jobs' => $packageUninstallCount,
        ];
    }

    private function purgeDeviceRecordForAdmin(string $deviceId): array
    {
        $device = Device::query()->find($deviceId);
        if (! $device) {
            return [
                'memberships' => 0,
                'identities' => 0,
                'policy_assignments' => 0,
                'compliance_results' => 0,
                'job_events' => 0,
                'job_runs' => 0,
                'enrollment_tokens' => 0,
                'devices' => 0,
            ];
        }

        app(\App\Services\Pki\PkiService::class)->revokeDevice($device->id, 'Device deleted');

        return \DB::transaction(function () use ($device) {
            $runIds = JobRun::query()
                ->where('device_id', $device->id)
                ->pluck('id')
                ->values();

            $deletedEvents = 0;
            if ($runIds->isNotEmpty()) {
                $deletedEvents = (int) JobEvent::query()->whereIn('job_run_id', $runIds)->delete();
            }

            $jobIds = JobRun::query()->where('device_id', $device->id)->pluck('job_id')->all();
            $counts = [
                'memberships' => (int) \DB::table('device_group_memberships')->where('device_id', $device->id)->delete(),
                'identities' => (int) \DB::table('device_identities')->where('device_id', $device->id)->delete(),
                'policy_assignments' => (int) \DB::table('policy_assignments')->where('target_type', 'device')->where('target_id', $device->id)->delete(),
                'compliance_results' => (int) ComplianceResult::query()->where('device_id', $device->id)->delete(),
                'job_events' => $deletedEvents,
                'job_runs' => (int) JobRun::query()->where('device_id', $device->id)->delete(),
                'enrollment_tokens' => (int) EnrollmentToken::query()->where('used_by_device_id', $device->id)->update(['used_by_device_id' => null]),
                'devices' => (int) Device::query()->where('id', $device->id)->delete(),
            ];
            // Jobs that only waited for this device would otherwise stay "queued" forever.
            app(\App\Services\Jobs\JobHousekeeping::class)->afterDeviceRemoved($jobIds);

            return $counts;
        });
    }
}

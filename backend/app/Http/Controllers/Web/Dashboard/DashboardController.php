<?php

namespace App\Http\Controllers\Web\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BehaviorAnomalyCase;
use App\Models\ComplianceResult;
use App\Models\Device;
use App\Models\JobRun;
use App\Models\KeyMaterial;
use App\Models\PackageModel;
use App\Models\Policy;
use App\Models\Health\HealthCheckRun;
use App\Models\DeviceGroup;
use App\Services\Dashboard\OverviewPanels;
use App\Services\Health\HealthCheckRunner;
use Illuminate\Http\Request;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    use ReadsControlPlaneSettings;

    /**
     * The Overview as a CSV file (Export report): the same live numbers the page shows, computed by the same code, one row per figure.
     * Only counts and fixed labels are written, never names typed by people, so the file has nothing to leak or to inject.
     */
    public function exportReport(Request $request): StreamedResponse
    {
        $data = $this->dashboard($request)->getData();
        $m = $data['metrics'];
        $dh = $data['deviceHealth'];
        $rows = [
            ['Overview report', 'Created', now()->toIso8601String()],
            ['Devices', 'Managed devices', $m['devices_total']],
            ['Devices', 'Online now', $m['devices_online']],
            ['Devices', 'Offline', $m['devices_offline']],
            ['Devices', 'Waiting to enroll', $m['devices_pending']],
            ['Devices', 'Quarantined', $m['devices_quarantined']],
            ['Devices', 'New in the last '.$data['growth']['days'].' days', $data['growth']['new']],
            ['Fleet health', 'Online and compliant', $dh['online_compliant']],
            ['Fleet health', 'Online and non-compliant', $dh['online_noncompliant']],
            ['Jobs', 'Active jobs', $m['jobs_active']],
            ['Jobs', 'Running job runs', $m['jobs_running']],
            ['Jobs', 'Failed job runs, last 7 days', $m['jobs_failed_7d']],
            ['Policy compliance', 'Compliant results', $m['compliance_compliant']],
            ['Policy compliance', 'All results', $m['compliance_total']],
            ['Policy compliance', 'Rate (%)', $m['compliance_rate'] ?? ''],
            ['Security', 'Security score (%)', $data['securityScore']],
            ['Security', 'Replay attempts rejected', $m['replay_rejects']],
            ['Security', 'Audit events recorded', $m['audit_events']],
        ];
        foreach ($data['charts']['job_trend'] as $day) {
            $rows[] = ['Job runs by day', (string) $day['label'].' succeeded', (int) $day['success']];
            $rows[] = ['Job runs by day', (string) $day['label'].' failed', (int) $day['failed']];
        }
        foreach ((array) ($data['systemHealth']['rows'] ?? []) as $check) {
            $rows[] = ['System health', (string) $check['label'], (string) $check['status']];
        }

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Section', 'Item', 'Value']);
            foreach ($rows as $row) {
                // A cell that starts with = + - @ would run as a formula in a spreadsheet: prefix it so it stays text.
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+@-]/', $v) === 1 ? "'".$v : $v, $row));
            }
            fclose($out);
        }, 'dms-overview-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Command Center (preview): the Overview's live numbers in a full-screen dark layout, plus what the server itself has in use.
     * It reads the same data as the Overview (same code, same permissions) and changes nothing.
     */
    public function commandCenter(Request $request): View
    {
        $data = $this->dashboard($request)->getData();
        $user = $request->user();
        $data['recentActivity'] = $user?->hasPermission('audit.read') ? app(OverviewPanels::class)->recentActivity(7) : null;
        $data['latestRuns'] = app(OverviewPanels::class)->latestRuns(9);
        // The Orbit view: the same devices laid out by group around DMS (switched to in the page, without loading another).
        $data['orbitView'] = $data['fleetDots'] !== null ? \App\Services\Dashboard\FleetOrbit::layout($data['fleetDots']) : null;

        return view('admin.command-center', $data);
    }

    /**
     * What the Command Center board shows beyond the Overview numbers (partials/command-center/board, on the Command Center and on
     * the modern Overview): the server's own resources and one square per device for the fleet map and the orbit around the core.
     *
     * @return array{serverResources: ?array, fleetDots: ?array}
     */
    private function boardData(Request $request): array
    {
        $user = $request->user();
        $board = [];
        $board['serverResources'] = $user?->hasPermission('settings.manage') ? app(\App\Services\Dashboard\ServerResources::class)->read() : null;
        // Fleet map: one square per device (the first 400 by name), coloured with the same online rule as the Devices page.
        $threshold = now()->subMinutes(Device::onlineWindowMinutes());
        $board['fleetDots'] = $user?->hasPermission('devices.read')
            ? Device::query()->orderBy('hostname')->limit(400)->get(['id', 'hostname', 'status', 'last_seen_at', 'os_name', 'agent_version'])->map(fn (Device $d) => [
                'id' => (string) $d->id,
                'name' => (string) $d->hostname,
                'seen' => $d->last_seen_at?->toIso8601String(),
                'os' => (string) ($d->os_name ?? ''),
                'agent' => (string) ($d->agent_version ?? ''),
                'state' => match (true) {
                    $d->status === 'pending' => 'pending',
                    $d->status === 'quarantined' => 'quarantined',
                    $d->last_seen_at !== null && $d->last_seen_at->gt($threshold) => 'on',
                    default => 'off',
                },
            ])->all()
            : null;
        // The orbit around the core groups the devices by their device group (the first by name when a PC is in several).
        if ($board['fleetDots'] !== null && $board['fleetDots'] !== []) {
            $members = \Illuminate\Support\Facades\DB::table('device_group_memberships')->whereIn('device_id', array_column($board['fleetDots'], 'id'))->get(['device_group_id', 'device_id']);
            $names = \App\Models\DeviceGroup::query()->whereIn('id', $members->pluck('device_group_id')->unique()->all())->pluck('name', 'id');
            $groupOf = [];
            foreach ($members as $row) {
                $name = $names[$row->device_group_id] ?? null;
                if ($name !== null && (! isset($groupOf[$row->device_id]) || strcasecmp($name, $groupOf[$row->device_id][1]) < 0)) {
                    $groupOf[$row->device_id] = [(string) $row->device_group_id, (string) $name];
                }
            }
            $board['fleetDots'] = array_map(fn (array $d) => $d + ['group_id' => $groupOf[$d['id']][0] ?? null, 'group' => $groupOf[$d['id']][1] ?? null], $board['fleetDots']);
        }

        return $board;
    }

    public function dashboard(Request $request): View
    {
        $panels = app(OverviewPanels::class);
        $user = $request->user();
        // The scope of the health card: all devices, or the members of one group (an unknown value means all devices).
        $scope = (string) $request->query('scope', '');
        $scopeGroup = $scope !== '' ? DeviceGroup::query()->find($scope, ['id', 'name']) : null;
        $windowStart = now()->subDays(6)->startOfDay();
        $onlineThreshold = now()->subMinutes(Device::onlineWindowMinutes());
        $days = collect(range(6, 0))
            ->map(fn (int $daysAgo) => now()->subDays($daysAgo)->toDateString())
            ->values();
        $retryingRuns = JobRun::query()->whereNotNull('next_retry_at')->where('status', 'pending')->count();
        $complianceTotal = ComplianceResult::query()->count();
        $complianceCompliant = ComplianceResult::query()->where('status', 'compliant')->count();
        $complianceNonCompliant = ComplianceResult::query()->where('status', 'non_compliant')->count();
        $jobFinalCount = JobRun::query()->whereIn('status', ['success', 'failed'])->count();
        $jobSuccessCount = JobRun::query()->where('status', 'success')->count();
        $devicesTotal = Device::query()->count();
        $devicesPending = Device::query()->where('status', 'pending')->count();
        $devicesOnline = Device::query()
            ->whereNotIn('status', ['pending', 'quarantined'])
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '>', $onlineThreshold)
            ->count();
        $devicesEnrolled = Device::query()->where('status', '!=', 'pending')->count();
        $devicesQuarantined = Device::query()->where('status', 'quarantined')->count();
        // Offline = the same devices the Devices page lists for status=offline (quarantined PCs are their own count).
        $devicesOffline = max(0, $devicesTotal - $devicesOnline - $devicesPending - $devicesQuarantined);
        $jobsPending = JobRun::query()->whereIn('status', ['pending', 'acked', 'running'])->count();
        // The Jobs page counts jobs that still have an unfinished run, so the home tile counts the same (not the runs).
        $jobsActive = (int) JobRun::query()->whereIn('status', ['pending', 'acked', 'running'])->distinct()->count('job_id');
        $jobsRunning = JobRun::query()->where('status', 'running')->count();
        $jobsFailed = JobRun::query()->where('status', 'failed')->count();
        $jobsSuccess = JobRun::query()->where('status', 'success')->count();
        $replayRejects = JobRun::query()
            ->where('status', 'failed')
            ->where('result_payload', 'like', '%replay_detected%')
            ->count();
        $lastKeyRotation = KeyMaterial::query()
            ->where('purpose', 'command_signing')
            ->latest('created_at')
            ->value('created_at');
        $jobTrendRows = JobRun::query()
            ->selectRaw('date(updated_at) as day, status, count(*) as total')
            ->where('updated_at', '>=', $windowStart)
            ->whereIn('status', ['success', 'failed', 'pending', 'acked', 'running'])
            ->groupBy('day', 'status')
            ->get()
            ->groupBy('day');
        $deviceTrendRows = Device::query()
            ->selectRaw('date(created_at) as day, count(*) as total')
            ->where('created_at', '>=', $windowStart)
            ->groupBy('day')
            ->pluck('total', 'day');
        $auditTrendRows = AuditLog::query()
            ->selectRaw('date(created_at) as day, count(*) as total')
            ->where('created_at', '>=', $windowStart)
            ->groupBy('day')
            ->pluck('total', 'day');
        $anomalyTrendRows = BehaviorAnomalyCase::query()
            ->selectRaw('date(detected_at) as day, count(*) as total')
            ->whereNotNull('detected_at')
            ->where('detected_at', '>=', $windowStart)
            ->groupBy('day')
            ->pluck('total', 'day');
        $jobTrend = $days->map(function (string $day) use ($jobTrendRows) {
            $rows = collect($jobTrendRows->get($day, collect()));

            return [
                'day' => $day,
                'label' => \Carbon\Carbon::parse($day)->locale(app()->getLocale())->translatedFormat('M d'),
                'success' => (int) (($rows->firstWhere('status', 'success')->total ?? 0)),
                'failed' => (int) (($rows->firstWhere('status', 'failed')->total ?? 0)),
                'active' => (int) $rows
                    ->filter(fn ($row) => in_array((string) $row->status, ['pending', 'acked', 'running'], true))
                    ->sum('total'),
            ];
        })->values();
        $enrollmentTrend = $days->map(fn (string $day) => [
            'day' => $day,
            'label' => \Carbon\Carbon::parse($day)->locale(app()->getLocale())->translatedFormat('M d'),
            'total' => (int) ($deviceTrendRows[$day] ?? 0),
        ])->values();
        $auditTrend = $days->map(fn (string $day) => [
            'day' => $day,
            'label' => \Carbon\Carbon::parse($day)->locale(app()->getLocale())->translatedFormat('M d'),
            'total' => (int) ($auditTrendRows[$day] ?? 0),
        ])->values();
        $anomalyTrend = $days->map(fn (string $day) => [
            'day' => $day,
            'label' => \Carbon\Carbon::parse($day)->locale(app()->getLocale())->translatedFormat('M d'),
            'total' => (int) ($anomalyTrendRows[$day] ?? 0),
        ])->values();

        $healthCheck = $this->healthCheckSummary();
        $can = fn (string $slug): bool => (bool) $user?->hasPermission($slug);

        return view('admin.dashboard', $this->boardData($request) + [
            'deviceAuthWarning' => $this->deviceAuthWarning(),
            'healthCheck' => $healthCheck,
            'growth' => $panels->growth($devicesTotal),
            'securityScore' => $panels->securityScore(),
            'deviceHealth' => $panels->deviceHealth($scopeGroup?->id),
            'scopeGroup' => $scopeGroup,
            'groupOptions' => $panels->groupOptions(),
            'recentActivity' => $can('audit.read') ? $panels->recentActivity(6) : null,
            'latestRuns' => $panels->latestRuns(8),
            'systemHealth' => $can('settings.manage') ? $panels->systemHealth($healthCheck, $user) : null,
            'power' => $can('power.view') ? $panels->power() : null,
            'protectionErrors' => $can('protection.view') ? $this->protectionErrors() : 0,
            'branding' => \App\Support\Branding::get(),
            'metrics' => [
                'devices_quarantined' => $devicesQuarantined,
                'jobs_running' => $jobsRunning,
                'online_window_minutes' => Device::onlineWindowMinutes(),
                'compliance_total' => $complianceTotal,
                'compliance_compliant' => $complianceCompliant,
                'jobs_failed_7d' => $panels->failedRuns7d(),
                'devices_total' => $devicesTotal,
                'devices_online' => $devicesOnline,
                'devices_offline' => $devicesOffline,
                'devices_pending' => $devicesPending,
                'devices_enrolled' => $devicesEnrolled,
                'jobs_pending' => $jobsPending,
                'jobs_active' => $jobsActive,
                'jobs_failed' => $jobsFailed,
                'jobs_success' => $jobsSuccess,
                'packages_total' => PackageModel::query()->count(),
                'policies_total' => Policy::query()->count(),
                'compliance_non_compliant' => $complianceNonCompliant,
                'audit_events' => AuditLog::query()->count(),
                'retrying_runs' => $retryingRuns,
                'compliance_rate' => $complianceTotal > 0 ? round(($complianceCompliant / $complianceTotal) * 100, 1) : null,
                'job_success_rate' => $jobFinalCount > 0 ? round(($jobSuccessCount / $jobFinalCount) * 100, 1) : null,
                'replay_rejects' => $replayRejects,
                'last_key_rotation' => $lastKeyRotation,
            ],
            'recent_devices' => Device::query()->latest('updated_at')->limit(8)->get(),
            'recent_anomaly_cases' => BehaviorAnomalyCase::query()
                ->with('device:id,hostname')
                ->latest('detected_at')
                ->limit(8)
                ->get(),
            'charts' => [
                'job_trend' => $jobTrend,
                'enrollment_trend' => $enrollmentTrend,
                'audit_trend' => $auditTrend,
                'anomaly_trend' => $anomalyTrend,
                'device_status' => [
                    'online' => $devicesOnline,
                    'offline' => $devicesOffline,
                    'pending' => $devicesPending,
                ],
                'job_status' => [
                    'success' => $jobsSuccess,
                    'failed' => $jobsFailed,
                    'active' => $jobsPending,
                ],
                'compliance_status' => [
                    'compliant' => $complianceCompliant,
                    'non_compliant' => $complianceNonCompliant,
                    'unknown' => max(0, $complianceTotal - $complianceCompliant - $complianceNonCompliant),
                ],
            ],
            'ops' => [
                'kill_switch' => $this->settingBool('jobs.kill_switch', false),
                'max_retries' => $this->settingInt('jobs.max_retries', 3),
                'base_backoff_seconds' => $this->settingInt('jobs.base_backoff_seconds', 30),
                'allowed_script_hashes' => $this->settingArray('scripts.allowed_sha256', []),
                'auto_allow_run_command_hashes' => $this->settingBool('scripts.auto_allow_run_command_hashes', false),
                'delete_cleanup_before_uninstall' => $this->settingBool('devices.delete_cleanup_before_uninstall', false),
                'package_download_url_mode' => $this->settingString('packages.download_url_mode', 'signed'),
            ],
            'endpointIntelligenceEnabled' => $this->settingBool('endpoint_intelligence.enabled', true),
        ]);
    }

    /**
     * The last finished health check for the Overview (null for people who may not open it, or when none has run). A run that is still
     * waiting for the test PC is not reported yet. Server checks count only for people who look after the server.
     *
     * @return array{status:string,at:\Illuminate\Support\Carbon,results:array<int,array<string,mixed>>}|null
     */
    private function healthCheckSummary(): ?array
    {
        $user = auth()->user();
        if (! $user?->hasPermission('settings.manage')) {
            return null;
        }
        try {
            $run = HealthCheckRun::query()->where('status', '!=', HealthCheckRun::RUNNING)->latest('started_at')->first();
        } catch (\Throwable) {
            return null;
        }
        if ($run === null) {
            return null;
        }
        $results = \App\Services\Health\HealthCheckVisibility::visibleResults((array) $run->results, $user);

        return ['status' => HealthCheckRunner::overall($results), 'at' => $run->finished_at ?? $run->started_at, 'results' => array_values($results)];
    }

    /** PCs whose protection reports an error (one grouped query). 0 when the protection module cannot be read. */
    private function protectionErrors(): int
    {
        try {
            return (int) (app(\App\Services\Protection\Queries\ProtectionDeviceQuery::class)->statusCounts()['error'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Dashboard warning while unsigned devices are tolerated (compat mode) or exist at all.
     *
     * @return array<string,mixed>|null
     */
    private function deviceAuthWarning(): ?array
    {
        try {
            $summary = app(\App\Domain\Common\DeviceAuthStatus::class)->summary(10);
        } catch (\Throwable) {
            return null;
        }

        return $summary['unsigned_count'] > 0 || $summary['legacy_allowed'] ? $summary : null;
    }
}

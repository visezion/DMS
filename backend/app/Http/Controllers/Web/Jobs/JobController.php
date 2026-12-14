<?php

namespace App\Http\Controllers\Web\Jobs;

use App\Http\Controllers\Controller;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobEvent;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\Policy;
use App\Services\AuditLogger;
use App\Services\Devices\AgentUninstallAuthorization;
use App\Services\Jobs\PrivilegedJobApproval;
use App\Services\Policies\PolicyDispatchService;
use App\Services\Policies\PrivilegedExecutionService;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class JobController extends Controller
{
    use ReadsControlPlaneSettings;

    private function normalizePayloadForRerun(string $jobType, array $payload): array
    {
        if ($jobType !== 'apply_policy' || ! is_array($payload['rules'] ?? null)) {
            return $payload;
        }
        foreach ($payload['rules'] as $i => $rule) {
            if (is_array($rule) && strtolower((string) ($rule['type'] ?? '')) === 'scheduled_task' && is_array($rule['config'] ?? null)) {
                $payload['rules'][$i]['config'] = app(PolicyDispatchService::class)->normalizeScheduledTaskConfigForDispatch($rule['config']);
            }
        }

        return $payload;
    }

    private function cloneJobWithRuns(
        DmsJob $source,
        string $targetType,
        string $targetId,
        ?string $singleDeviceId,
        int $priority,
        ?int $createdBy
    ): DmsJob {
        // A re-run is a new dispatch: rules that run commands as SYSTEM are sent again only while their policy version is approved.
        if ((string) $source->job_type === 'apply_policy' && is_array($source->payload)) {
            app(PrivilegedExecutionService::class)->assertPayloadAllowed($source->payload, $createdBy);
        }

        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => (string) $source->job_type,
            'status' => 'queued',
            'priority' => $priority,
            'payload' => $this->normalizePayloadForRerun((string) $source->job_type, is_array($source->payload) ? $source->payload : []),
            'target_type' => $targetType,
            'target_id' => $targetId,
            'created_by' => $createdBy,
        ]);

        if ($targetType === 'device') {
            $deviceId = $singleDeviceId ?: $targetId;
            JobRun::query()->create([
                'id' => (string) Str::uuid(),
                'job_id' => $job->id,
                'device_id' => $deviceId,
                'status' => 'pending',
                'next_retry_at' => null,
            ]);

            return $job;
        }

        $deviceIds = app(PolicyDispatchService::class)->groupDeviceIdsInTenant($targetId);
        foreach ($deviceIds as $deviceId) {
            JobRun::query()->create([
                'id' => (string) Str::uuid(),
                'job_id' => $job->id,
                'device_id' => (string) $deviceId,
                'status' => 'pending',
                'next_retry_at' => null,
            ]);
        }

        return $job;
    }

    private function targetExistsInTenant(string $targetType, string $targetId): bool
    {
        if ($targetType === 'device') {
            return Device::query()->where('id', $targetId)->exists();
        }

        if ($targetType === 'group') {
            return DeviceGroup::query()->where('id', $targetId)->exists();
        }

        return false;
    }

    /** Payload fields the agent's handler needs for each job type (any one of a group). */
    private const REQUIRED_PAYLOAD = [
        'install_package' => [['winget_id']],
        'uninstall_package' => [['winget_id']],
        'install_msi' => [['path', 'download_url']],
        'install_exe' => [['path', 'download_url']],
        'install_custom' => [['path', 'download_url']],
        'uninstall_msi' => [['product_code']],
        'uninstall_exe' => [['command']],
        'install_archive' => [['download_url'], ['extract_to']],
        'uninstall_archive' => [['remove_path', 'command']],
        'update_agent' => [['download_url']],
    ];

    /** @param  array<string,mixed>  $payload */
    private static function payloadProblem(string $jobType, array $payload): ?string
    {
        foreach (self::REQUIRED_PAYLOAD[$jobType] ?? [] as $anyOf) {
            $present = array_filter($anyOf, fn (string $key) => is_string($payload[$key] ?? null) && trim($payload[$key]) !== '');
            if ($present === []) {
                return $jobType.' needs payload.'.implode(' or payload.', $anyOf).'. Use the template button for an example.';
            }
        }

        return null;
    }

    /** The status filter of the Jobs page and the stored job statuses each choice covers. */
    private const STATUS_FILTERS = [
        'pending' => ['pending', 'queued'],
        'acked' => ['acked'],
        'running' => ['running'],
        'completed' => ['completed', 'success'],
        'failed' => ['failed'],
        'non_compliant' => ['non_compliant'],
        'cancelled' => ['cancelled', 'canceled', 'expired'],
        'awaiting_approval' => [PrivilegedJobApproval::STATUS],
    ];

    public function jobs(Request $request): View
    {
        // Filtered on the server: filtering only the rows of the current page showed nothing while later pages had matches.
        $statusFilter = (string) $request->query('status', '');
        $jobs = $this->filteredJobsQuery($statusFilter)
            ->latest('created_at')
            ->paginate(20)
            ->withQueryString();
        $jobs = $this->reconcileJobsWithRuns($jobs);
        // The tiles count the same jobs the filter lists.
        $jobSummary = $this->jobSummaryCounts($this->filteredJobsQuery($statusFilter)->select('id'));
        $jobIds = $jobs->getCollection()->pluck('id')->values()->all();

        $skippedByJob = collect();
        if ($jobIds !== []) {
            $skippedByJob = \DB::table('job_runs')
                ->selectRaw('job_id, count(*) as total')
                ->whereIn('job_id', $jobIds)
                ->where('result_payload', 'like', '%"already_installed":true%')
                ->groupBy('job_id')
                ->pluck('total', 'job_id');
        }

        $jobs->getCollection()->transform(function ($job) use ($skippedByJob) {
            $job->skipped_runs = (int) ($skippedByJob[$job->id] ?? 0);
            return $job;
        });

        return view('admin.jobs', [
            'jobs' => $jobs,
            'status_filter' => isset(self::STATUS_FILTERS[$statusFilter]) ? $statusFilter : '',
            'job_summary' => $jobSummary,
            'devices' => Device::query()->orderBy('hostname')->get(['id', 'hostname']),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'packages' => PackageModel::query()->orderBy('name')->get(['id', 'name', 'package_type']),
            'policies' => Policy::query()->orderBy('name')->get(['id', 'name']),
            'ops' => [
                'kill_switch' => $this->settingBool('jobs.kill_switch', false),
                'max_retries' => $this->settingInt('jobs.max_retries', 3),
                'base_backoff_seconds' => $this->settingInt('jobs.base_backoff_seconds', 30),
                'allowed_script_hashes' => $this->settingArray('scripts.allowed_sha256', []),
                'auto_allow_run_command_hashes' => $this->settingBool('scripts.auto_allow_run_command_hashes', false),
                'delete_cleanup_before_uninstall' => $this->settingBool('devices.delete_cleanup_before_uninstall', false),
                'package_download_url_mode' => $this->settingString('packages.download_url_mode', 'signed'),
            ],
        ]);
    }

    public function createJob(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'job_type' => ['required', 'in:install_package,uninstall_package,install_msi,install_exe,install_custom,install_archive,uninstall_msi,uninstall_exe,uninstall_archive,apply_policy,run_command,create_snapshot,restore_snapshot,update_agent,uninstall_agent,reconcile_software_inventory'],
            'target_type' => ['required', 'in:device,group'],
            'target_id' => ['required', 'uuid'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'payload_json' => ['required', 'json'],
            'stagger_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'run_as' => ['nullable', 'in:default,elevated,system'],
            'timeout_seconds' => ['nullable', 'integer', 'min:30', 'max:3600'],
        ], [
            'payload_json.json' => 'The payload is not valid JSON.',
            'payload_json.required' => 'Enter the payload as JSON.',
        ]);

        $payload = json_decode($data['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        if ($data['job_type'] === 'apply_policy' && ($lockdownError = \App\Services\Lockdown\LockdownRules::firstErrorInPayload($payload)) !== null) {
            return back()->withErrors(['job' => $lockdownError])->withInput();
        }
        if ($data['job_type'] === 'apply_policy' && is_array($payload)) {
            // Raw payloads cannot carry commands that nobody confirmed (they must come from an approved policy version).
            app(PrivilegedExecutionService::class)->assertPayloadAllowed($payload, $request->user()?->id);
        }
        if (! $this->targetExistsInTenant((string) $data['target_type'], (string) $data['target_id'])) {
            return back()
                ->withErrors(['target_id' => 'Selected target is not available in your organization.'])
                ->withInput();
        }
        // A payload the agent would refuse anyway is refused here, where it can still be corrected.
        if (($payloadProblem = self::payloadProblem((string) $data['job_type'], is_array($payload) ? $payload : [])) !== null) {
            return back()->withErrors(['payload_json' => $payloadProblem])->withInput();
        }
        // Like the device page, removing or replacing the agent needs the admin's own password.
        if (in_array($data['job_type'], ['uninstall_agent', 'update_agent'], true)
            && ! Hash::check((string) $request->input('confirm_password', ''), (string) $request->user()?->password)) {
            return back()->withErrors(['confirm_password' => 'Your password is not correct. Nothing was queued.'])->withInput($request->except('confirm_password'));
        }
        $approvalReason = trim((string) $request->input('approval_reason', ''));
        if ($data['job_type'] === 'run_command') {
            $script = (string) ($payload['script'] ?? '');
            if (trim($script) === '') {
                return back()->withErrors(['job' => 'run_command requires payload.script.'])->withInput();
            }
            if (! app(PrivilegedJobApproval::class)->mayAuthor($request->user())) {
                return back()->withErrors(['job' => 'Command jobs run as SYSTEM on the devices. Writing one needs the "policies.privileged_execute" permission.'])->withInput();
            }
            if (mb_strlen($approvalReason) < 5) {
                return back()->withErrors(['approval_reason' => 'Write a reason (at least 5 characters): why this command must run on these devices.'])->withInput();
            }
            // Wrong password: nothing is created. (Audited as job.privileged.confirm denied.)
            try {
                app(PrivilegedJobApproval::class)->assertConfirmed($request->user(), $request->input('confirm_password'));
            } catch (\Illuminate\Validation\ValidationException $e) {
                return back()->withErrors($e->errors())->withInput($request->except('confirm_password'));
            }

            $runAs = strtolower(trim((string) ($data['run_as'] ?? ($payload['run_as'] ?? 'default'))));
            if (! in_array($runAs, ['default', 'elevated', 'system'], true)) {
                $runAs = 'default';
            }
            $payload['run_as'] = $runAs;

            $timeoutSeconds = isset($data['timeout_seconds']) ? (int) $data['timeout_seconds'] : (int) ($payload['timeout_seconds'] ?? 300);
            $payload['timeout_seconds'] = max(30, min(3600, $timeoutSeconds));

            $computedHash = strtolower(hash('sha256', $script));
            // Always normalize payload hash server-side from exact script text.
            $payload['script_sha256'] = $computedHash;

            // Optional convenience: keep central allowlist in sync when enabled.
            if ($this->settingBool('scripts.auto_allow_run_command_hashes', false)) {
                $allow = array_map('strtolower', $this->settingArray('scripts.allowed_sha256', []));
                if (! in_array($computedHash, $allow, true)) {
                    $updatedAllow = array_values(array_unique(array_merge($allow, [$computedHash])));
                    ControlPlaneSetting::query()->updateOrCreate(
                        ['key' => 'scripts.allowed_sha256'],
                        ['value' => ['value' => $updatedAllow], 'updated_by' => $request->user()?->id]
                    );
                }
            }
        }
        if ($data['job_type'] === 'uninstall_agent') {
            $payload = $payload + app(AgentUninstallAuthorization::class)->buildAgentUninstallAuthorizationPayload($request->user());
        }

        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => $data['job_type'],
            'status' => 'queued',
            'priority' => (int) ($data['priority'] ?? 100),
            'payload' => $payload,
            'target_type' => $data['target_type'],
            'target_id' => $data['target_id'],
            'created_by' => $request->user()?->id,
        ]);

        if ($job->target_type === 'device') {
            JobRun::query()->create([
                'id' => (string) Str::uuid(),
                'job_id' => $job->id,
                'device_id' => $job->target_id,
                'status' => 'pending',
                'next_retry_at' => null,
            ]);
        } else {
            $deviceIds = app(PolicyDispatchService::class)->groupDeviceIdsInTenant((string) $job->target_id);
            $staggerSeconds = (int) ($data['stagger_seconds'] ?? 0);
            $index = 0;
            foreach ($deviceIds as $deviceId) {
                JobRun::query()->create([
                    'id' => (string) Str::uuid(),
                    'job_id' => $job->id,
                    'device_id' => $deviceId,
                    'status' => 'pending',
                    'next_retry_at' => $staggerSeconds > 0 ? now()->addSeconds($index * $staggerSeconds) : null,
                ]);
                $index++;
            }
        }

        $auditLogger->log('job.create.web', 'job', $job->id, null, $this->auditJob($job), $request->user()?->id);

        // With the kill switch on nothing is handed to devices: say so (it said "Job queued." as if it would run now).
        $redirect = back()->with('status', $this->settingBool('jobs.kill_switch', false)
            ? 'Job queued. The kill switch is on: nothing is sent to devices until dispatch is restored.'
            : 'Job queued.');
        if ($job->status === PrivilegedJobApproval::STATUS) {
            // The password was confirmed above, so the held job is released in the admin's name (approval recorded, job queued).
            app(PrivilegedJobApproval::class)->release($job, $request->user(), $approvalReason);
            $job->refresh();
        }
        if ($data['job_type'] === 'run_command') {
            // run_command is OFF on agents unless a signed agent policy enables it: say so when the targets report it is off.
            $blocked = Device::query()
                ->whereIn('id', JobRun::query()->where('job_id', $job->id)->pluck('device_id'))
                ->get(['id', 'tags'])
                ->filter(fn (Device $d) => ! (bool) data_get($d->tags, 'agent_security.run_command_enabled', false))
                ->count();
            if ($blocked > 0) {
                $redirect->with('warning', $blocked.' targeted device(s) do not report run_command as enabled in their agent policy. The agent will reject this job until a signed agent policy enables run_command (Agent security > Agent policy).');
            }
        }

        return $redirect;
    }

    /**
     * Workstation Protection jobs carry their own permission, approval, expiry and command_id, so they are sent again from the
     * protection pages and never cloned here with the old payload.
     */
    private function protectionRerunRefusal(DmsJob $source): ?RedirectResponse
    {
        if (\App\Services\Trust\CodeSigningJobGuard::isCodeSigningJobType((string) $source->job_type)) {
            return back()->withErrors(['job' => 'Code-signing trust jobs cannot be re-run here. The DMS server sends them itself when a PC needs them.']);
        }
        if (\App\Services\Devices\DeviceDecommissionService::isDecommissionJobType((string) $source->job_type)) {
            return back()->withErrors(['job' => 'Leaving the domain cannot be re-run here. It is a step of "Remove from DMS and the domain" on the device page, where it can be retried.']);
        }
        if (! \App\Services\Protection\ProtectionActionCatalog::isProtectionJobType((string) $source->job_type)) {
            return null;
        }

        return back()->withErrors(['job' => 'Workstation Protection jobs cannot be re-run here. Send the action again from Workstation Protection, where its permissions and approvals apply.']);
    }

    public function rerunJob(Request $request, string $jobId, AuditLogger $auditLogger): RedirectResponse
    {
        $source = DmsJob::query()->findOrFail($jobId);
        $refusal = $this->protectionRerunRefusal($source);
        if ($refusal !== null) {
            return $refusal;
        }

        $cloned = $this->cloneJobWithRuns(
            $source,
            (string) $source->target_type,
            (string) $source->target_id,
            null,
            (int) $source->priority,
            $request->user()?->id
        );

        $auditLogger->log('job.rerun.web', 'job', $cloned->id, null, [
            'source_job_id' => $source->id,
            'target_type' => $cloned->target_type,
            'target_id' => $cloned->target_id,
        ], $request->user()?->id);

        return back()->with('status', $this->rerunMessage($cloned));
    }

    public function rerunJobRun(Request $request, string $runId, AuditLogger $auditLogger): RedirectResponse
    {
        $run = JobRun::query()->findOrFail($runId);
        $source = DmsJob::query()->findOrFail((string) $run->job_id);
        $refusal = $this->protectionRerunRefusal($source);
        if ($refusal !== null) {
            return $refusal;
        }

        $device = Device::query()->findOrFail((string) $run->device_id);

        $cloned = $this->cloneJobWithRuns(
            $source,
            'device',
            $device->id,
            $device->id,
            (int) $source->priority,
            $request->user()?->id
        );

        $auditLogger->log('job.run.rerun.web', 'job', $cloned->id, null, [
            'source_job_id' => $source->id,
            'source_run_id' => $run->id,
            'device_id' => $device->id,
        ], $request->user()?->id);

        return back()->with('status', $cloned->status === PrivilegedJobApproval::STATUS ? $this->rerunMessage($cloned) : 'Run re-queued for this device.');
    }

    /** Confirms a held command job (also one a rollback or another feature created) with the admin's own password; it is queued at once. */
    public function requestApproval(Request $request, string $jobId): RedirectResponse
    {
        $request->validate(\App\Services\Security\ActionConfirmation::rule());
        $job = DmsJob::query()->findOrFail($jobId);
        try {
            app(PrivilegedJobApproval::class)->confirmAndRelease($job, $request->user(), (string) $request->input('reason', ''), $request->input('confirm_password'));
        } catch (\RuntimeException $e) {
            return back()->withErrors(['approval' => $e->getMessage()]);
        }

        return back()->with('status', 'Confirmed. The devices receive the command at their next check-in.');
    }

    public function decideApproval(Request $request, string $jobId): RedirectResponse
    {
        $job = DmsJob::query()->findOrFail($jobId);
        $approve = $request->input('decision') === 'approve';
        if ($approve) {
            $request->validate(\App\Services\Security\ActionConfirmation::rule());
        }
        try {
            app(PrivilegedJobApproval::class)->decide($job, $request->user(), $approve, (string) $request->input('reason', ''), $request->input('confirm_password'));
        } catch (\RuntimeException $e) {
            return back()->withErrors(['approval' => $e->getMessage()]);
        }

        return back()->with('status', $approve ? 'Confirmed. The devices receive the command at their next check-in.' : 'Refused. The job was canceled.');
    }

    private function rerunMessage(DmsJob $job): string
    {
        return $job->status === PrivilegedJobApproval::STATUS
            ? 'Copy saved and held: a command job must be confirmed with your password again (open the new job to confirm it).'
            : 'Job re-run queued.';
    }

    /** The job for the audit log: the script of a command job is masked (passwords, tokens). */
    private function auditJob(DmsJob $job): array
    {
        $row = $job->toArray();
        if (PrivilegedJobApproval::requires((string) $job->job_type) && is_array($row['payload'] ?? null) && isset($row['payload']['script'])) {
            $row['payload']['script'] = PrivilegedJobApproval::redactedScript($job);
        }

        return $row;
    }

    public function jobDetail(string $jobId): View
    {
        $job = DmsJob::query()->findOrFail($jobId);

        $runs = JobRun::query()
            ->where('job_id', $job->id)
            ->orderByDesc('updated_at')
            ->get();

        $deviceNames = Device::query()
            ->whereIn('id', $runs->pluck('device_id')->filter()->unique()->values())
            ->pluck('hostname', 'id');

        $eventsByRun = collect();
        if ($runs->isNotEmpty()) {
            $eventsByRun = JobEvent::query()
                ->whereIn('job_run_id', $runs->pluck('id')->values())
                ->orderByDesc('created_at')
                ->get()
                ->groupBy('job_run_id');
        }

        $approvals = app(PrivilegedJobApproval::class);

        // The group or PC this job was sent to, by name with a link (the id alone says nothing).
        $targetName = null;
        $targetUrl = null;
        if ((string) $job->target_type === 'group') {
            $targetName = DeviceGroup::query()->whereKey($job->target_id)->value('name');
            $targetUrl = $targetName !== null ? route('admin.groups.show', ['groupId' => $job->target_id]) : null;
        } elseif ((string) $job->target_type === 'device') {
            $targetName = Device::query()->whereKey($job->target_id)->value('hostname');
            $targetUrl = $targetName !== null ? route('admin.devices.show', ['deviceId' => $job->target_id]) : null;
        }

        return view('admin.job-detail', [
            'targetName' => $targetName,
            'targetUrl' => $targetUrl,
            'job' => $job,
            'runs' => $runs,
            'deviceNames' => $deviceNames,
            'eventsByRun' => $eventsByRun,
            'approval' => $approvals->state($job),
            'script' => PrivilegedJobApproval::requires((string) $job->job_type) ? PrivilegedJobApproval::redactedScript($job) : '',
            'canPrivileged' => $approvals->mayAuthor(request()->user()),
        ]);
    }

    public function storeAndClearJobs(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'in:completed,all'],
            'store_snapshot' => ['nullable', 'boolean'],
        ]);

        $scope = (string) $data['scope'];
        $storeSnapshot = (bool) ($data['store_snapshot'] ?? true);

        $jobIds = collect();
        $scopedJobs = DmsJob::query()->select('id');
        if ($scope === 'all') {
            $jobIds = (clone $scopedJobs)->pluck('id');
        } else {
            $completedIds = \DB::table('job_runs as jr')
                ->joinSub((clone $scopedJobs), 'scoped_jobs', function ($join): void {
                    $join->on('scoped_jobs.id', '=', 'jr.job_id');
                })
                ->select('jr.job_id')
                ->whereNotNull('jr.job_id')
                ->groupBy('jr.job_id')
                ->havingRaw("sum(case when status in ('pending','acked','running') then 1 else 0 end) = 0")
                ->pluck('job_id');
            $jobIds = (clone $scopedJobs)->whereIn('id', $completedIds)->pluck('id');
        }

        if ($jobIds->isEmpty()) {
            return back()->with('status', 'No jobs matched the selected clear scope.');
        }

        $jobIdList = $jobIds->values()->all();
        $runs = JobRun::query()->whereIn('job_id', $jobIdList)->get();
        $runIds = $runs->pluck('id')->values()->all();

        $archivePath = null;
        if ($storeSnapshot) {
            $jobsData = DmsJob::query()
                ->whereIn('id', $jobIdList)
                ->orderBy('created_at')
                ->get()
                ->map(fn (DmsJob $job) => $job->toArray())
                ->values()
                ->all();

            $runsData = $runs
                ->sortBy('created_at')
                ->values()
                ->map(fn (JobRun $run) => $run->toArray())
                ->all();

            $eventsData = $runIds === []
                ? []
                : \DB::table('job_events')
                    ->whereIn('job_run_id', $runIds)
                    ->orderBy('created_at')
                    ->get()
                    ->map(fn ($event) => (array) $event)
                    ->values()
                    ->all();

            $archive = [
                'meta' => [
                    'generated_at' => now()->toIso8601String(),
                    'scope' => $scope,
                    'generated_by_user_id' => $request->user()?->id,
                    'jobs_count' => count($jobsData),
                    'runs_count' => count($runsData),
                    'events_count' => count($eventsData),
                ],
                'jobs' => $jobsData,
                'job_runs' => $runsData,
                'job_events' => $eventsData,
            ];

            $archiveDir = storage_path('app'.DIRECTORY_SEPARATOR.'job-archives');
            if (! is_dir($archiveDir)) {
                @mkdir($archiveDir, 0775, true);
            }
            $archiveFile = 'job-archive-'.now()->format('Ymd-His').'-'.$scope.'-'.Str::lower(Str::random(6)).'.json';
            $archivePath = $archiveDir.DIRECTORY_SEPARATOR.$archiveFile;
            file_put_contents($archivePath, json_encode($archive, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        $deletedEvents = 0;
        $deletedRuns = 0;
        $deletedJobs = 0;

        \DB::transaction(function () use ($jobIdList, $runIds, &$deletedEvents, &$deletedRuns, &$deletedJobs) {
            if ($runIds !== []) {
                $deletedEvents = (int) \DB::table('job_events')->whereIn('job_run_id', $runIds)->delete();
            }
            $deletedRuns = (int) JobRun::query()->whereIn('job_id', $jobIdList)->delete();
            $deletedJobs = (int) DmsJob::query()->whereIn('id', $jobIdList)->delete();
        });

        $auditLogger->log('jobs.store_clear.web', 'job', 'bulk', null, [
            'scope' => $scope,
            'stored_snapshot' => $storeSnapshot,
            'archive_path' => $archivePath,
            'deleted_jobs' => $deletedJobs,
            'deleted_runs' => $deletedRuns,
            'deleted_events' => $deletedEvents,
        ], $request->user()?->id);

        $message = "Jobs cleared. Deleted jobs: {$deletedJobs}, runs: {$deletedRuns}, events: {$deletedEvents}.";
        if ($archivePath) {
            $message .= ' Archive: '.str_replace('\\', '/', $archivePath);
        }

        return back()->with('status', $message);
    }

    private function reconcileJobsWithRuns(\Illuminate\Contracts\Pagination\LengthAwarePaginator $jobs): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $items = $jobs->getCollection();
        if ($items->isEmpty()) {
            return $jobs;
        }

        $jobIds = $items->pluck('id')->values()->all();
        $aggregates = \DB::table('job_runs')
            ->selectRaw('job_id, count(*) as total_runs')
            ->selectRaw("sum(case when status = 'pending' then 1 else 0 end) as pending_runs")
            ->selectRaw("sum(case when status = 'acked' then 1 else 0 end) as acked_runs")
            ->selectRaw("sum(case when status = 'running' then 1 else 0 end) as running_runs")
            ->selectRaw("sum(case when status = 'success' then 1 else 0 end) as success_runs")
            ->selectRaw("sum(case when status in ('failed','non_compliant') then 1 else 0 end) as failed_runs")
            ->selectRaw("sum(case when status = 'expired' then 1 else 0 end) as expired_runs")
            ->selectRaw("sum(case when status in ('cancelled','canceled') then 1 else 0 end) as cancelled_runs")
            ->whereIn('job_id', $jobIds)
            ->groupBy('job_id')
            ->get()
            ->keyBy('job_id');

        $dirtyUpdates = [];
        foreach ($items as $job) {
            $agg = $aggregates->get($job->id);
            // A job without runs keeps its own status (waiting for approval, or closed by housekeeping after its device was deleted).
            $computed = (string) $job->status;
            if ($agg) {
                $pending = (int) ($agg->pending_runs ?? 0);
                $acked = (int) ($agg->acked_runs ?? 0);
                $running = (int) ($agg->running_runs ?? 0);
                $success = (int) ($agg->success_runs ?? 0);
                $failed = (int) ($agg->failed_runs ?? 0);
                $total = (int) ($agg->total_runs ?? 0);

                if ($running > 0) {
                    $computed = 'running';
                } elseif ($acked > 0) {
                    $computed = 'acked';
                } elseif ($pending > 0) {
                    $computed = 'pending';
                } elseif ($failed > 0) {
                    $computed = 'failed';
                } elseif ($total > 0 && $success === $total) {
                    $computed = 'completed';
                } elseif ((int) ($agg->expired_runs ?? 0) > 0) {
                    $computed = 'expired';
                } elseif ((int) ($agg->cancelled_runs ?? 0) > 0) {
                    $computed = 'cancelled';
                } else {
                    $computed = 'running';
                }
            }

            if ($job->status !== $computed) {
                $dirtyUpdates[$job->id] = $computed;
                $job->status = $computed;
            }
        }

        if ($dirtyUpdates !== []) {
            foreach ($dirtyUpdates as $id => $status) {
                DmsJob::query()->where('id', $id)->update(['status' => $status]);
            }
        }

        $jobs->setCollection($items);
        return $jobs;
    }

    /**
     * The jobs list query for one status filter. "failed" also finds jobs whose stored status is stale but whose runs failed
     * (the same rule the status on each row and the Failed tile use).
     */
    private function filteredJobsQuery(string $statusFilter): \Illuminate\Database\Eloquent\Builder
    {
        $query = DmsJob::query();
        if (! isset(self::STATUS_FILTERS[$statusFilter])) {
            return $query;
        }
        if ($statusFilter !== 'failed') {
            return $query->whereIn('status', self::STATUS_FILTERS[$statusFilter]);
        }

        // Only Failed is derived from the runs (the other filters match the stored status); a run still in flight keeps a job out of it.
        $active = fn ($s) => $s->selectRaw('1')->from('job_runs')->whereColumn('job_runs.job_id', 'jobs.id')->whereIn('job_runs.status', ['pending', 'acked', 'running']);

        return $query->where(function ($q) use ($active): void {
            $q->where(fn ($q) => $q->whereIn('status', self::STATUS_FILTERS['failed'])->whereNotExists($active))
                ->orWhere(function ($q): void {
                    $q->whereExists(fn ($s) => $s->selectRaw('1')->from('job_runs')->whereColumn('job_runs.job_id', 'jobs.id')->whereIn('job_runs.status', ['failed', 'non_compliant']))
                        ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('job_runs')->whereColumn('job_runs.job_id', 'jobs.id')->whereIn('job_runs.status', ['pending', 'acked', 'running']));
                });
        });
    }

    /**
     * @return array{total:int,active:int,completed:int,failed:int}
     */
    private function jobSummaryCounts(?\Illuminate\Database\Eloquent\Builder $scopedJobs = null): array
    {
        $scopedJobs ??= DmsJob::query()->select('id');
        $totalJobs = (int) (clone $scopedJobs)->count();

        $jobRunAgg = \DB::table('job_runs as jr')
            ->joinSub((clone $scopedJobs), 'scoped_jobs', function ($join): void {
                $join->on('scoped_jobs.id', '=', 'jr.job_id');
            })
            ->selectRaw('jr.job_id, count(*) as total_runs')
            ->selectRaw("sum(case when status = 'pending' then 1 else 0 end) as pending_runs")
            ->selectRaw("sum(case when status = 'acked' then 1 else 0 end) as acked_runs")
            ->selectRaw("sum(case when status = 'running' then 1 else 0 end) as running_runs")
            ->selectRaw("sum(case when status = 'success' then 1 else 0 end) as success_runs")
            ->selectRaw("sum(case when status in ('failed','non_compliant') then 1 else 0 end) as failed_runs")
            ->groupBy('jr.job_id');

        $summary = \DB::query()
            ->fromSub($jobRunAgg, 'jra')
            ->selectRaw('count(*) as jobs_with_runs')
            ->selectRaw('sum(case when (pending_runs + acked_runs + running_runs) > 0 then 1 else 0 end) as active_jobs')
            // Same order as the status shown on each row: a job with a run still waiting or running is active, not failed.
            ->selectRaw('sum(case when failed_runs > 0 and (pending_runs + acked_runs + running_runs) = 0 then 1 else 0 end) as failed_jobs')
            ->selectRaw('sum(case when total_runs > 0 and success_runs = total_runs then 1 else 0 end) as completed_jobs')
            ->first();

        return [
            'total' => $totalJobs,
            'active' => (int) ($summary->active_jobs ?? 0),
            'completed' => (int) ($summary->completed_jobs ?? 0),
            'failed' => (int) ($summary->failed_jobs ?? 0),
        ];
    }
}

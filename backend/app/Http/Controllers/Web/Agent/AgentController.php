<?php

namespace App\Http\Controllers\Web\Agent;

use App\Http\Controllers\Controller;
use App\Models\AgentRelease;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Agent\AgentReleaseLinkService;
use App\Services\AuditLogger;
use App\Services\Packages\PackageDeliveryService;
use App\Services\Packages\RemoteArtifactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AgentController extends Controller
{
    public function agent(Request $request): View
    {
        $defaultPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
        $defaultApiBase = $defaultPublicBase.'/api/v1';
        $backendServer = $this->agentBackendStatusData();

        return view('admin.agent', [
            'releases' => AgentRelease::query()->latest('created_at')->get(),
            'activeRelease' => AgentRelease::query()->where('is_active', true)->first(),
            'devices' => Device::query()->orderBy('hostname')->get(['id', 'hostname']),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'generated' => session('agent_generated'),
            'connectivity' => session('agent_connectivity'),
            'defaultApiBase' => $defaultApiBase,
            'defaultPublicBase' => $defaultPublicBase,
            'backendServer' => $backendServer,
        ]);
    }

    public function startAgentBackendServer(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        // Dev-only host process launcher: disabled in production unless explicitly enabled (and always platform.admin).
        abort_if(app()->environment('production') && ! (bool) config('dms.allow_backend_launcher', false), 404);
        $status = $this->agentBackendStatusData();
        if ($status['running']) {
            return back()->with('status', 'Agent backend server is already running.');
        }

        $configuredWorkdir = trim((string) config('dms.agent_backend.workdir', ''));
        $wrapperStart = $this->defaultAgentBackendWrapperStartCommand();
        $defaultStartCommand = $wrapperStart ?? $this->defaultAgentBackendStartCommand();
        $command = trim((string) (trim((string) config('dms.agent_backend.start_command', '')) ?: $defaultStartCommand));
        if ($command === '') {
            $command = $defaultStartCommand;
        }

        $resolvedWorkdir = $this->resolveAgentBackendWorkdir();
        $workdir = $resolvedWorkdir ?? base_path();
        $logPath = storage_path('logs'.DIRECTORY_SEPARATOR.'agent-backend.log');
        if (! is_dir(dirname($logPath))) {
            @mkdir(dirname($logPath), 0775, true);
        }

        if (str_contains($command, 'app.main:app')) {
            if ($resolvedWorkdir === null) {
                $candidates = $this->agentBackendWorkdirCandidates($configuredWorkdir);
                $hint = $configuredWorkdir !== ''
                    ? 'Configured AGENT_BACKEND_WORKDIR does not exist or is invalid: '.$configuredWorkdir
                    : 'No AGENT_BACKEND_WORKDIR is set and bundled backend was not found in candidate paths: '.implode(', ', $candidates);
                return back()->withErrors([
                    'agent_backend' => $hint.' | Set AGENT_BACKEND_WORKDIR to your Python API project folder.',
                ]);
            }

            $workdir = $resolvedWorkdir;
            $expectedModule = $workdir.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'main.py';
            if (! is_file($expectedModule)) {
                $hint = $configuredWorkdir === ''
                    ? 'Bundled backend is missing app/main.py. Restore backend/agent-backend/app/main.py or set AGENT_BACKEND_WORKDIR to your Python API project folder.'
                    : 'Configured workdir does not contain app/main.py. Set AGENT_BACKEND_WORKDIR to your Python API project folder.';
                return back()->withErrors([
                    'agent_backend' => 'Backend start command expects app/main.py, but not found in workdir: '.$expectedModule.' | '.$hint,
                ]);
            }
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $fullCommand = 'cmd /c "cd /d '.escapeshellarg($workdir).' && start "" /b '.$command.' >> '.escapeshellarg($logPath).' 2>&1"';
        } else {
            $fullCommand = 'sh -lc "cd '.escapeshellarg($workdir).' && nohup '.$command.' >> '.escapeshellarg($logPath).' 2>&1 &"';
        }

        $exitCode = 0;
        @exec($fullCommand, $noop, $exitCode);
        usleep(800000);
        $after = $this->agentBackendStatusData();

        $auditLogger->log('agent.backend.start.web', 'agent_backend', 'local', null, [
            'workdir' => $workdir,
            'command' => $command,
            'exit_code' => $exitCode,
            'running_after_start' => $after['running'],
        ], $request->user()?->id);

        if (! $after['running']) {
            $logHint = '';
            if (is_file($logPath)) {
                $tail = @file($logPath);
                if (is_array($tail) && ! empty($tail)) {
                    $last = trim((string) end($tail));
                    if ($last !== '') {
                        $logHint = ' | Last log: '.$last;
                    }
                }
            }
            return back()->withErrors([
                'agent_backend' => 'Start command executed but backend is still not reachable on '.$after['host'].':'.$after['port'].'. Check storage/logs/agent-backend.log'.$logHint,
            ]);
        }

        return back()->with('status', 'Agent backend server started.');
    }

    public function agentBackendServerStatus(): JsonResponse
    {
        return response()->json($this->agentBackendStatusData());
    }

    public function pushAgentUpdate(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'release_id' => ['required', 'uuid'],
            'target_scope' => ['required', 'in:all,group,device'],
            'target_id' => ['nullable', 'uuid'],
            'expires_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'stagger_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'public_base_url' => ['nullable', 'url'],
            'allow_downgrade' => ['nullable', 'boolean'],
        ]);

        if ($data['target_scope'] !== 'all' && empty($data['target_id'])) {
            return back()->withErrors(['agent_push_update' => 'Select a target device/group, or use scope "all".'])->withInput();
        }

        $release = AgentRelease::query()->findOrFail($data['release_id']);
        $expiresAt = now()->addHours((int) ($data['expires_hours'] ?? 24));
        $requestPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
        $publicBaseUrl = rtrim((string) ($data['public_base_url'] ?? $requestPublicBase), '/');
        if (app(PackageDeliveryService::class)->isLocalOnlyHost($publicBaseUrl)) {
            return back()->withErrors([
                'agent_push_update' => 'Update link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.',
            ])->withInput();
        }

        $downloadUrl = app(AgentReleaseLinkService::class)->buildSignedUrl($publicBaseUrl, 'agent.release.download', $expiresAt, [
            'releaseId' => $release->id,
            'tenant' => app(AgentReleaseLinkService::class)->releaseTenantRouteValue($release),
        ]);
        $priority = (int) ($data['priority'] ?? 100);
        $staggerSeconds = (int) ($data['stagger_seconds'] ?? 0);

        $payload = [
            'download_url' => $downloadUrl,
            'sha256' => strtolower((string) $release->sha256),
            'file_name' => $release->file_name,
            'release_id' => $release->id,
            'release_version' => $release->version,
        ];
        if (! \App\Services\Packages\PackageIntegrity::isValidSha256($payload['sha256'])) {
            return back()->withErrors(['agent_push_update' => 'This release has no valid SHA-256; agents would refuse the update. Re-upload or rebuild it.'])->withInput();
        }
        $payload = app(\App\Services\Packages\PackageIntegrity::class)->withSignature($payload, $payload['sha256'], (string) $payload['file_name']);

        // Never push an older release than a device runs (downgrades below 1.7.0 strand the device key), unless forced.
        $allowDowngrade = (bool) ($data['allow_downgrade'] ?? false);
        $skippedDowngrades = 0;
        $isDowngradeFor = fn (?string $deviceVersion): bool => ! $allowDowngrade
            && \App\Services\Agent\AgentVersionGuard::isDowngrade($deviceVersion, $release->version);
        if ($data['target_scope'] === 'device') {
            $target = Device::query()->findOrFail((string) $data['target_id']);
            if ($isDowngradeFor($target->agent_version)) {
                return back()->withErrors(['agent_push_update' => \App\Services\Agent\AgentVersionGuard::refusalMessage((string) $target->hostname, $target->agent_version, $release->version)])->withInput();
            }
        }

        $createdJobs = 0;
        $createdRuns = 0;

        if ($data['target_scope'] === 'all') {
            $deviceIds = Device::query()->get(['id', 'agent_version'])
                ->reject(function ($d) use ($isDowngradeFor, &$skippedDowngrades) {
                    $skip = $isDowngradeFor($d->agent_version);
                    $skippedDowngrades += $skip ? 1 : 0;

                    return $skip;
                })->pluck('id');
            $index = 0;
            foreach ($deviceIds as $deviceId) {
                $job = DmsJob::query()->create([
                    'id' => (string) Str::uuid(),
                    'job_type' => 'update_agent',
                    'status' => 'queued',
                    'priority' => $priority,
                    'payload' => $payload,
                    'target_type' => 'device',
                    'target_id' => $deviceId,
                    'created_by' => $request->user()?->id,
                ]);
                JobRun::query()->create([
                    'id' => (string) Str::uuid(),
                    'job_id' => $job->id,
                    'device_id' => $deviceId,
                    'status' => 'pending',
                    'next_retry_at' => $staggerSeconds > 0 ? now()->addSeconds($index * $staggerSeconds) : null,
                ]);
                $createdJobs++;
                $createdRuns++;
                $index++;
            }
        } elseif ($data['target_scope'] === 'group') {
            $targetId = (string) $data['target_id'];
            DeviceGroup::query()->findOrFail($targetId);

            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(),
                'job_type' => 'update_agent',
                'status' => 'queued',
                'priority' => $priority,
                'payload' => $payload,
                'target_type' => 'group',
                'target_id' => $targetId,
                'created_by' => $request->user()?->id,
            ]);
            $createdJobs++;

            $deviceIds = \DB::table('device_group_memberships')
                ->where('device_group_id', $targetId)
                ->pluck('device_id');
            $deviceIds = $deviceIds->reject(function ($id) use ($isDowngradeFor, &$skippedDowngrades) {
                $skip = $isDowngradeFor(Device::query()->whereKey($id)->value('agent_version'));
                $skippedDowngrades += $skip ? 1 : 0;

                return $skip;
            })->values();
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
        } else {
            $targetId = (string) $data['target_id'];
            Device::query()->findOrFail($targetId);
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(),
                'job_type' => 'update_agent',
                'status' => 'queued',
                'priority' => $priority,
                'payload' => $payload,
                'target_type' => 'device',
                'target_id' => $targetId,
                'created_by' => $request->user()?->id,
            ]);
            JobRun::query()->create([
                'id' => (string) Str::uuid(),
                'job_id' => $job->id,
                'device_id' => $targetId,
                'status' => 'pending',
            ]);
            $createdJobs++;
            $createdRuns++;
        }

        $auditLogger->log('agent.update.push.web', 'agent_release', $release->id, null, [
            'release_version' => $release->version,
            'target_scope' => $data['target_scope'],
            'target_id' => $data['target_id'] ?? null,
            'created_jobs' => $createdJobs,
            'created_runs' => $createdRuns,
            'expires_at' => $expiresAt->toIso8601String(),
        ], $request->user()?->id);

        $note = $skippedDowngrades > 0 ? " {$skippedDowngrades} device(s) already run a newer agent and were skipped (use Allow downgrade to force; unsupported below 1.7.0)." : '';

        return back()->with('status', "Agent update queued. Jobs: {$createdJobs}, runs: {$createdRuns}.".$note);
    }

    public function testAgentApiConnectivity(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'api_base_url' => ['required', 'url'],
        ]);

        $baseUrl = rtrim($data['api_base_url'], '/');
        $origin = preg_replace('#/api/v1$#', '', $baseUrl) ?: $baseUrl;
        $targets = [
            'health' => $origin.'/up',
            'keyset' => $baseUrl.'/device/keyset',
            'enroll' => $baseUrl.'/device/enroll',
        ];

        try {
            foreach ($targets as $url) {
                app(RemoteArtifactService::class)->assertRemoteArtifactUrlIsAllowed($url);
            }
        } catch (\RuntimeException $e) {
            return back()
                ->withErrors(['agent_connectivity' => $e->getMessage()])
                ->withInput();
        }

        $results = [];
        foreach ($targets as $name => $url) {
            $start = microtime(true);
            try {
                $response = Http::withOptions([
                    'allow_redirects' => false,
                ])->timeout(6)->acceptJson()->get($url);
                $elapsed = (int) round((microtime(true) - $start) * 1000);
                $results[$name] = [
                    'url' => $url,
                    'ok' => $response->status() < 500,
                    'status' => $response->status(),
                    'latency_ms' => $elapsed,
                ];
            } catch (\Throwable $e) {
                $elapsed = (int) round((microtime(true) - $start) * 1000);
                $results[$name] = [
                    'url' => $url,
                    'ok' => false,
                    'status' => 'error',
                    'latency_ms' => $elapsed,
                    'error' => $e->getMessage(),
                ];
            }
        }

        $allGood = collect($results)->every(fn ($r) => (bool) ($r['ok'] ?? false));
        $auditLogger->log('agent.connectivity.test.web', 'agent_delivery', $baseUrl, null, [
            'all_good' => $allGood,
            'results' => $results,
        ], $request->user()?->id);

        return back()
            ->with('agent_connectivity', [
                'api_base_url' => $baseUrl,
                'all_good' => $allGood,
                'results' => $results,
                'tested_at' => now()->toIso8601String(),
            ])
            ->with('status', $allGood ? 'Connectivity test passed.' : 'Connectivity test found issues.');
    }

    private function agentBackendStatusData(): array
    {
        $host = (string) config('dms.agent_backend.host', '127.0.0.1');
        $port = (int) config('dms.agent_backend.port', 8000);
        $workdir = $this->resolveAgentBackendWorkdir();
        $wrapperAvailable = $this->defaultAgentBackendWrapperStartCommand() !== null;

        $timeout = 1.2;
        $errno = 0;
        $errstr = '';
        $connection = @fsockopen($host, $port, $errno, $errstr, $timeout);
        $running = is_resource($connection);
        if ($running) {
            @fclose($connection);
        }
        $configured = $workdir !== null || $wrapperAvailable || $running;
        $error = null;
        if (! $running) {
            $error = trim($errstr) !== '' ? trim($errstr) : ('connect errno '.$errno);
            if (! $configured) {
                $error = 'No agent backend workdir discovered. Set AGENT_BACKEND_WORKDIR to a folder that contains app/main.py.';
            }
        }

        return [
            'configured' => $configured,
            'running' => $running,
            'host' => $host,
            'port' => $port,
            'workdir' => $workdir,
            'start_command' => (string) (trim((string) config('dms.agent_backend.start_command', '')) !== ''
                ? trim((string) config('dms.agent_backend.start_command', ''))
                : ($this->defaultAgentBackendWrapperStartCommand() ?? $this->defaultAgentBackendStartCommand())),
            'checked_at' => now()->toIso8601String(),
            'error' => $error,
        ];
    }

    private function resolveAgentBackendWorkdir(): ?string
    {
        $configured = trim((string) config('dms.agent_backend.workdir', ''));
        foreach ($this->agentBackendWorkdirCandidates($configured) as $candidate) {
            $resolved = realpath($candidate);
            $path = $resolved !== false ? $resolved : $candidate;
            if (! is_dir($path)) {
                continue;
            }

            return $path;
        }

        return null;
    }

    /**
     * @return array<int,string>
     */
    private function agentBackendWorkdirCandidates(string $configured): array
    {
        $base = rtrim(base_path(), DIRECTORY_SEPARATOR);
        $parent = rtrim(dirname($base), DIRECTORY_SEPARATOR);
        $candidates = [];

        if ($configured !== '') {
            $candidates[] = $configured;
        }

        $candidates[] = $base.DIRECTORY_SEPARATOR.'agent-backend';
        $candidates[] = $base.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'agent-backend';
        $candidates[] = $parent.DIRECTORY_SEPARATOR.'agent-backend';
        $candidates[] = $parent.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'agent-backend';

        if (DIRECTORY_SEPARATOR !== '\\') {
            $candidates[] = '/var/www/html/agent-backend';
            $candidates[] = '/var/www/html/backend/agent-backend';
            $candidates[] = '/var/www/agent-backend';
            $candidates[] = '/var/www/backend/agent-backend';
        }

        $unique = [];
        foreach ($candidates as $candidate) {
            $normalized = rtrim((string) $candidate, DIRECTORY_SEPARATOR);
            if ($normalized === '' || in_array($normalized, $unique, true)) {
                continue;
            }
            $unique[] = $normalized;
        }

        return $unique;
    }

    private function defaultAgentBackendWrapperStartCommand(): ?string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return null;
        }

        $wrapper = base_path('scripts/runtime/agent-backend.sh');
        if (! is_file($wrapper)) {
            return null;
        }

        return 'sh '.escapeshellarg($wrapper);
    }

    private function defaultAgentBackendStartCommand(): string
    {
        return 'python -m uvicorn app.main:app --host 127.0.0.1 --port 8000';
    }
}

<?php

namespace App\Http\Controllers\Web\Agent;

use App\Http\Controllers\Controller;
use App\Models\AgentRelease;
use App\Models\EnrollmentToken;
use App\Services\Agent\AgentReleaseLinkService;
use App\Services\Agent\AgentVersionGuard;
use App\Services\AgentBuildService;
use App\Services\AuditLogger;
use App\Services\Packages\PackageDeliveryService;
use App\Support\UploadFileName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AgentReleaseController extends Controller
{
    public function uploadAgentRelease(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            // A number the agent can report (1.14.0, 1.14.0.1, 1.13.0-profiles): free text such as "latest" made version gates refuse PCs.
            'version' => ['required', 'string', 'max:100', 'regex:/^\d{1,5}\.\d{1,5}\.\d{1,5}(\.\d{1,5})?([-+][0-9A-Za-z.-]{1,40})?$/'],
            'platform' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:255'],
            'installer' => ['required', 'file', 'max:307200', 'extensions:exe,msi,zip'],
        ], [
            'version.regex' => 'The version must look like 1.2.3 (numbers separated by dots), as the agent reports it. Nothing was uploaded.',
        ]);

        $file = $request->file('installer');
        $fileName = app(UploadFileName::class)->safeUploadFileName((string) $file->getClientOriginalName());
        $storagePath = $file->storeAs('agent-releases', Str::uuid().'_'.$fileName);
        $absolutePath = storage_path('app'.DIRECTORY_SEPARATOR.$storagePath);

        $release = AgentRelease::query()->create([
            'id' => (string) Str::uuid(),
            'version' => $data['version'],
            'platform' => $data['platform'] ?? 'windows-x64',
            'file_name' => $fileName,
            'storage_path' => $storagePath,
            'size_bytes' => filesize($absolutePath),
            'sha256' => hash_file('sha256', $absolutePath),
            'notes' => $data['notes'] ?? null,
            'is_active' => false,
            'uploaded_by' => $request->user()?->id,
        ]);

        $auditLogger->log('agent.release.upload.web', 'agent_release', $release->id, null, $release->toArray(), $request->user()?->id);

        return back()->with('status', 'Agent release uploaded.');
    }

    public function autoBuildAgentRelease(Request $request, AgentBuildService $buildService, AuditLogger $auditLogger): RedirectResponse
    {
        // The version is checked before any build starts: a wrong text used to launch a real (slow) dotnet publish that failed.
        $data = $request->validate([
            'version' => ['required', 'string', 'max:100', 'regex:/^\d{1,5}\.\d{1,5}\.\d{1,5}(\.\d{1,5})?$/'],
            'runtime' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'activate_after_build' => ['nullable', 'boolean'],
        ], [
            'version.regex' => 'The version must look like 1.2.3 (numbers separated by dots). No build was started.',
            'runtime.regex' => 'The runtime may only contain letters, numbers, dots, dashes and underscores (for example win-x64). No build was started.',
        ]);
        if (version_compare($data['version'], AgentVersionGuard::SOURCE_FEATURE_LEVEL, '<')) {
            return back()->withInput()->withErrors(['version' => 'The version must be '.AgentVersionGuard::SOURCE_FEATURE_LEVEL.' or higher: this build contains the current agent, and printing, imaging and Group Policy refuse PCs whose agent reports a lower number. No build was started.']);
        }

        try {
            $build = $buildService->build($data['version'], $data['runtime'] ?? 'win-x64');

            $relativeStorage = 'agent-releases/builds/'.$build['zip_name'];
            $targetPath = storage_path('app'.DIRECTORY_SEPARATOR.$relativeStorage);
            if (! is_dir(dirname($targetPath))) {
                mkdir(dirname($targetPath), 0775, true);
            }
            if ($build['zip_full_path'] !== $targetPath) {
                copy($build['zip_full_path'], $targetPath);
            }

            $release = AgentRelease::query()->create([
                'id' => (string) Str::uuid(),
                'version' => $data['version'],
                'platform' => 'windows-x64',
                'file_name' => $build['zip_name'],
                'storage_path' => $relativeStorage,
                'size_bytes' => $build['size_bytes'],
                'sha256' => $build['sha256'],
                'notes' => AgentBuildService::releaseNote('Auto-built via dashboard', $build),
                'signed_thumbprint' => $build['signed_thumbprint'] ?? null,
                'is_active' => false,
                'uploaded_by' => $request->user()?->id,
            ]);

            // An unticked checkbox sends nothing: that means "do not activate" (it used to activate anyway).
            if ($request->boolean('activate_after_build')) {
                AgentRelease::query()->where('id', '!=', $release->id)->update(['is_active' => false]);
                $release->update(['is_active' => true]);
            }

            $auditLogger->log('agent.release.autobuild.web', 'agent_release', $release->id, null, [
                'file_name' => $release->file_name,
                'sha256' => $release->sha256,
                'signed_thumbprint' => $release->signed_thumbprint,
                'source_commit' => $build['source_commit'] ?? null,
                'source_dirty' => $build['source_dirty'] ?? null,
                'source_warning' => $build['source_warning'] ?? null,
            ], $request->user()?->id);

            return back()->with('status', 'Agent auto-build succeeded and release created: '.$release->file_name)
                ->with('agent_build_log', $build['log']);
        } catch (\Throwable $e) {
            $message = 'The agent build failed. Open the technical details below the form for the cause.';
            if (str_contains(strtolower($e->getMessage()), 'not enough space on the disk')) {
                $message .= ' The server disk is full: free space on the disk that holds storage/ and the agent source.';
            }

            // The raw tool output (paths, stack text) goes into a collapsible block, never into the main message.
            return back()->withErrors(['agent_build' => $message])
                ->with('agent_build_error_details', mb_substr((string) $e->getMessage(), 0, 6000));
        }
    }

    public function activateAgentRelease(Request $request, string $releaseId, AuditLogger $auditLogger): RedirectResponse
    {
        $release = AgentRelease::query()->findOrFail($releaseId);
        // Others off, this one on, both in the database: switching all off and then saving the model skipped the save when it
        // was already active (nothing changed on the model), so activating the active release left none active.
        AgentRelease::query()->where('id', '!=', $release->id)->update(['is_active' => false]);
        AgentRelease::query()->whereKey($release->id)->update(['is_active' => true]);
        $release->refresh();

        $auditLogger->log('agent.release.activate.web', 'agent_release', $release->id, null, $release->toArray(), $request->user()?->id);

        return back()->with('status', 'Active agent release updated.');
    }

    public function deleteAgentRelease(Request $request, string $releaseId, AuditLogger $auditLogger): RedirectResponse
    {
        $release = AgentRelease::query()->findOrFail($releaseId);

        if ($release->is_active) {
            return back()->withErrors([
                'agent_release_delete' => 'Cannot delete active release. Activate another release first.',
            ]);
        }

        $absolutePath = storage_path('app'.DIRECTORY_SEPARATOR.$release->storage_path);
        $before = $release->toArray();
        $removedRepoArtifacts = 0;

        try {
            if (is_file($absolutePath)) {
                @unlink($absolutePath);
            }

            // For auto-build artifacts, also remove matching folders in agent repo dist/
            // so dashboard deletions reclaim repository disk space too.
            $removedRepoArtifacts = $this->cleanupAgentRepoArtifacts($release->file_name);
        } catch (\Throwable $e) {
            return back()->withErrors([
                'agent_release_delete' => 'Release record exists but file delete failed: '.$e->getMessage(),
            ]);
        }

        $release->delete();

        $auditLogger->log('agent.release.delete.web', 'agent_release', $releaseId, $before, [
            'removed_repo_artifacts' => $removedRepoArtifacts,
        ], $request->user()?->id);

        $suffix = $removedRepoArtifacts > 0
            ? " Also removed {$removedRepoArtifacts} local build artifact folder(s) from agent repo."
            : '';

        return back()->with('status', 'Release deleted.'.$suffix);
    }

    public function generateAgentInstaller(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'release_id' => ['required', 'uuid'],
            'expires_hours' => ['nullable', 'integer', 'min:1', 'max:87600'],
            'api_base_url' => ['nullable', 'url'],
            'public_base_url' => ['nullable', 'url'],
            'install_mode' => ['nullable', Rule::in(['silent', 'gui'])],
            'lab_allow_http' => ['nullable', 'boolean'],
        ]);

        try {
            $bundle = $this->buildAgentInstallerBundle($request, $data, $auditLogger);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['agent_generate' => $e->getMessage()])->withInput();
        }

        return back()->with('agent_generated', $bundle)->with('status', 'Installer links generated.');
    }

    public function generateAgentInstallerJson(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $data = $request->validate([
            'release_id' => ['required', 'uuid'],
            'expires_hours' => ['nullable', 'integer', 'min:1', 'max:87600'],
            'api_base_url' => ['nullable', 'url'],
            'public_base_url' => ['nullable', 'url'],
            'install_mode' => ['nullable', Rule::in(['silent', 'gui'])],
            'lab_allow_http' => ['nullable', 'boolean'],
        ]);

        try {
            $bundle = $this->buildAgentInstallerBundle($request, $data, $auditLogger);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Installer links generated.',
            'bundle' => $bundle,
        ]);
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function buildAgentInstallerBundle(Request $request, array $data, AuditLogger $auditLogger): array
    {
        // Refused, not silently built: an agent installed without the trust root has no command keys and can never run a job.
        if (app(\App\Services\Trust\TrustRootService::class)->active() === null) {
            throw new \InvalidArgumentException('No agent trust root exists on this server, so an installer built now would install an agent that can never run a job (E_SIG_UNKNOWN_KID). Create the trust root first (Settings, Certificates and trust, Create the agent trust root; or run php artisan dms:trust-root ensure on the server), then build the installer again.');
        }

        $release = AgentRelease::query()->findOrFail((string) $data['release_id']);
        $expiresAt = now()->addHours((int) ($data['expires_hours'] ?? 24));
        $requestPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
        $requestApiBase = $requestPublicBase.'/api/v1';
        $apiBaseUrl = rtrim((string) ($data['api_base_url'] ?? $requestApiBase), '/');
        $publicBaseUrl = rtrim((string) ($data['public_base_url'] ?? preg_replace('#/api/v1$#', '', $apiBaseUrl)), '/');

        if (app(PackageDeliveryService::class)->isLocalOnlyHost($publicBaseUrl) || app(PackageDeliveryService::class)->isLocalOnlyHost($apiBaseUrl)) {
            throw new \InvalidArgumentException('Install link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.');
        }

        $installMode = strtolower((string) ($data['install_mode'] ?? 'silent'));
        if (! in_array($installMode, ['silent', 'gui'], true)) {
            $installMode = 'silent';
        }

        // The hardened agent refuses plain HTTP to a remote server (commands and tokens would cross the network unencrypted).
        // Generating such an installer silently produced an agent that never connects; now it is refused with an explanation,
        // unless the operator explicitly chooses the lab-only override, which the install script then applies on the PC.
        $labAllowHttp = (bool) ($data['lab_allow_http'] ?? false);
        if (str_starts_with(strtolower($apiBaseUrl), 'http://') && ! $labAllowHttp) {
            throw new \InvalidArgumentException('The server address is plain HTTP ('.$apiBaseUrl.'). The DMS agent refuses plain HTTP so commands and tokens are never sent unencrypted, so this installer would install an agent that never connects. Use an https:// address (Settings > Certificates and trust), or for a lab only tick "Lab only: allow plain HTTP".');
        }

        $rawToken = Str::random(64);
        $token = EnrollmentToken::query()->create([
            'id' => (string) Str::uuid(),
            'token_hash' => hash('sha256', $rawToken),
            'expires_at' => $expiresAt,
            'created_by' => $request->user()?->id,
        ]);

        $downloadUrl = app(AgentReleaseLinkService::class)->buildSignedUrl($publicBaseUrl, 'agent.release.download', $expiresAt, [
            'releaseId' => $release->id,
            'tenant' => app(AgentReleaseLinkService::class)->releaseTenantRouteValue($release),
        ]);
        $scriptUrl = app(AgentReleaseLinkService::class)->buildSignedUrl($publicBaseUrl, 'agent.release.script', $expiresAt, [
            'releaseId' => $release->id,
            'token' => $rawToken,
            'api_base_url' => $apiBaseUrl,
            'install_mode' => $installMode,
            'lab_allow_http' => $labAllowHttp ? 1 : 0,
            'tenant' => app(AgentReleaseLinkService::class)->releaseTenantRouteValue($release),
        ]);
        $launcherUrl = app(AgentReleaseLinkService::class)->buildSignedUrl($publicBaseUrl, 'agent.release.launcher', $expiresAt, [
            'releaseId' => $release->id,
            'token' => $rawToken,
            'api_base_url' => $apiBaseUrl,
            'install_mode' => $installMode,
            'lab_allow_http' => $labAllowHttp ? 1 : 0,
            'tenant' => app(AgentReleaseLinkService::class)->releaseTenantRouteValue($release),
        ]);
        $auditLogger->log('agent.release.generate_installer.web', 'agent_release', $release->id, null, [
            'expires_at' => $expiresAt->toIso8601String(),
            'token_id' => $token->id,
            'lab_allow_http' => $labAllowHttp,
        ], $request->user()?->id);

        // A new PC does not trust the DMS internal CA: the download checks the server against the pinned DMS root (InstallerTls).
        $tlsPreamble = str_replace("'", "''", app(\App\Services\Agent\InstallerTls::class)->preamble());
        $copyCommand = "powershell -NoProfile -ExecutionPolicy Bypass -Command '{$tlsPreamble} \$scriptPath = Join-Path \$env:TEMP ''install-dms-agent.ps1''; Invoke-WebRequest -UseBasicParsing ''{$scriptUrl}'' -OutFile \$scriptPath; Start-Process -FilePath ''powershell.exe'' -Verb RunAs -ArgumentList @(''-NoProfile'',''-ExecutionPolicy'',''Bypass'',''-File'',\$scriptPath)'";
        $cmdScript = app(AgentReleaseLinkService::class)->buildAgentInstallLauncherScript($scriptUrl, app(\App\Services\Agent\InstallerTls::class)->preamble());
        $certificateWarning = app(\App\Services\Agent\InstallerTls::class)->coverageProblem($apiBaseUrl)
            ?? app(\App\Services\Agent\InstallerTls::class)->coverageProblem($publicBaseUrl);

        return [
            'expires_at' => $expiresAt->toIso8601String(),
            'download_url' => $downloadUrl,
            'script_url' => $scriptUrl,
            'launcher_url' => $launcherUrl,
            'copy_command' => $copyCommand,
            'cmd_script' => $cmdScript,
            'install_mode' => $installMode,
            'token' => $rawToken,
            'api_base_url' => $apiBaseUrl,
            'public_base_url' => $publicBaseUrl,
            'lab_allow_http' => $labAllowHttp,
            'release_id' => $release->id,
            'release_version' => $release->version,
            // Trust material for installer config (DMSCFG: TrustRootPublicKey, TrustRootKid, CaCertificatePem, PackageSha256).
            'installer_config' => app(\App\Services\Trust\TrustRootService::class)->installerConfig((string) $release->sha256),
            // The address is not in the server certificate: the agent would install and never connect.
            'certificate_warning' => $certificateWarning,
        ];
    }

    private function cleanupAgentRepoArtifacts(string $fileName): int
    {
        // Expected auto-build file format: dms-agent-{version}-{runtime}-{buildId}.zip
        if (! preg_match('/^dms-agent-(.+)-([^-]+)-([0-9a-f]{8})\.zip$/i', $fileName, $parts)) {
            return 0;
        }

        $version = $parts[1];
        $runtime = $parts[2];
        $buildId = $parts[3];

        $agentRoot = $this->resolveAgentBuildRepoRoot();
        if ($agentRoot === null) {
            return 0;
        }

        $agentDistRoot = $agentRoot.DIRECTORY_SEPARATOR.'dist';
        if (! is_dir($agentDistRoot)) {
            return 0;
        }

        $targets = [
            $agentDistRoot.DIRECTORY_SEPARATOR."agent-build-{$version}-{$runtime}-{$buildId}",
            $agentDistRoot.DIRECTORY_SEPARATOR."bundle-{$version}-{$runtime}-{$buildId}",
        ];

        $removed = 0;
        foreach ($targets as $target) {
            if (! is_dir($target)) {
                continue;
            }

            $this->deleteDirectoryRecursive($target);
            $removed++;
        }

        return $removed;
    }

    private function resolveAgentBuildRepoRoot(): ?string
    {
        $configured = trim((string) config('dms.agent_build_repo_path', ''));
        $candidates = [];
        if ($configured !== '') {
            $candidates[] = $configured;
        }

        $repoRoot = realpath(base_path('..')) ?: dirname(base_path());
        $candidates[] = $repoRoot.DIRECTORY_SEPARATOR.'agent';
        $candidates[] = base_path('agent');
        $candidates[] = '/var/www/agent';

        foreach ($candidates as $candidate) {
            $resolved = realpath($candidate);
            $path = $resolved !== false ? $resolved : $candidate;
            if (is_dir($path)) {
                return $path;
            }
        }

        return null;
    }

    private function deleteDirectoryRecursive(string $path): void
    {
        $items = @scandir($path);
        if ($items === false) {
            throw new \RuntimeException('Unable to read directory: '.$path);
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $full = $path.DIRECTORY_SEPARATOR.$item;
            if (is_dir($full) && ! is_link($full)) {
                $this->deleteDirectoryRecursive($full);
            } else {
                if (! @unlink($full)) {
                    throw new \RuntimeException('Unable to delete file: '.$full);
                }
            }
        }

        if (! @rmdir($path)) {
            throw new \RuntimeException('Unable to delete directory: '.$path);
        }
    }
}

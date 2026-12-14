<?php

namespace App\Console\Commands;

use App\Models\AgentRelease;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Agent\AgentReleaseLinkService;
use App\Services\Agent\AgentVersionGuard;
use App\Services\AgentBuildService;
use App\Services\AuditLogger;
use App\Services\Packages\PackageDeliveryService;
use App\Services\Packages\PackageIntegrity;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Host-operator equivalent of the Agent page's "Build and Register" and "Push agent update" (single device), for servers where the operator works
 * on the console. Same build service, signed download link, SHA-256 check and package signature as the web actions; every step is audited.
 */
class AgentReleaseCommand extends Command
{
    protected $signature = 'dms:agent:release
        {action : build | push | list}
        {version? : build: the version to build (e.g. 1.7.0)}
        {--runtime=win-x64 : build: .NET runtime identifier}
        {--no-activate : build: register without making it the active release}
        {--release= : push: release id (default: the active release)}
        {--device= : push: device id or host name}
        {--base-url= : push: public base URL agents use to download (not localhost)}
        {--expires-hours=24 : push: how long the signed download link is valid}
        {--allow-downgrade : push: queue a release older than the device runs (unsupported below 1.7.0: the device loses its key)}';

    protected $description = 'Build and register an agent release, or push one to a device (host operator / platform.admin; audited).';

    public function handle(AgentBuildService $builder, AuditLogger $audit): int
    {
        return match ((string) $this->argument('action')) {
            'build' => $this->build($builder, $audit),
            'push' => $this->push($audit),
            'list' => $this->listReleases(),
            default => $this->failWith('Unknown action. Use build, push or list.'),
        };
    }

    private function build(AgentBuildService $builder, AuditLogger $audit): int
    {
        $version = trim((string) $this->argument('version'));
        if ($version === '' || strlen($version) > 100) {
            return $this->failWith('Give the version to build, e.g. dms:agent:release build 1.7.0');
        }
        // Same rule as the dashboard build: this command compiles the agent source of this DMS release, so a lower number would make
        // printing, imaging and Group Policy refuse every PC that installs it (TESTPC reported 1.0.0 on 2026-12-11).
        if (! preg_match('/^\d{1,5}\.\d{1,5}\.\d{1,5}(\.\d{1,5})?$/', $version)) {
            return $this->failWith('The version must look like 1.2.3 (numbers separated by dots). No build was started.');
        }
        if (version_compare($version, AgentVersionGuard::SOURCE_FEATURE_LEVEL, '<')) {
            return $this->failWith('The version must be '.AgentVersionGuard::SOURCE_FEATURE_LEVEL.' or higher: this build contains the current agent. No build was started.');
        }

        $this->info("Building agent {$version} ...");
        $build = $builder->build($version, (string) $this->option('runtime'));
        $this->line((string) ($build['source_summary'] ?? 'Agent source: unknown'));
        if (! empty($build['source_warning'])) {
            $this->warn('WARNING: '.$build['source_warning']);
        }

        $relative = 'agent-releases/builds/'.$build['zip_name'];
        $target = storage_path('app'.DIRECTORY_SEPARATOR.$relative);
        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        if ($build['zip_full_path'] !== $target) {
            copy($build['zip_full_path'], $target);
        }

        $release = AgentRelease::query()->create([
            'id' => (string) Str::uuid(),
            'version' => $version,
            'platform' => 'windows-x64',
            'file_name' => $build['zip_name'],
            'storage_path' => $relative,
            'size_bytes' => $build['size_bytes'],
            'sha256' => $build['sha256'],
            'notes' => AgentBuildService::releaseNote('Built with dms:agent:release', $build),
            'signed_thumbprint' => $build['signed_thumbprint'] ?? null,
            'is_active' => false,
        ]);
        if (! $this->option('no-activate')) {
            AgentRelease::query()->where('id', '!=', $release->id)->update(['is_active' => false]);
            $release->update(['is_active' => true]);
        }

        $audit->log('agent.release.build.cli', 'agent_release', $release->id, null, [
            'version' => $version, 'sha256' => $release->sha256, 'activated' => ! $this->option('no-activate'),
            'source_commit' => $build['source_commit'] ?? null, 'source_dirty' => $build['source_dirty'] ?? null,
            'source_warning' => $build['source_warning'] ?? null,
        ]);
        $this->info("Registered {$release->version} ({$release->file_name}, {$release->size_bytes} bytes)");
        $this->line("SHA-256: {$release->sha256}");
        $this->line("Release id: {$release->id}");

        return self::SUCCESS;
    }

    private function push(AuditLogger $audit): int
    {
        $release = $this->option('release')
            ? (Str::isUuid((string) $this->option('release')) ? AgentRelease::query()->find((string) $this->option('release')) : null)
            : AgentRelease::query()->where('is_active', true)->first();
        if ($release === null) {
            return $this->failWith('No such release (and no active release).');
        }
        if (! PackageIntegrity::isValidSha256((string) $release->sha256)) {
            return $this->failWith('This release has no valid SHA-256; agents would refuse the update. Rebuild it.');
        }

        $needle = trim((string) $this->option('device'));
        // Compare the id only with a UUID: PostgreSQL refuses "TESTPC" for a uuid column (SQLite in the tests did not mind).
        $device = $needle === '' ? null : (Str::isUuid($needle)
            ? Device::query()->where('id', $needle)->first()
            : Device::query()->where('hostname', $needle)->first());
        if ($device === null) {
            return $this->failWith('Give --device=<device id or host name> of an enrolled device.');
        }

        if (! $this->option('allow-downgrade') && AgentVersionGuard::isDowngrade($device->agent_version, $release->version)) {
            $audit->log('agent.update.push.refused_downgrade', 'agent_release', $release->id, null, [
                'device_id' => $device->id, 'device_version' => $device->agent_version, 'release_version' => $release->version,
            ]);

            return $this->failWith(AgentVersionGuard::refusalMessage($device->hostname, $device->agent_version, $release->version));
        }

        $baseUrl = rtrim(trim((string) $this->option('base-url')), '/');
        if ($baseUrl === '' || ! filter_var($baseUrl, FILTER_VALIDATE_URL) || app(PackageDeliveryService::class)->isLocalOnlyHost($baseUrl)) {
            return $this->failWith('Give --base-url with a LAN IP or DNS name that the PC can reach (not localhost).');
        }

        $hours = max(1, min(168, (int) $this->option('expires-hours')));
        $links = app(AgentReleaseLinkService::class);

        // The job belongs to the device's organisation (fail-closed tenancy): create it inside that context.
        $jobId = Tenancy::runForTenant((string) $device->tenant_id, function () use ($release, $device, $baseUrl, $hours, $links) {
            $downloadUrl = $links->buildSignedUrl($baseUrl, 'agent.release.download', now()->addHours($hours), [
                'releaseId' => $release->id,
                'tenant' => $links->releaseTenantRouteValue($release),
            ]);
            $payload = [
                'download_url' => $downloadUrl,
                'sha256' => strtolower((string) $release->sha256),
                'file_name' => $release->file_name,
                'release_id' => $release->id,
                'release_version' => $release->version,
            ];
            $payload = app(PackageIntegrity::class)->withSignature($payload, $payload['sha256'], (string) $payload['file_name']);

            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(),
                'job_type' => 'update_agent',
                'status' => 'queued',
                'priority' => 100,
                'payload' => $payload,
                'target_type' => 'device',
                'target_id' => $device->id,
                'created_by' => null,
            ]);
            JobRun::query()->create([
                'id' => (string) Str::uuid(),
                'job_id' => $job->id,
                'device_id' => $device->id,
                'status' => 'pending',
            ]);

            return $job->id;
        });

        $audit->log('agent.update.push.cli', 'agent_release', $release->id, null, [
            'device_id' => $device->id, 'job_id' => $jobId, 'version' => $release->version, 'base_url' => $baseUrl,
        ]);
        $this->info("Queued agent {$release->version} for {$device->hostname} (job {$jobId}). The agent picks it up at its next check-in.");

        return self::SUCCESS;
    }

    private function listReleases(): int
    {
        $rows = AgentRelease::query()->orderByDesc('created_at')->limit(10)->get()
            ->map(fn (AgentRelease $r) => [$r->version, $r->is_active ? 'yes' : '', substr((string) $r->sha256, 0, 16).'…', (string) $r->created_at, $r->id])
            ->all();
        $this->table(['Version', 'Active', 'SHA-256', 'Created', 'Id'], $rows);

        return self::SUCCESS;
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}

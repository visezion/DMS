<?php

namespace App\Services\Protection;

use App\Models\ProtectionEngineRelease;
use App\Models\Tenant;
use App\Services\AuditLogger;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Keeps an engine release ready without anyone uploading one: this server builds the engine from its own source
 * (EngineBuildService), registers it for every organization and makes it the active stable release when that is safe.
 *
 * When it builds:
 *   - on request (the "Build now" button), within a minute, by the scheduler (`dms:protection:engine-build --if-needed`); without a
 *     running scheduler the button builds straight away;
 *   - by itself when an organization has no release of the engine version in the source (first start, or after an upgrade brought a
 *     newer engine). A failed automatic build is retried after FAILURE_BACKOFF_SECONDS, never in a loop.
 *
 * When it activates (per organization, stable channel, windows-x64):
 *   - when no release is active, or the active one was also built by this server and is older.
 *   - A package somebody uploaded (for example one with the test-signed kernel driver) stays active; the new build waits as a draft
 *     and the page offers to activate it.
 * Activating only decides which version "Install on PCs" uses: it never installs anything on a PC.
 *
 * The state (requested, running, succeeded, failed, with a short log) lives in the cache so the page in the web container can show what
 * the scheduler container is doing.
 */
class EngineAutoSetup
{
    public const STATE_KEY = 'protection:engine-build:state';
    public const LOCK_KEY = 'protection:engine-build:lock';
    public const CHANNEL = 'stable';
    public const FAILURE_BACKOFF_SECONDS = 21600;
    public const STALE_RUNNING_SECONDS = 3600;
    public const LOG_LIMIT = 6000;

    public function __construct(
        private readonly EngineBuildService $builder,
        private readonly EngineReleaseService $releases,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @return array{status:string,version:?string,message:?string,log:?string,requested_at:?int,started_at:?int,finished_at:?int,requested_by:?int,activated:bool}
     */
    public function state(): array
    {
        $state = Cache::get(self::STATE_KEY);
        $state = is_array($state) ? $state : [];
        $state += ['status' => 'idle', 'version' => null, 'message' => null, 'log' => null, 'requested_at' => null, 'started_at' => null, 'finished_at' => null, 'requested_by' => null, 'activated' => false];
        // A build whose process was killed (container restart) would say "running" forever.
        if ($state['status'] === 'running' && is_int($state['started_at']) && time() - $state['started_at'] > self::STALE_RUNNING_SECONDS) {
            $state['status'] = 'failed';
            $state['message'] = 'The last build did not finish (the server was restarted while it ran). Build again.';
        }

        return $state;
    }

    /** Asks for a build; the scheduler starts it within a minute. Returns false when one is already queued or running. */
    public function request(?int $userId): bool
    {
        $state = $this->state();
        if (in_array($state['status'], ['requested', 'running'], true)) {
            return false;
        }
        $this->saveState(['status' => 'requested', 'version' => $this->builder->sourceVersion(), 'message' => null, 'log' => null, 'requested_at' => time(), 'started_at' => null, 'finished_at' => null, 'requested_by' => $userId, 'activated' => false]);

        return true;
    }

    /** Is the scheduler running (its heartbeat file is fresh)? Without it a requested build would never start. */
    public function schedulerAlive(): bool
    {
        $file = storage_path('runtime'.DIRECTORY_SEPARATOR.'scheduler-heartbeat');
        $beat = is_file($file) ? (int) trim((string) @file_get_contents($file)) : 0;

        return $beat > 0 && time() - $beat < 180;
    }

    /**
     * Should the scheduler build now? Yes when somebody asked, or when an organization has no release of the source's engine version
     * (unless the last automatic build of that version failed recently).
     */
    public function needed(): bool
    {
        $state = $this->state();
        if ($state['status'] === 'requested') {
            return true;
        }
        if ($state['status'] === 'running') {
            return false;
        }
        $version = $this->builder->sourceVersion();
        if ($version === null || ! $this->builder->availability()['ok']) {
            return false;
        }
        if ($state['status'] === 'failed' && $state['version'] === $version && is_int($state['finished_at'])
            && time() - $state['finished_at'] < self::FAILURE_BACKOFF_SECONDS) {
            return false;
        }

        return $this->tenantsMissing($version) !== [];
    }

    /**
     * Builds once and registers the package for every organization that does not have this version yet (all of them when $force).
     *
     * @return array{status:string,version:?string,registered:int,activated:int,message:string}
     */
    public function run(bool $force = false): array
    {
        $lock = Cache::lock(self::LOCK_KEY, self::STALE_RUNNING_SECONDS);
        if (! $lock->get()) {
            return ['status' => 'busy', 'version' => null, 'registered' => 0, 'activated' => 0, 'message' => 'A build is already running.'];
        }

        $previous = $this->state();
        $requestedBy = is_int($previous['requested_by']) ? $previous['requested_by'] : null;
        $version = $this->builder->sourceVersion();
        $this->saveState(['status' => 'running', 'version' => $version, 'message' => null, 'log' => null, 'requested_at' => $previous['requested_at'], 'started_at' => time(), 'finished_at' => null, 'requested_by' => $requestedBy, 'activated' => false]);
        $built = null;

        try {
            $built = $this->builder->build();
            $version = $built['version'];
            $tenants = $force || $previous['status'] === 'requested' ? $this->activeTenants() : $this->tenantsMissing($version);
            $registered = 0;
            $activated = 0;
            foreach ($tenants as $tenant) {
                [$didRegister, $didActivate] = Tenancy::runForTenant($tenant, fn () => $this->registerForCurrentTenant($built, $requestedBy));
                $registered += $didRegister ? 1 : 0;
                $activated += $didActivate ? 1 : 0;
            }
            $message = $registered > 0
                ? 'Engine "'.$version.'" was built and registered'.($activated > 0 ? ' and is now active.' : ' as a draft (an uploaded package stays active: activate the new one when you want it).')
                : 'Engine "'.$version.'" was built; it was already registered.';
            $this->saveState(['status' => 'succeeded', 'version' => $version, 'message' => $message, 'log' => $this->clip($built['log']), 'requested_at' => $previous['requested_at'], 'started_at' => $this->state()['started_at'], 'finished_at' => time(), 'requested_by' => $requestedBy, 'activated' => $activated > 0]);
            $this->handToStorageOwner();

            return ['status' => 'succeeded', 'version' => $version, 'registered' => $registered, 'activated' => $activated, 'message' => $message];
        } catch (Throwable $e) {
            $message = 'The engine build failed. Open the technical details for the cause.';
            if (str_contains(strtolower($e->getMessage()), 'no space left') || str_contains(strtolower($e->getMessage()), 'not enough space')) {
                $message = 'The engine build failed: the server disk is full. Free space on the disk that holds storage/.';
            }
            $this->saveState(['status' => 'failed', 'version' => $version, 'message' => $message, 'log' => $this->clip($e->getMessage()), 'requested_at' => $previous['requested_at'], 'started_at' => $this->state()['started_at'], 'finished_at' => time(), 'requested_by' => $requestedBy, 'activated' => false]);
            try {
                Tenancy::runAsPlatform(fn () => $this->audit->log('protection.release.build_failed', 'protection_engine_release', 'engine-build-'.($version ?? 'unknown'), null, ['version' => $version, 'error' => $this->clip(mb_substr($e->getMessage(), 0, 500))], $requestedBy));
            } catch (Throwable) {
                // The failure is already on the page; a failing audit write must not hide it.
            }

            return ['status' => 'failed', 'version' => $version, 'registered' => 0, 'activated' => 0, 'message' => $message];
        } finally {
            if (is_array($built)) {
                $this->builder->discard($built['zip_path']);
            }
            $lock->release();
        }
    }

    /**
     * Registers the built package for the organization of the current tenant context and activates it when that is safe.
     *
     * @param  array{zip_path:string,version:string,signed_thumbprint:?string}  $built
     * @return array{0:bool,1:bool} [registered, activated]
     */
    private function registerForCurrentTenant(array $built, ?int $userId): array
    {
        $existing = ProtectionEngineRelease::query()
            ->where('version', $built['version'])->where('channel', self::CHANNEL)->where('platform', EngineBuildService::PLATFORM)
            ->first();
        if ($existing !== null) {
            return [false, false];
        }

        $release = $this->releases->registerServerBuild($built['zip_path'], [
            'version' => $built['version'],
            'channel' => self::CHANNEL,
            'platform' => EngineBuildService::PLATFORM,
            'notes' => 'Built by this DMS server from its own engine source. '.($built['signed_thumbprint'] ? 'Signed with the code-signing certificate "'.$built['signed_thumbprint'].'".' : 'Not signed.').' No kernel driver.',
        ], $userId);

        $active = ProtectionEngineRelease::query()
            ->where('channel', self::CHANNEL)->where('platform', EngineBuildService::PLATFORM)
            ->where('status', ProtectionEngineRelease::STATUS_ACTIVE)
            ->where('id', '!=', $release->id)
            ->first();
        $activate = $active === null
            || ($active->origin === EngineReleaseService::ORIGIN_SERVER_BUILD && version_compare($built['version'], (string) $active->version, '>'));
        if ($activate) {
            $this->releases->activate($release, $userId);
        }

        return [true, $activate];
    }

    /** @return list<Tenant> */
    private function activeTenants(): array
    {
        return Tenant::query()->where('status', 'active')->orderBy('created_at')->get()->all();
    }

    /** @return list<Tenant> organizations without a release of this version on the stable channel */
    private function tenantsMissing(string $version): array
    {
        $have = Tenancy::runAsPlatform(fn () => ProtectionEngineRelease::query()
            ->where('version', $version)->where('channel', self::CHANNEL)->where('platform', EngineBuildService::PLATFORM)
            ->pluck('tenant_id')->filter()->map(fn ($id) => (string) $id)->all());

        return array_values(array_filter($this->activeTenants(), fn (Tenant $tenant) => ! in_array((string) $tenant->id, $have, true)));
    }

    /** @param  array<string,mixed>  $state */
    private function saveState(array $state): void
    {
        Cache::forever(self::STATE_KEY, $state);
    }

    private function clip(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        // Absolute paths of the server are replaced by their last two parts: enough to find the file, without the server's layout.
        $text = (string) preg_replace_callback('#(?:[A-Za-z]:)?[\\\\/](?:[^\\\\/\s"\']+[\\\\/]){2,}([^\\\\/\s"\']+[\\\\/][^\\\\/\s"\']+)#', fn ($m) => '.../'.str_replace('\\', '/', $m[1]), $text);

        return mb_strlen($text) > self::LOG_LIMIT ? '...'.mb_substr($text, -self::LOG_LIMIT) : $text;
    }

    /** The scheduler container runs as root: hand the new release files to the owner of storage/app (as the winget index does). */
    private function handToStorageOwner(): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $owner = @fileowner(storage_path('app'));
        $group = @filegroup(storage_path('app'));
        if (! is_int($owner) || $owner === 0) {
            return;
        }
        foreach ([EngineReleaseService::STORAGE_DIR, EngineBuildService::WORK_DIR] as $dir) {
            $root = storage_path('app'.DIRECTORY_SEPARATOR.$dir);
            if (! is_dir($root)) {
                continue;
            }
            $paths = [$root];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $item) {
                $paths[] = $item->getPathname();
            }
            foreach ($paths as $path) {
                @chown($path, $owner);
                if (is_int($group)) {
                    @chgrp($path, $group);
                }
            }
        }
    }
}

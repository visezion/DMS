<?php

namespace App\Services\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Services\AuditLogger;
use App\Services\Packages\PackagePayloadBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Protection engine releases: upload/registration, lifecycle (draft -> active -> retired) and the signed,
 * time-limited artifact links carried by `protection_engine_install` jobs. Storage and link signing follow
 * the existing agent release approach (local disk, `signed:relative` download route).
 */
class EngineReleaseService
{
    public const STORAGE_DIR = 'protection-engine-releases';
    public const CHANNELS = ['stable', 'beta', 'canary'];
    public const PLATFORMS = ['windows-x64', 'windows-arm64'];
    public const DOWNLOAD_ROUTE = 'protection.engine.release.download';
    public const MAX_UPLOAD_KB = 307200;

    /** Where a release came from (protection_engine_releases.origin). Only server builds are replaced by newer server builds on their own. */
    public const ORIGIN_UPLOAD = 'upload';
    public const ORIGIN_REGISTERED = 'registered';
    public const ORIGIN_SERVER_BUILD = 'server_build';

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /**
     * @param  array<string,mixed>  $meta  version, channel?, platform?, notes?
     */
    public function registerUpload(UploadedFile $file, array $meta, ?int $userId): ProtectionEngineRelease
    {
        $meta = $this->validateMeta($meta);
        $safeName = $this->safeFileName($file->getClientOriginalName());
        $relative = $file->storeAs(self::STORAGE_DIR, Str::orderedUuid().'_'.$safeName, 'local');
        if (! is_string($relative) || $relative === '') {
            throw ProtectionException::rule('artifact_store_failed', 'The release artifact could not be stored.', 500);
        }

        return $this->createRelease($meta, $safeName, $relative, $userId, 'upload');
    }

    /**
     * Registers a file that already exists below storage/app/protection-engine-releases (for example copied there
     * by a build pipeline). The hash and size are always computed by the server, never taken from the request.
     *
     * @param  array<string,mixed>  $meta
     */
    public function registerExisting(string $relativePath, array $meta, ?int $userId): ProtectionEngineRelease
    {
        $meta = $this->validateMeta($meta);
        $relative = $this->assertStoragePath($relativePath);

        return $this->createRelease($meta, basename($relative), $relative, $userId, 'registered');
    }

    /**
     * Registers an engine package this server built itself (EngineBuildService). The zip is copied into the release directory
     * (every organisation gets its own copy, so deleting one release never removes another's file) and registered like any
     * other package: the server computes its hash and size again, and reads a bundled driver manifest if there is one.
     *
     * @param  array<string,mixed>  $meta
     */
    public function registerServerBuild(string $zipPath, array $meta, ?int $userId): ProtectionEngineRelease
    {
        $meta = $this->validateMeta($meta);
        if (! is_file($zipPath)) {
            throw ProtectionException::rule('artifact_missing', 'The built engine package is missing.', 500);
        }
        $safeName = $this->safeFileName(basename($zipPath));
        $relative = self::STORAGE_DIR.'/'.Str::orderedUuid().'_'.$safeName;
        $stream = fopen($zipPath, 'rb');
        if ($stream === false || ! Storage::disk('local')->writeStream($relative, $stream)) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw ProtectionException::rule('artifact_store_failed', 'The built engine package could not be stored.', 500);
        }
        if (is_resource($stream)) {
            fclose($stream);
        }

        try {
            return $this->createRelease($meta, $safeName, $relative, $userId, self::ORIGIN_SERVER_BUILD);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($relative);
            throw $e;
        }
    }

    /**
     * @param  array<string,mixed>  $changes  notes?, channel?
     */
    public function update(ProtectionEngineRelease $release, array $changes, ?int $userId): ProtectionEngineRelease
    {
        $before = $this->snapshot($release);
        if (array_key_exists('notes', $changes)) {
            $release->notes = $changes['notes'] !== null ? mb_substr((string) $changes['notes'], 0, 2000) : null;
        }
        if (array_key_exists('channel', $changes)) {
            $channel = (string) $changes['channel'];
            if (! in_array($channel, self::CHANNELS, true)) {
                throw ProtectionException::validation(['channel' => ['Must be one of: '.implode(', ', self::CHANNELS).'.']]);
            }
            if ($release->status === ProtectionEngineRelease::STATUS_ACTIVE && $channel !== $release->channel) {
                throw ProtectionException::conflict('release_active', 'Retire the release before moving it to another channel.');
            }
            $release->channel = $channel;
        }
        $release->save();

        $this->audit->log('protection.release.update', 'protection_engine_release', $release->id, $before, $this->snapshot($release), $userId);

        return $release;
    }

    /**
     * Makes the release the active one for its channel and platform; the previously active release is retired.
     */
    public function activate(ProtectionEngineRelease $release, ?int $userId): ProtectionEngineRelease
    {
        if (! $this->artifactExists($release)) {
            throw ProtectionException::rule('artifact_missing', 'The release artifact is missing from storage, so it cannot be activated.', 409);
        }

        $before = $this->snapshot($release);
        ProtectionEngineRelease::query()
            ->where('channel', $release->channel)
            ->where('platform', $release->platform)
            ->where('status', ProtectionEngineRelease::STATUS_ACTIVE)
            ->where('id', '!=', $release->id)
            ->update(['status' => ProtectionEngineRelease::STATUS_RETIRED]);

        $release->status = ProtectionEngineRelease::STATUS_ACTIVE;
        $release->activated_at = ProtectionTime::now();
        $release->save();

        $this->audit->log('protection.release.activate', 'protection_engine_release', $release->id, $before, $this->snapshot($release), $userId);

        return $release;
    }

    public function retire(ProtectionEngineRelease $release, ?int $userId): ProtectionEngineRelease
    {
        $before = $this->snapshot($release);
        $release->status = ProtectionEngineRelease::STATUS_RETIRED;
        $release->save();
        $this->audit->log('protection.release.retire', 'protection_engine_release', $release->id, $before, $this->snapshot($release), $userId);

        return $release;
    }

    public function delete(ProtectionEngineRelease $release, ?int $userId): void
    {
        if ($release->status === ProtectionEngineRelease::STATUS_ACTIVE) {
            throw ProtectionException::conflict('release_active', 'An active release cannot be deleted. Activate another release or retire this one first.');
        }

        $inUse = ProtectionCommand::query()
            ->where('action', ProtectionActionCatalog::ENGINE_INSTALL)
            ->whereIn('status', ProtectionCommand::OPEN_STATUSES)
            ->get(['id', 'params'])
            ->contains(fn (ProtectionCommand $c) => ($c->params['release_id'] ?? null) === $release->id);
        if ($inUse) {
            throw ProtectionException::conflict('release_in_use', 'The release is referenced by pending install commands.');
        }

        $before = $this->snapshot($release);
        Storage::disk('local')->delete($release->artifact_path);
        $release->delete();
        $this->audit->log('protection.release.delete', 'protection_engine_release', $release->id, $before, null, $userId);
    }

    /**
     * Signed, relative-signature link valid for $ttlMinutes. The agent downloads it without credentials.
     */
    public function signedArtifactUrl(ProtectionEngineRelease $release, int $ttlMinutes, string $publicBaseUrl): string
    {
        $path = URL::temporarySignedRoute(
            self::DOWNLOAD_ROUTE,
            now()->addMinutes(max(5, $ttlMinutes)),
            ['releaseId' => $release->id],
            absolute: false
        );

        return rtrim($publicBaseUrl, '/').$path;
    }

    /**
     * Payload of a `protection_engine_install` job (contract 4): version, signed artifact URL, sha256, size.
     *
     * @return array{version:string,artifact_url:string,sha256:string,size_bytes:int}
     */
    public function installPayload(ProtectionEngineRelease $release, int $ttlMinutes, string $publicBaseUrl): array
    {
        if ($release->status === ProtectionEngineRelease::STATUS_RETIRED) {
            throw ProtectionException::rule('release_retired', 'A retired release cannot be deployed.', 409);
        }
        if (PackagePayloadBuilder::isLocalOnlyHost($publicBaseUrl)) {
            throw ProtectionException::rule(
                'public_base_url_unreachable',
                'The engine download link cannot use localhost/127.0.0.1. Set protection.artifact_base_url or pass public_base_url with a LAN IP or DNS host reachable from client PCs.'
            );
        }
        if (! $this->artifactExists($release)) {
            throw ProtectionException::rule('artifact_missing', 'The release artifact is missing from storage.', 409);
        }

        return [
            'version' => $release->version,
            'artifact_url' => $this->signedArtifactUrl($release, $ttlMinutes, $publicBaseUrl),
            'sha256' => strtolower($release->sha256),
            'size_bytes' => (int) $release->size_bytes,
        ];
    }

    public function artifactExists(ProtectionEngineRelease $release): bool
    {
        return Storage::disk('local')->exists($release->artifact_path);
    }

    /**
     * Full integrity check (hash and size) of the stored artifact against the registered values.
     */
    public function verifyArtifact(ProtectionEngineRelease $release): bool
    {
        if (! $this->artifactExists($release)) {
            return false;
        }

        $path = Storage::disk('local')->path($release->artifact_path);

        return filesize($path) === (int) $release->size_bytes
            && hash_equals(strtolower($release->sha256), strtolower((string) hash_file('sha256', $path)));
    }

    /**
     * @param  array<string,mixed>  $meta
     */
    private function createRelease(array $meta, string $fileName, string $relative, ?int $userId, string $origin): ProtectionEngineRelease
    {
        $absolute = Storage::disk('local')->path($relative);
        $size = filesize($absolute);
        $hash = hash_file('sha256', $absolute);
        if ($size === false || $hash === false || $size <= 0) {
            if ($origin === 'upload') {
                Storage::disk('local')->delete($relative);
            }
            throw ProtectionException::validation(['artifact' => ['The artifact is empty or unreadable.']]);
        }

        $duplicate = ProtectionEngineRelease::query()
            ->where('version', $meta['version'])
            ->where('channel', $meta['channel'])
            ->where('platform', $meta['platform'])
            ->exists();
        if ($duplicate) {
            if ($origin === 'upload') {
                Storage::disk('local')->delete($relative);
            }
            throw ProtectionException::conflict('release_exists', sprintf('Version %s already exists on the %s channel for %s.', $meta['version'], $meta['channel'], $meta['platform']));
        }

        $driver = $this->readDriverManifest($absolute);

        $release = ProtectionEngineRelease::query()->create([
            'id' => (string) Str::orderedUuid(),
            'version' => $meta['version'],
            'channel' => $meta['channel'],
            'platform' => $meta['platform'],
            'file_name' => $fileName,
            'artifact_path' => $relative,
            'size_bytes' => (int) $size,
            'sha256' => strtolower($hash),
            'driver_version' => $driver['version'] ?? null,
            'driver_protocol_version' => $driver['protocol_version'] ?? null,
            'driver_signing' => $driver['signing'] ?? null,
            'driver_sys_sha256' => $driver['sys_sha256'] ?? null,
            'driver_capabilities' => $driver['capabilities'] ?? null,
            'notes' => $meta['notes'],
            'status' => ProtectionEngineRelease::STATUS_DRAFT,
            'origin' => $origin,
            'uploaded_by' => $userId,
        ]);

        $this->audit->log('protection.release.create', 'protection_engine_release', $release->id, null, $this->snapshot($release) + ['origin' => $origin], $userId);

        return $release;
    }

    /**
     * Reads `driver/driver.json` from an engine release zip: `{ "version", "protocol_version", "signing", "sys_sha256", "capabilities"? }`
     * (DMS Freeze Phase 5). Anything that is not a readable zip, has no manifest or carries a malformed one yields null:
     * the release then simply has no bundled driver. Only the small manifest is read, never the driver binary, and
     * unknown signing values are kept as "unknown" so the UI treats them as lab-only.
     *
     * @return array{version:?string,protocol_version:?int,signing:string,sys_sha256:?string,capabilities:?list<string>}|null
     */
    /**
     * The manifest sits at `driver/driver.json` or, as freeze/scripts/build-release.ps1 packs it, below the release's single top
     * folder (`dms-freeze-<version>-win-x64/driver/driver.json`). Deeper entries are ignored.
     */
    private function locateDriverManifest(\ZipArchive $zip): ?int
    {
        $index = $zip->locateName('driver/driver.json', \ZipArchive::FL_NOCASE);
        if ($index !== false) {
            return $index;
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if (preg_match('#^[^/]+/driver/driver\.json$#i', $name) === 1) {
                return $i;
            }
        }

        return null;
    }

    public function readDriverManifest(string $absolutePath): ?array
    {
        if (! class_exists(\ZipArchive::class)) {
            return null;
        }

        $zip = new \ZipArchive();
        if ($zip->open($absolutePath) !== true) {
            return null;
        }

        try {
            $index = $this->locateDriverManifest($zip);
            if ($index === null) {
                return null;
            }
            $stat = $zip->statIndex($index);
            if ($stat === false || ($stat['size'] ?? 0) <= 0 || $stat['size'] > 16384) {
                return null;
            }
            $json = $zip->getFromIndex($index, 16384);
        } finally {
            $zip->close();
        }

        $data = is_string($json) ? json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $json), true) : null;
        if (! is_array($data) || array_is_list($data)) {
            return null;
        }

        $version = isset($data['version']) && is_string($data['version']) && trim($data['version']) !== '' ? mb_substr(trim($data['version']), 0, 64) : null;
        $protocol = isset($data['protocol_version']) && is_int($data['protocol_version']) && $data['protocol_version'] >= 0 && $data['protocol_version'] < 65536 ? $data['protocol_version'] : null;
        $signing = isset($data['signing']) && is_string($data['signing']) ? strtolower(trim($data['signing'])) : '';
        $sha = isset($data['sys_sha256']) && is_string($data['sys_sha256']) && preg_match('/^[0-9a-fA-F]{64}$/', $data['sys_sha256']) === 1 ? strtolower($data['sys_sha256']) : null;
        if ($version === null) {
            return null;
        }

        return [
            'version' => $version,
            'protocol_version' => $protocol,
            'signing' => in_array($signing, ['test', 'production'], true) ? $signing : 'unknown',
            'sys_sha256' => $sha,
            // Phase 6: optional list of capability names (disk_overlay, system_volume, ...); unknown names are kept, bounded.
            'capabilities' => $this->manifestCapabilities($data['capabilities'] ?? null),
        ];
    }

    /**
     * @return list<string>|null
     */
    private function manifestCapabilities(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }
        $items = [];
        foreach (array_slice($value, 0, 16) as $item) {
            if (is_string($item) && preg_match('/^[a-z0-9_]{1,48}$/i', trim($item)) === 1) {
                $items[] = strtolower(trim($item));
            }
        }

        return array_values(array_unique($items));
    }

    /**
     * @param  array<string,mixed>  $meta
     * @return array{version:string,channel:string,platform:string,notes:?string}
     */
    private function validateMeta(array $meta): array
    {
        $errors = [];
        $version = isset($meta['version']) && is_string($meta['version']) ? trim($meta['version']) : '';
        if (preg_match('/^\d+\.\d+\.\d+([-+][0-9A-Za-z.-]+)?$/', $version) !== 1 || strlen($version) > 64) {
            $errors['version'][] = 'Must look like 1.2.3 (optionally with a -prerelease or +build suffix).';
        }

        $channel = (string) ($meta['channel'] ?? 'stable');
        if (! in_array($channel, self::CHANNELS, true)) {
            $errors['channel'][] = 'Must be one of: '.implode(', ', self::CHANNELS).'.';
        }

        $platform = (string) ($meta['platform'] ?? 'windows-x64');
        if (! in_array($platform, self::PLATFORMS, true)) {
            $errors['platform'][] = 'Must be one of: '.implode(', ', self::PLATFORMS).'.';
        }

        $notes = $meta['notes'] ?? null;
        if ($notes !== null && (! is_string($notes) || strlen($notes) > 2000)) {
            $errors['notes'][] = 'Must be text of at most 2000 characters.';
        }

        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }

        return ['version' => $version, 'channel' => $channel, 'platform' => $platform, 'notes' => $notes !== null ? (string) $notes : null];
    }

    /**
     * Accepts only files inside the dedicated release directory (no traversal, no other storage areas).
     */
    private function assertStoragePath(string $relativePath): string
    {
        $relative = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if (
            ! str_starts_with($relative, self::STORAGE_DIR.'/')
            || str_contains($relative, '..')
            || str_contains($relative, "\0")
            || preg_match('#/\.#', $relative) === 1
        ) {
            throw ProtectionException::validation(['artifact_path' => ['Must point to a file inside storage/app/'.self::STORAGE_DIR.'/.']]);
        }
        if (! Storage::disk('local')->exists($relative)) {
            throw ProtectionException::validation(['artifact_path' => ['The artifact file does not exist.']]);
        }

        return $relative;
    }

    private function safeFileName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $safe = trim((string) preg_replace('/[^0-9A-Za-z._-]+/', '-', $base), '-.');

        return $safe !== '' ? mb_substr($safe, 0, 120) : 'engine-release.bin';
    }

    /**
     * @return array<string,mixed>
     */
    private function snapshot(ProtectionEngineRelease $release): array
    {
        return [
            'version' => $release->version,
            'channel' => $release->channel,
            'platform' => $release->platform,
            'status' => $release->status,
            'sha256' => $release->sha256,
            'size_bytes' => $release->size_bytes,
            'file_name' => $release->file_name,
            'driver_version' => $release->driver_version,
        ];
    }
}

<?php

namespace App\Services\Packages;

use App\Jobs\ImportPackageFromUrlJob;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * "Import from a download URL": DMS downloads the installer onto its own server (every redirect checked, no private addresses, size
 * limit), hashes it and recognises MSI / Inno Setup / NSIS / WiX / Squirrel to suggest the silent switches. After the admin confirmed
 * name, version, switches and detection, it becomes a normal package whose file PCs download from this DMS server: no vendor site
 * has to be allowed on the PCs, the hash never changes under the package, and it also works on a network without internet access.
 *
 * The import itself is kept for a day in the cache (import id, owner, status, facts); the file waits in package-imports/<id>/.
 */
class PackageUrlImportService
{
    private const TTL_SECONDS = 86400;

    public function __construct(private readonly AuditLogger $audit, private readonly RemoteArtifactService $remote) {}

    /** @return array<string,mixed> the new import (status queued) */
    public function start(string $url, int $userId): array
    {
        $url = trim($url);
        $this->remote->assertRemoteArtifactUrlIsAllowed($url); // refuse a private or invalid address at once, before queueing
        $import = ['id' => (string) Str::uuid(), 'user_id' => $userId, 'url' => $url, 'status' => 'queued', 'created_at' => now()->toIso8601String()];
        $this->put($import);
        $this->audit->log('package.import.started', 'package_import', $import['id'], null, ['url' => $url], $userId);
        ImportPackageFromUrlJob::dispatch($import['id']);

        return $this->get($import['id']) ?? $import;
    }

    /** The queued job: download, hash, inspect. */
    public function run(string $id): void
    {
        $import = $this->get($id);
        if ($import === null || $import['status'] !== 'queued') {
            return;
        }
        $this->put(['status' => 'downloading'] + $import);
        $dir = 'package-imports/'.$id;
        $temp = Storage::path($dir.'/download.bin');
        try {
            $maxBytes = (int) config('dms.max_package_artifact_kb', 1048576) * 1024;
            $facts = $this->remote->downloadToFile((string) $import['url'], $temp, $maxBytes);
            $fileName = $facts['file_name'];
            $final = Storage::path($dir.'/'.$fileName);
            rename($temp, $final);
            $inspection = InstallerInspector::inspect($final, $fileName);
            if (in_array($inspection['kind'], ['zip', 'unknown'], true)) {
                throw new RuntimeException($inspection['kind'] === 'zip'
                    ? 'This is a ZIP archive, not an installer. Create a ZIP package (archive bundle) and upload it instead.'
                    : 'This file is not a Windows installer (MSI or EXE).');
            }
            $this->put([
                'status' => 'ready',
                'file_name' => $fileName,
                'storage_path' => $dir.'/'.$fileName,
                'sha256' => $facts['sha256'],
                'size_bytes' => $facts['size_bytes'],
                'final_url' => $facts['final_url'],
                'inspection' => $inspection,
            ] + $import);
        } catch (Throwable $e) {
            Storage::deleteDirectory($dir);
            $this->put(['status' => 'failed', 'error' => mb_substr(self::readableError($e->getMessage()), 0, 500)] + $import);
        }
    }

    /** A network failure in plain words; the page showed raw cURL text (GUI test). Other messages are DMS's own and stay. */
    public static function readableError(string $message): string
    {
        if (preg_match('/cURL error (\d+)/', $message, $m) !== 1) {
            return $message;
        }

        return match ((int) $m[1]) {
            6 => 'The address could not be found: check the link and the DNS settings of the DMS server.',
            7 => 'The website refused the connection.',
            28 => 'The website did not answer in time. Try again later.',
            35, 51, 58, 60 => 'The secure connection could not be checked: the DMS server does not trust the website\'s certificate (check its date and time and its CA certificates).',
            47 => 'The link redirects too many times.',
            default => 'DMS could not download the file (network error '.$m[1].').',
        };
    }

    /**
     * Creates the package from a ready import.
     *
     * @param  array{name:string,publisher:?string,version:string,silent_args:?string,detection_type:?string,detection_value:?string}  $input
     */
    public function confirm(string $id, int $userId, array $input): PackageModel
    {
        $import = $this->owned($id, $userId);
        if ($import['status'] !== 'ready') {
            throw new RuntimeException('This import is not ready.');
        }
        $detection = null;
        if (trim((string) ($input['detection_value'] ?? '')) !== '') {
            $detection = PackagePayloadBuilder::detectionFromForm((string) ($input['detection_type'] ?? 'file'), (string) $input['detection_value'])
                ?? throw new RuntimeException('The detection value does not fit its type.');
        }
        $kind = (string) $import['inspection']['kind'];
        $silent = trim((string) ($input['silent_args'] ?? ''));
        if ($kind === 'exe' && $silent === '') {
            throw new RuntimeException('Enter the silent install switches of this installer (the vendor documents them).');
        }

        DB::beginTransaction();
        try {
            $package = PackageModel::query()->create([
                'id' => (string) Str::uuid(),
                'name' => mb_substr(trim($input['name']), 0, 255),
                'slug' => $this->uniqueSlug(trim($input['name'])),
                'publisher' => trim((string) ($input['publisher'] ?? '')) ?: null,
                'package_type' => $kind === 'msi' ? 'msi' : 'exe',
                'is_active' => true,
            ]);
            $version = PackageVersion::query()->create([
                'id' => (string) Str::uuid(),
                'package_id' => $package->id,
                'version' => mb_substr(trim($input['version']), 0, 100),
                'channel' => 'stable',
                'install_args' => $kind === 'msi' ? ['msi_args' => $silent !== '' ? $silent : '/qn /norestart'] : ['silent_args' => $silent],
                'uninstall_args' => null,
                'detection_rules' => $detection ?? [],
            ]);
            $target = 'package-artifacts/'.$package->id.'/'.$version->id.'/'.Str::uuid().'_'.$import['file_name'];
            Storage::makeDirectory(dirname($target));
            if (! @rename(Storage::path($import['storage_path']), Storage::path($target)) && ! Storage::copy($import['storage_path'], $target)) {
                throw new RuntimeException('The downloaded file could not be moved into the package store.');
            }
            PackageFile::query()->create([
                'id' => (string) Str::uuid(),
                'package_version_id' => $version->id,
                'file_name' => $import['file_name'],
                'source_uri' => 'uploaded://'.$target,
                'size_bytes' => (int) $import['size_bytes'],
                'sha256' => strtolower((string) $import['sha256']),
                'signature_metadata' => ['storage_path' => $target, 'imported_from' => $import['url']],
            ]);
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e instanceof RuntimeException ? $e : new RuntimeException('The package could not be created: '.$e->getMessage());
        }
        Storage::deleteDirectory('package-imports/'.$id);
        $this->forget($id);
        $this->audit->log('package.import.created', 'package', $package->id, null, [
            'url' => $import['url'], 'sha256' => $import['sha256'], 'size_bytes' => $import['size_bytes'], 'type' => $package->package_type,
            'framework' => $import['inspection']['framework'], 'version_id' => $version->id,
        ], $userId);

        return $package;
    }

    public function discard(string $id, int $userId): void
    {
        $this->owned($id, $userId);
        Storage::deleteDirectory('package-imports/'.$id);
        $this->forget($id);
    }

    /** @return array<string,mixed> */
    public function owned(string $id, int $userId): array
    {
        $import = $this->get($id);
        if ($import === null || (int) $import['user_id'] !== $userId) {
            throw new RuntimeException('This import was not found. It may have expired; start it again.');
        }

        return $import;
    }

    /** @return array<string,mixed>|null */
    public function get(string $id): ?array
    {
        if (preg_match('/^[0-9a-f-]{36}$/', $id) !== 1) {
            return null;
        }
        $value = Cache::get('package-import:'.$id);

        return is_array($value) ? $value : null;
    }

    /** @param array<string,mixed> $import */
    private function put(array $import): void
    {
        Cache::put('package-import:'.$import['id'], $import, self::TTL_SECONDS);
    }

    private function forget(string $id): void
    {
        Cache::forget('package-import:'.$id);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'app';
        $slug = $base;
        for ($i = 2; PackageModel::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}

<?php

namespace App\Services\Packages;

use App\Models\ControlPlaneSetting;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use Illuminate\Support\Facades\URL;

/**
 * Builds the install job payload for a package version.
 *
 * This is the payload logic of the admin "deploy package version" and "assign package to group" actions
 * (the package controllers) in a request-independent form, so other features - Workstation Protection
 * maintenance tasks - produce exactly the payloads the existing software handlers already understand.
 * The mapping package type -> handler job type is unchanged:
 *   winget -> install_package, config_file -> install_exe (PowerShell push), archive_bundle -> install_archive,
 *   msi/exe/other artifact -> install_msi / install_exe by artifact extension.
 */
class PackagePayloadBuilder
{
    /**
     * @param  string  $publicBaseUrl  scheme://host[:port] the managed devices can reach (never localhost)
     * @param  string  $context  "remote" (single device / all) or "group"; only changes one error message
     * @return array{job_type:string,payload:array<string,mixed>}
     *
     * @throws PackagePayloadException
     */
    public function buildInstall(PackageVersion $version, string $publicBaseUrl, int $expiresHours = 24, string $context = 'remote'): array
    {
        $package = PackageModel::query()->find($version->package_id);
        if (! $package) {
            throw new PackagePayloadException('Package for this version was not found.');
        }

        $installArgs = is_array($version->install_args) ? $version->install_args : [];
        $detection = self::normalizeDetectionRule(is_array($version->detection_rules) ? $version->detection_rules : []);
        $publicBaseUrl = rtrim($publicBaseUrl, '/');

        $payload = [
            'package_id' => $package->id,
            'package_version_id' => $version->id,
        ];
        if ($detection !== null) {
            $payload['detection'] = $detection;
        }

        if ($package->package_type === 'winget') {
            $wingetId = (string) ($installArgs['winget_id'] ?? $package->slug);
            if ($wingetId === '') {
                throw new PackagePayloadException('Winget package requires install_args_json {"winget_id":"..."} or a valid package slug.');
            }

            $payload['winget_id'] = $wingetId;
            $payload += self::wingetOptions(is_array($installArgs ?? null) ? $installArgs : []);

            return ['job_type' => 'install_package', 'payload' => $payload];
        }

        if ($package->package_type === 'config_file') {
            $file = PackageFile::query()->where('package_version_id', $version->id)->first();
            if (! $file) {
                throw new PackagePayloadException('Config file package requires an artifact or source URI with SHA256.');
            }

            $this->assertReachableBase($publicBaseUrl);
            $downloadUrl = $this->resolveArtifactDownloadUrl($file, $expiresHours, $publicBaseUrl);
            $configuredTargetPath = trim((string) ($installArgs['config_target_path'] ?? ''));
            if ($configuredTargetPath === '') {
                throw new PackagePayloadException('Config file package requires install_args_json {"config_target_path":"C:\\\\path\\\\config.json"}');
            }
            $targetPath = $this->resolveConfigDeployTargetPath($configuredTargetPath, (string) $file->file_name);

            $payload['path'] = 'powershell.exe';
            $payload['silent_args'] = $this->buildConfigFilePushPowerShellArgs(
                $downloadUrl,
                strtolower((string) $file->sha256),
                $targetPath,
                (bool) ($installArgs['backup_existing'] ?? true),
                isset($installArgs['restart_service']) ? trim((string) $installArgs['restart_service']) : null
            );
            $payload['file_name'] = $file->file_name;
            $payload = $this->integrity()->apply($payload, $file);
            $payload['config_target_path'] = $targetPath;

            return ['job_type' => 'install_exe', 'payload' => $payload];
        }

        if ($package->package_type === 'archive_bundle') {
            $file = PackageFile::query()->where('package_version_id', $version->id)->first();
            if (! $file) {
                throw new PackagePayloadException('Archive bundle package requires an artifact or source URI with SHA256.');
            }

            $this->assertReachableBase($publicBaseUrl);
            $downloadUrl = $this->resolveArtifactDownloadUrl($file, $expiresHours, $publicBaseUrl);
            $extractTo = trim((string) (
                $installArgs['extract_to']
                ?? $installArgs['target_dir']
                ?? $installArgs['install_dir']
                ?? ''
            ));
            if ($extractTo === '') {
                throw new PackagePayloadException('Archive bundle deploy requires install_args_json {"extract_to":"C:\\\\path\\\\folder"}');
            }
            $extension = strtolower(pathinfo((string) $file->file_name, PATHINFO_EXTENSION));
            if ($extension !== 'zip') {
                throw new PackagePayloadException('Archive bundle currently supports .zip artifacts only.');
            }

            $payload['download_url'] = $downloadUrl;
            $payload['file_name'] = (string) $file->file_name;
            $payload = $this->integrity()->apply($payload, $file);
            $payload['extract_to'] = $extractTo;
            $payload['clean_target'] = (bool) ($installArgs['clean_target'] ?? false);
            $payload['strip_top_level'] = (bool) ($installArgs['strip_top_level'] ?? false);
            if (! empty($installArgs['post_install_command'])) {
                $payload['post_install_command'] = (string) $installArgs['post_install_command'];
            }
            if (array_key_exists('keep_artifact', $installArgs)) {
                $payload['keep_artifact'] = (bool) $installArgs['keep_artifact'];
            }

            return ['job_type' => 'install_archive', 'payload' => $payload];
        }

        $file = PackageFile::query()->where('package_version_id', $version->id)->first();
        if (! $file) {
            throw new PackagePayloadException('No package artifact found for this version. Upload a file or configure source URI first.');
        }

        $this->assertReachableBase($publicBaseUrl);
        $downloadUrl = $this->resolveArtifactDownloadUrl($file, $expiresHours, $publicBaseUrl);
        $extension = strtolower(pathinfo($file->file_name, PATHINFO_EXTENSION));
        if ($extension === '' && in_array((string) $package->package_type, ['msi', 'exe'], true)) {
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
            throw new PackagePayloadException(
                $context === 'group'
                    ? 'Only .msi and .exe artifacts are supported for group package deploy.'
                    : 'Only .msi and .exe artifacts are supported for remote package deploy.'
            );
        }

        $payload['download_url'] = $downloadUrl;
        $payload['file_name'] = $file->file_name;
        $payload = $this->integrity()->apply($payload, $file);

        return ['job_type' => $jobType, 'payload' => $payload];
    }

    /**
     * @param  array<string,mixed>  $rule
     * @return array<string,string>|null
     */
    public static function normalizeDetectionRule(array $rule): ?array
    {
        $type = strtolower((string) ($rule['type'] ?? ''));
        if ($type === '') {
            return null;
        }

        // The package form stores {type, value}; versions saved that way before were sent without any detection.
        if (isset($rule['value']) && ! isset($rule['path']) && ! isset($rule['product_code'])) {
            return self::detectionFromForm($type, (string) $rule['value']);
        }

        if (isset($rule['path'], $rule['name'], $rule['expected'])) {
            return [
                'type' => $type,
                'path' => (string) $rule['path'],
                'name' => (string) $rule['name'],
                'expected' => (string) $rule['expected'],
            ];
        }

        if (isset($rule['path'], $rule['min_version'])) {
            return [
                'type' => $type,
                'path' => (string) $rule['path'],
                'min_version' => (string) $rule['min_version'],
            ];
        }

        if (isset($rule['product_code'])) {
            return [
                'type' => $type,
                'product_code' => (string) $rule['product_code'],
            ];
        }

        if (isset($rule['path']) && $type === 'file') {
            return [
                'type' => 'file',
                'path' => (string) $rule['path'],
            ];
        }

        return null;
    }

    /**
     * The winget options a version may set in its install args: scope (machine|user), an exact version and an installer type. Anything else is left out;
     * the agent checks both again before they reach the command line.
     *
     * @param  array<string,mixed>  $installArgs
     * @return array<string,string>
     */
    public static function wingetOptions(array $installArgs, bool $forUninstall = false): array
    {
        $options = [];
        $scope = strtolower(trim((string) ($installArgs['scope'] ?? '')));
        if (in_array($scope, ['machine', 'user'], true)) {
            $options['scope'] = $scope;
        }
        $version = trim((string) ($installArgs['version'] ?? ''));
        if (! $forUninstall && $version !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/', $version) === 1) {
            $options['version'] = $version;
        }
        // For a package that offers several installers (PowerShell: MSI and MSIX), which one winget takes.
        $installerType = strtolower(trim((string) ($installArgs['installer_type'] ?? '')));
        if (! $forUninstall && in_array($installerType, ['msi', 'msix', 'exe', 'wix', 'inno', 'nullsoft', 'burn', 'portable', 'zip', 'appx'], true)) {
            $options['installer_type'] = $installerType;
        }

        return $options;
    }

    /**
     * The detection rule the agent checks, from the package form's type and single value:
     *  file          a file path                         C:\Program Files\7-Zip\7z.exe
     *  product_code  an MSI product code                 {23170F69-40C1-2702-2409-000001000000}
     *  registry      key path|value name|expected value  HKLM\SOFTWARE\Vendor\App|Version|2.1
     *  version       file path|minimum file version      C:\Program Files\App\app.exe|2.1.0
     * Null when the value does not fit the type.
     *
     * @return array<string,string>|null
     */
    public static function detectionFromForm(string $type, string $value): ?array
    {
        $type = strtolower(trim($type));
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $parts = array_map('trim', explode('|', $value));

        return match ($type) {
            'file' => count($parts) === 1 ? ['type' => 'file', 'path' => $value] : null,
            'product_code' => preg_match('/^\{[0-9A-Fa-f-]{36}\}$/', $value) === 1 ? ['type' => 'product_code', 'product_code' => strtoupper($value)] : null,
            'registry' => count($parts) === 3 && $parts[0] !== '' && $parts[1] !== '' ? ['type' => 'registry', 'path' => $parts[0], 'name' => $parts[1], 'expected' => $parts[2]] : null,
            'version' => count($parts) === 2 && $parts[0] !== '' && preg_match('/^\d+(\.\d+){0,3}$/', $parts[1]) === 1 ? ['type' => 'version', 'path' => $parts[0], 'min_version' => $parts[1]] : null,
            default => null,
        };
    }

    /**
     * The package form's type and single value for a stored detection rule (the reverse of {@see detectionFromForm()}), so a new
     * version can start from the previous one. Null when the rule cannot be shown in the form.
     *
     * @param  array<string,mixed>  $rule
     * @return array{type: string, value: string}|null
     */
    public static function detectionToForm(array $rule): ?array
    {
        $rule = self::normalizeDetectionRule($rule);
        if ($rule === null) {
            return null;
        }

        return match ($rule['type']) {
            'file' => isset($rule['path']) ? ['type' => 'file', 'value' => $rule['path']] : null,
            'product_code' => isset($rule['product_code']) ? ['type' => 'product_code', 'value' => $rule['product_code']] : null,
            'registry' => isset($rule['path'], $rule['name'], $rule['expected']) ? ['type' => 'registry', 'value' => $rule['path'].'|'.$rule['name'].'|'.$rule['expected']] : null,
            'version' => isset($rule['path'], $rule['min_version']) ? ['type' => 'version', 'value' => $rule['path'].'|'.$rule['min_version']] : null,
            default => null,
        };
    }

    public function resolveArtifactDownloadUrl(PackageFile $file, int $expiresHours, string $publicBaseUrl): string
    {
        $sourceUri = trim((string) ($file->source_uri ?? ''));
        if ($sourceUri !== '' && preg_match('/^https?:\/\//i', $sourceUri) === 1) {
            return $sourceUri;
        }

        $base = rtrim($publicBaseUrl, '/');
        $storagePath = $this->resolveArtifactStoragePath($file);
        if (is_string($storagePath) && $storagePath !== '') {
            $mode = strtolower($this->settingString('packages.download_url_mode', 'signed'));
            if ($mode === 'signed') {
                $expiresAt = now()->addHours(max(1, $expiresHours));
                $signedPath = URL::temporarySignedRoute(
                    'package.file.download',
                    $expiresAt,
                    ['packageFileId' => $file->id],
                    absolute: false
                );

                return $base.$signedPath;
            }

            return $base.route('package.file.download.public', ['packageFileId' => $file->id], false);
        }

        $expiresAt = now()->addHours(max(1, $expiresHours));
        $signedPath = URL::temporarySignedRoute(
            'package.file.download',
            $expiresAt,
            ['packageFileId' => $file->id],
            absolute: false
        );

        return $base.$signedPath;
    }

    public function resolveArtifactStoragePath(PackageFile $file): ?string
    {
        $metadata = is_array($file->signature_metadata) ? $file->signature_metadata : [];
        $storagePath = trim((string) ($metadata['storage_path'] ?? ''));
        if ($storagePath !== '') {
            return PackageDeliveryService::safeRelativeStoragePath($storagePath);
        }

        $sourceUri = trim((string) ($file->source_uri ?? ''));
        if (str_starts_with($sourceUri, 'uploaded://')) {
            $fromUri = trim(substr($sourceUri, strlen('uploaded://')));
            if ($fromUri !== '') {
                return PackageDeliveryService::safeRelativeStoragePath($fromUri);
            }
        }

        return null;
    }

    public function resolveConfigDeployTargetPath(string $targetPath, string $fileName): string
    {
        $targetPath = trim($targetPath);
        $fileName = trim($fileName);
        if ($targetPath === '' || $fileName === '') {
            return $targetPath;
        }

        $normalized = str_replace('/', '\\', $targetPath);
        $trimmedEnd = rtrim($normalized, "\\ \t\n\r\0\x0B");
        if ($trimmedEnd === '') {
            return $targetPath;
        }

        if ($trimmedEnd !== $normalized) {
            return $trimmedEnd.'\\'.$fileName;
        }

        $baseName = basename(str_replace('\\', '/', $trimmedEnd));
        if (strcasecmp($baseName, $fileName) === 0) {
            return $trimmedEnd;
        }

        $ext = pathinfo($baseName, PATHINFO_EXTENSION);
        if (is_string($ext) && $ext !== '') {
            return $trimmedEnd;
        }

        return $trimmedEnd.'\\'.$fileName;
    }

    public function buildConfigFilePushPowerShellArgs(
        string $downloadUrl,
        string $sha256,
        string $targetPath,
        bool $backupExisting,
        ?string $restartService
    ): string {
        $q = static fn (string $v): string => str_replace("'", "''", $v);

        // TLS 1.2 and the pinned DMS root: Windows does not trust the DMS internal CA (InstallerTls).
        $script = "\$ErrorActionPreference='Stop';"
            .app(\App\Services\Agent\InstallerTls::class)->preamble()
            ."\$src='".$q($downloadUrl)."';"
            ."\$dst='".$q($targetPath)."';"
            ."\$expected='".$q(strtolower($sha256))."';"
            ."\$tmpRoot=Join-Path \$env:ProgramData 'DMS\\ConfigPush';"
            ."New-Item -ItemType Directory -Force -Path \$tmpRoot | Out-Null;"
            ."\$tmp=Join-Path \$tmpRoot ([Guid]::NewGuid().ToString()+'.tmp');"
            ."Invoke-WebRequest -Uri \$src -OutFile \$tmp -UseBasicParsing;"
            ."\$actual=(Get-FileHash -Path \$tmp -Algorithm SHA256).Hash.ToLower();"
            ."if(\$actual -ne \$expected){ throw ('sha256 mismatch expected='+\$expected+' actual='+\$actual); };"
            ."\$dstDir=Split-Path -Parent \$dst;"
            ."if(-not [string]::IsNullOrWhiteSpace(\$dstDir)){ New-Item -ItemType Directory -Force -Path \$dstDir | Out-Null; };";

        if ($backupExisting) {
            $script .= "if(Test-Path \$dst){ Copy-Item -Path \$dst -Destination (\$dst+'.bak') -Force; };";
        }

        $script .= "Copy-Item -Path \$tmp -Destination \$dst -Force;"
            ."Remove-Item -Path \$tmp -Force -ErrorAction SilentlyContinue;";

        $serviceName = trim((string) $restartService);
        if ($serviceName !== '') {
            $script .= "if(Get-Service -Name '".$q($serviceName)."' -ErrorAction SilentlyContinue){ Restart-Service -Name '".$q($serviceName)."' -Force -ErrorAction Stop; };";
        }

        return '-NoProfile -ExecutionPolicy Bypass -Command "'.$script.'"';
    }

    /**
     * Same rule as the web actions - artifact links must point at a host managed devices can reach - with one
     * addition: parse_url() reports an IPv6 literal with its brackets ("[::1]"), which the web actions' comparison
     * misses, so the brackets are stripped here. A loopback link is never reachable from a client PC.
     */
    public static function isLocalOnlyHost(string $url): bool
    {
        $host = trim(strtolower((string) parse_url($url, PHP_URL_HOST)), '[]');
        if ($host === '') {
            return true;
        }

        return $host === 'localhost' || $host === '127.0.0.1' || $host === '::1';
    }

    private function integrity(): PackageIntegrity
    {
        return app(PackageIntegrity::class);
    }

    private function assertReachableBase(string $publicBaseUrl): void
    {
        if (self::isLocalOnlyHost($publicBaseUrl)) {
            throw new PackagePayloadException('Package download link cannot use localhost/127.0.0.1. Use a LAN IP or DNS host reachable from client PCs.');
        }
    }

    private function settingString(string $key, string $default): string
    {
        $setting = ControlPlaneSetting::query()->find($key);
        if (! $setting || ! is_array($setting->value)) {
            return $default;
        }

        $value = $setting->value['value'] ?? $default;

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }
}

<?php

namespace App\Services\Packages;

use App\Models\PackageFile;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;

class PackageDeliveryService
{
    use ReadsControlPlaneSettings;

    private function buildAbsoluteUrl(string $publicBaseUrl, string $relativeSignedPath): string
    {
        return rtrim($publicBaseUrl, '/').$relativeSignedPath;
    }

    public function resolvePackageArtifactDownloadUrl(
        Request $request,
        PackageFile $file,
        int $expiresHours,
        ?string $publicBaseUrl = null
    ): string {
        $sourceUri = trim((string) ($file->source_uri ?? ''));
        if ($sourceUri !== '' && preg_match('/^https?:\/\//i', $sourceUri) === 1) {
            return $sourceUri;
        }

        $requestPublicBase = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
        $base = rtrim((string) ($publicBaseUrl ?? $requestPublicBase), '/');

        $storagePath = $this->resolvePackageArtifactStoragePath($file);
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
                return $this->buildAbsoluteUrl($base, $signedPath);
            }

            $publicPath = route('package.file.download.public', ['packageFileId' => $file->id], false);
            return $this->buildAbsoluteUrl($base, $publicPath);
        }

        $expiresAt = now()->addHours(max(1, $expiresHours));
        $signedPath = URL::temporarySignedRoute(
            'package.file.download',
            $expiresAt,
            ['packageFileId' => $file->id],
            absolute: false
        );

        return $this->buildAbsoluteUrl($base, $signedPath);
    }

    public function buildConfigFilePushPowerShellArgs(
        string $downloadUrl,
        string $sha256,
        string $targetPath,
        bool $backupExisting,
        ?string $restartService
    ): string {
        $q = static fn (string $v): string => str_replace("'", "''", $v);

        $script = "\$ErrorActionPreference='Stop';"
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

    public function normalizeDetectionRule(array $rule): ?array
    {
        $type = strtolower((string) ($rule['type'] ?? ''));
        if ($type === '') {
            return null;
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

    public function isLocalOnlyHost(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return true;
        }

        return $host === 'localhost' || $host === '127.0.0.1' || $host === '::1';
    }

    /**
     * A stored artifact path is relative to storage/app. Anything that could leave it (".." segments, drive letters,
     * NUL bytes) is rejected, so a crafted storage_path / uploaded:// URI cannot make the server read or delete other files.
     */
    public static function safeRelativeStoragePath(string $path): ?string
    {
        $path = str_replace('\\', '/', ltrim(trim($path), '/\\'));
        if ($path === '' || str_contains($path, "\0") || preg_match('#^[A-Za-z]:#', $path) === 1) {
            return null;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..' || $segment === '.') {
                return null;
            }
        }

        return $path;
    }

    public function resolvePackageArtifactStoragePath(PackageFile $file): ?string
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
}

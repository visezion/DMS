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

    /**
     * A job keeps the download link it was made with. A group assignment is delivered to every PC that joins the group later, long
     * after that link (24 hours by default) has expired: the PC got a 403 and the install failed. At delivery, a DMS-signed package
     * link that expires within two hours is signed again for 24 hours, same file and same address; anything else is left as it is.
     *
     * @param  array<string,mixed>|null  $payload
     * @return array<string,mixed>|null
     */
    public static function renewSignedDownloadUrl(?array $payload, int $hours = 24): ?array
    {
        $url = is_array($payload) ? ($payload['download_url'] ?? null) : null;
        if (! is_string($url) || $url === '') {
            return $payload;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['path'], $parts['query'])) {
            return $payload;
        }
        parse_str($parts['query'], $query);
        if (! isset($query['signature'], $query['expires']) || ! is_numeric($query['expires'])) {
            return $payload;
        }
        if (preg_match('#/packages/files/([0-9a-fA-F-]{36})/download$#D', $parts['path'], $m) !== 1) {
            return $payload;
        }
        if ((int) $query['expires'] > now()->addHours(2)->getTimestamp()) {
            return $payload;
        }
        $fresh = URL::temporarySignedRoute('package.file.download', now()->addHours(max(1, $hours)), ['packageFileId' => $m[1]], absolute: false);
        $at = strpos($url, '/packages/files/');
        $freshAt = strpos($fresh, '/packages/files/');
        if ($at === false || $freshAt === false) {
            return $payload;
        }
        $payload['download_url'] = substr($url, 0, $at).substr($fresh, $freshAt);

        return $payload;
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

    /** The same rules as the payload builder (one place decides what the agent can check). */
    public function normalizeDetectionRule(array $rule): ?array
    {
        return PackagePayloadBuilder::normalizeDetectionRule($rule);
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

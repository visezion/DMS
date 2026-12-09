<?php

namespace App\Services\Packages;

use Illuminate\Support\Facades\Http;

class RemoteArtifactService
{
    public function computeRemoteArtifactSha256(string $url): array
    {
        // Downloaded into a private temporary file (curl writes it directly, so the IP pin applies), hashed, then removed.
        $temp = tempnam(sys_get_temp_dir(), 'dms-hash-');
        if ($temp === false) {
            throw new \RuntimeException('No temporary file for the download.');
        }
        try {
            $facts = $this->downloadToFile($url, $temp, (int) config('dms.package_hash_max_bytes', 2 * 1024 * 1024 * 1024));
        } finally {
            @unlink($temp);
        }

        return [
            'sha256' => $facts['sha256'],
            'size_bytes' => $facts['size_bytes'],
            'content_type' => $facts['content_type'],
            'source_uri' => $url,
        ];
    }

    /**
     * Downloads the file into $destination: every redirect hop validated, the connection pinned to the checked IP (curl writes the
     * body straight to the file; a streamed PHP-socket request would silently ignore the pin), and the size limit enforced while it
     * downloads. A partial file is removed when anything fails.
     *
     * @return array{sha256:string,size_bytes:int,content_type:string,final_url:string,file_name:string}
     */
    public function downloadToFile(string $url, string $destination, ?int $maxBytes = null): array
    {
        $maxBytes ??= (int) config('dms.package_hash_max_bytes', 2 * 1024 * 1024 * 1024);
        $dir = dirname($destination);
        if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new \RuntimeException('The import folder could not be created.');
        }
        try {
            [$response, $finalUrl] = $this->fetch($url, $destination, $maxBytes);
            clearstatcache(true, $destination);
            $bytes = is_file($destination) ? (int) filesize($destination) : 0;
            if ($bytes === 0) {
                throw new \RuntimeException('The download was empty.');
            }
            if ($bytes > $maxBytes) {
                throw new \RuntimeException('The file is larger than the size limit.');
            }
            $sha256 = (string) hash_file('sha256', $destination);
        } catch (\Throwable $e) {
            @unlink($destination);
            throw $e;
        }

        return [
            'sha256' => $sha256,
            'size_bytes' => $bytes,
            'content_type' => (string) ($response->header('Content-Type') ?? ''),
            'final_url' => $finalUrl,
            'file_name' => self::fileNameOf((string) ($response->header('Content-Disposition') ?? ''), $finalUrl),
        ];
    }

    /** The file name from Content-Disposition, else the last path segment of the final URL (only safe characters). */
    public static function fileNameOf(string $contentDisposition, string $url): string
    {
        $name = '';
        if (preg_match("/filename\\*=(?:UTF-8'')?([^;]+)/i", $contentDisposition, $m) === 1) {
            $name = rawurldecode(trim($m[1], " \"'"));
        } elseif (preg_match('/filename="?([^";]+)"?/i', $contentDisposition, $m) === 1) {
            $name = trim($m[1]);
        }
        if ($name === '') {
            $name = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH)));
        }
        $name = (string) preg_replace('/[^A-Za-z0-9._+-]+/', '_', basename(str_replace('\\', '/', $name)));

        return trim($name, '._') !== '' ? mb_substr($name, 0, 150) : 'installer.bin';
    }

    /**
     * Fetches $url into $sink. Redirects are followed by hand so EVERY hop is validated (scheme, host, resolved IP) and the connection
     * is pinned to the validated IP (no DNS rebinding between check and use). The body goes to the file through curl, which honours the
     * pin; the size limit stops the transfer as soon as it is passed.
     *
     * @return array{0:\Illuminate\Http\Client\Response,1:string} the final response and URL
     */
    private function fetch(string $url, string $sink, int $maxBytes): array
    {
        $currentUrl = $url;
        $response = null;
        $tooLarge = false;
        for ($hop = 0; $hop <= 5; $hop++) {
            $pinnedIps = $this->assertRemoteArtifactUrlIsAllowed($currentUrl);
            $options = [
                'allow_redirects' => false,
                'sink' => $sink,
                'progress' => function ($total, $downloaded) use ($maxBytes, &$tooLarge): void {
                    if ($downloaded > $maxBytes || $total > $maxBytes) {
                        $tooLarge = true;
                        throw new \RuntimeException('The file is larger than the size limit.');
                    }
                },
            ];
            if ($pinnedIps !== []) {
                $parts = parse_url($currentUrl);
                $port = (int) ($parts['port'] ?? (strtolower((string) $parts['scheme']) === 'https' ? 443 : 80));
                $options['curl'] = [CURLOPT_RESOLVE => [strtolower((string) $parts['host']).':'.$port.':'.$pinnedIps[0]]];
            }

            try {
                $response = Http::withOptions($options)->timeout(1800)->get($currentUrl);
            } catch (\Throwable $e) {
                throw $tooLarge ? new \RuntimeException('The file is larger than the size limit.') : $e;
            }
            if (! in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                break;
            }

            $location = trim((string) $response->header('Location'));
            if ($location === '') {
                throw new \RuntimeException('Redirect without Location header.');
            }
            $currentUrl = $this->resolveRedirectLocation($currentUrl, $location);
            $response = null;
        }

        if ($response === null) {
            throw new \RuntimeException('Too many redirects.');
        }
        if (! $response->successful()) {
            throw new \RuntimeException('HTTP '.$response->status());
        }

        // A faked response (tests) carries its body without writing the sink.
        clearstatcache(true, $sink);
        if (! is_file($sink) || filesize($sink) === 0) {
            $body = $response->body();
            if ($body !== '') {
                file_put_contents($sink, $body);
            }
        }

        return [$response, $currentUrl];
    }

    private function resolveRedirectLocation(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
            return $location;
        }

        $parts = parse_url($base);
        $origin = strtolower((string) ($parts['scheme'] ?? 'http')).'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $dir = rtrim(dirname((string) ($parts['path'] ?? '/')), '/');

        return $origin.$dir.'/'.$location;
    }

    /**
     * Only http/https, no private/loopback/link-local/metadata destinations (checked on the resolved IPs).
     *
     * @return array<int,string> The validated IPs to pin the connection to (empty when private hosts are allowed by config).
     */
    public function assertRemoteArtifactUrlIsAllowed(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \RuntimeException('Only http/https URLs with a valid host are allowed.');
        }

        if ((bool) config('dms.package_hash_allow_private_hosts', false)) {
            return [];
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')) {
            throw new \RuntimeException('Private or local hosts are not allowed.');
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $resolved = gethostbynamel($host) ?: [];
            $ips = array_values(array_unique(array_filter($resolved, fn ($ip) => is_string($ip) && $ip !== '')));
        }

        if ($ips === []) {
            throw new \RuntimeException('Unable to resolve source host.');
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \RuntimeException('Private or reserved source hosts are not allowed.');
            }
            // Link-local / metadata (169.254.0.0/16, fe80::/10) and carrier-grade NAT are never legitimate sources.
            if (str_starts_with($ip, '169.254.') || str_starts_with(strtolower($ip), 'fe80:') || preg_match('/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip)) {
                throw new \RuntimeException('Link-local or shared-address source hosts are not allowed.');
            }
        }

        return $ips;
    }
}

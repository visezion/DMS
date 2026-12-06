<?php

namespace App\Services\Packages;

use Illuminate\Support\Facades\Http;

class RemoteArtifactService
{
    public function computeRemoteArtifactSha256(string $url): array
    {
        // Redirects are followed by hand so EVERY hop is validated (scheme, host, resolved IP) and the connection
        // is pinned to the validated IP (no DNS rebinding between check and use).
        $currentUrl = $url;
        $response = null;
        for ($hop = 0; $hop <= 5; $hop++) {
            $pinnedIps = $this->assertRemoteArtifactUrlIsAllowed($currentUrl);
            $options = ['stream' => true, 'allow_redirects' => false];
            if ($pinnedIps !== []) {
                $parts = parse_url($currentUrl);
                $port = (int) ($parts['port'] ?? (strtolower((string) $parts['scheme']) === 'https' ? 443 : 80));
                $options['curl'] = [CURLOPT_RESOLVE => [strtolower((string) $parts['host']).':'.$port.':'.$pinnedIps[0]]];
            }

            $response = Http::withOptions($options)->timeout(180)->get($currentUrl);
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

        $maxBytes = (int) config('dms.package_hash_max_bytes', 2 * 1024 * 1024 * 1024);
        $stream = $response->toPsrResponse()->getBody();
        $ctx = hash_init('sha256');
        $bytes = 0;

        while (! $stream->eof()) {
            $chunk = $stream->read(1024 * 1024);
            if ($chunk === '') {
                break;
            }
            $bytes += strlen($chunk);
            if ($bytes > $maxBytes) {
                throw new \RuntimeException('Remote artifact exceeds the size limit.');
            }
            hash_update($ctx, $chunk);
        }

        return [
            'sha256' => hash_final($ctx),
            'size_bytes' => $bytes,
            'content_type' => (string) ($response->header('Content-Type') ?? ''),
            'source_uri' => $url,
        ];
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

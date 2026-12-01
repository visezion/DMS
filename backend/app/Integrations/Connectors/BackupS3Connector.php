<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Backup\BackupNames;
use App\Integrations\Connectors\Backup\SigV4;
use App\Integrations\Contracts\BackupTarget;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Support\SafeUrl;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Backup target for any S3-compatible store (MinIO, Ceph, Backblaze B2, Wasabi, AWS S3) using a minimal AWS Signature V4 client
 * (no SDK, so no extra licence or dependency). Path-style addressing: https://endpoint/bucket/key. Objects are encrypted DMS
 * backups only. The credentials live encrypted in the connector secrets.
 */
final class BackupS3Connector implements Connector, BackupTarget
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'backup_s3',
            name: 'Backups: S3-compatible storage',
            description: 'Uploads encrypted DMS backups to an S3-compatible bucket (MinIO, Ceph, Backblaze B2, Wasabi, AWS S3).',
            category: 'backup',
            capabilities: ['backup_target'],
            schema: [
                'type' => 'object',
                'required' => ['endpoint', 'region', 'bucket', 'access_key_id', 'secret_access_key'],
                'additionalProperties' => false,
                'properties' => [
                    'endpoint' => ['type' => 'string', 'title' => 'Endpoint URL', 'x-placeholder' => 'https://s3.example.org', 'x-help' => 'Use https. Self-hosted storage on a private network needs the option below.', 'x-order' => 1],
                    'region' => ['type' => 'string', 'title' => 'Region', 'default' => 'us-east-1', 'x-order' => 2],
                    'bucket' => ['type' => 'string', 'title' => 'Bucket', 'pattern' => '^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$', 'x-pattern-message' => 'Lower-case letters, digits, dot and dash.', 'x-order' => 3],
                    'prefix' => ['type' => 'string', 'title' => 'Key prefix (optional)', 'x-placeholder' => 'dms/', 'x-order' => 4],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'Allow a private-network address', 'default' => false, 'x-order' => 5],
                    'access_key_id' => ['type' => 'string', 'title' => 'Access key id', 'x-secret' => true, 'x-order' => 6],
                    'secret_access_key' => ['type' => 'string', 'title' => 'Secret access key', 'x-secret' => true, 'x-order' => 7],
                ],
            ],
        );
    }

    /** @return array{base:string,host:string,bucket:string,prefix:string,curl:array<int,mixed>} */
    private function target(ConnectorContext $c): array
    {
        $t = SafeUrl::vet((string) $c->config('endpoint'), (bool) $c->config('allow_private_network', false));
        $curl = [];
        if (defined('CURLOPT_RESOLVE')) {
            $ip = str_contains($t['ip'], ':') ? '['.$t['ip'].']' : $t['ip'];
            $curl[CURLOPT_RESOLVE] = ["{$t['host']}:{$t['port']}:{$ip}"];
        }
        $prefix = trim((string) $c->config('prefix', ''), '/');
        if (str_contains($prefix, '..')) {
            throw new InvalidArgumentException('The key prefix is not valid.');
        }
        $hostHeader = $t['host'].(in_array((int) $t['port'], [80, 443], true) ? '' : ':'.$t['port']);

        return ['base' => rtrim($t['url'], '/'), 'host' => $hostHeader, 'bucket' => (string) $c->config('bucket'), 'prefix' => $prefix === '' ? '' : $prefix.'/', 'curl' => $curl];
    }

    /**
     * @param  array<string,string>  $query
     * @return \Illuminate\Http\Client\Response
     */
    private function request(ConnectorContext $c, string $method, string $key, array $query = [], ?string $file = null)
    {
        $t = $this->target($c);
        $path = '/'.rawurlencode($t['bucket']).($key === '' ? '' : '/'.implode('/', array_map('rawurlencode', explode('/', $key))));
        $payloadHash = $file !== null ? (string) hash_file('sha256', $file) : hash('sha256', '');
        $headers = SigV4::sign($method, $t['host'], $path, $query, $payloadHash, (string) $c->config('region', 'us-east-1'), (string) $c->secret('access_key_id'), (string) $c->secret('secret_access_key'));
        $url = $t['base'].$path.($query === [] ? '' : '?'.SigV4::canonicalQuery($query));
        $req = Http::withHeaders($headers)->withOptions(['allow_redirects' => false, 'curl' => $t['curl']])->timeout($file !== null ? 3600 : 30);
        if ($file !== null) {
            $req = $req->withBody(Utils::streamFor(fopen($file, 'rb')), 'application/octet-stream');
        }

        return $req->send($method, $url);
    }

    public function health(ConnectorContext $context): Health
    {
        try {
            $r = $this->request($context, 'GET', '', ['list-type' => '2', 'max-keys' => '1']);

            return $r->successful() ? Health::ok('Bucket is reachable.') : Health::failed('The store answered HTTP '.$r->status().'. Check the bucket name and credentials.');
        } catch (Throwable $e) {
            return Health::failed($e->getMessage());
        }
    }

    public function test(ConnectorContext $context): Outcome
    {
        $h = $this->health($context);

        return $h->ok ? Outcome::delivered($h->message) : Outcome::failed((string) $h->message, false);
    }

    public function put(ConnectorContext $context, string $localPath, string $remoteName): Outcome
    {
        try {
            $key = $this->target($context)['prefix'].BackupNames::assert($remoteName);
            $r = $this->request($context, 'PUT', $key, [], $localPath);

            return $r->successful() ? Outcome::delivered('Uploaded.') : Outcome::failed('The store answered HTTP '.$r->status().'.', $r->status() >= 500);
        } catch (Throwable $e) {
            return Outcome::failed($e->getMessage());
        }
    }

    public function listFiles(ConnectorContext $context): array
    {
        $t = $this->target($context);
        $r = $this->request($context, 'GET', '', ['list-type' => '2', 'prefix' => $t['prefix'].'dms-backup-']);
        if (! $r->successful()) {
            throw new \RuntimeException('The store answered HTTP '.$r->status().'.');
        }
        $out = [];
        $xml = @simplexml_load_string($r->body());
        foreach ($xml?->Contents ?? [] as $item) {
            $name = basename((string) $item->Key);
            if (BackupNames::is($name)) {
                $out[$name] = (int) $item->Size;
            }
        }

        return $out;
    }

    public function delete(ConnectorContext $context, string $remoteName): Outcome
    {
        try {
            $r = $this->request($context, 'DELETE', $this->target($context)['prefix'].BackupNames::assert($remoteName));

            return $r->successful() ? Outcome::delivered('Removed.') : Outcome::failed('The store answered HTTP '.$r->status().'.');
        } catch (Throwable $e) {
            return Outcome::failed($e->getMessage());
        }
    }
}

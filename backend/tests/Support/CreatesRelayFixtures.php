<?php

namespace Tests\Support;

use App\Models\Device;
use App\Models\DeviceIdentity;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Relay;
use App\Models\Tenant;
use App\Support\Tenancy;
use Illuminate\Support\Str;

/**
 * Branch relay test fixtures. Signed strings are built here from the contract text (docs/strategy/AGENT_GATEWAY.md section 7), NOT with the
 * production helpers, so the tests are an independent check; RelayContractFixtureTest ties the same strings to the C# gateway.
 */
trait CreatesRelayFixtures
{
    use SignsDeviceRequests;

    /** @return mixed the callback's result, run inside the tenant when one is given */
    protected function inTenant(?Tenant $tenant, \Closure $callback): mixed
    {
        return $tenant ? Tenancy::runForTenant($tenant, $callback) : $callback();
    }

    /** @return array{0:Device,1:string} device with a registered request-signing key, and the secret key */
    protected function relayDevice(?Tenant $tenant = null): array
    {
        return $this->inTenant($tenant, function (): array {
            $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC-'.Str::upper(Str::random(6)), 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online', 'tags' => []]);
            [$public, $secret] = $this->newRequestSigningKeypair();
            DeviceIdentity::query()->create([
                'device_id' => $device->id, 'identity_type' => 'request_signing_ed25519',
                'public_key_pem' => $public, 'valid_from' => now()->subDay(), 'valid_to' => now()->addYear(), 'revoked' => false,
            ]);

            return [$device, $secret];
        });
    }

    /** @return array{0:Relay,1:string} an ACTIVE relay with a key, and the secret key */
    protected function relay(string $relayId = 'branch-north', ?Tenant $tenant = null, array $attributes = []): array
    {
        return $this->inTenant($tenant, function () use ($relayId, $attributes): array {
            [$public, $secret] = $this->newRequestSigningKeypair();
            $relay = Relay::query()->create(array_merge([
                'id' => (string) Str::uuid(), 'relay_id' => $relayId, 'name' => 'Relay '.$relayId, 'status' => Relay::STATUS_ACTIVE,
                'public_key_base64' => $public, 'enrolled_at' => now(),
            ], $attributes));

            return [$relay, $secret];
        });
    }

    /** @return array{0:JobRun,1:DmsJob} */
    protected function pendingRun(Device $device, ?Tenant $tenant = null, string $status = 'pending'): array
    {
        return $this->inTenant($tenant, function () use ($device, $status): array {
            $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_script', 'status' => 'queued', 'priority' => 100, 'payload' => ['script' => 'echo hi'], 'target_type' => 'device', 'target_id' => $device->id]);
            $run = JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => $status]);

            return [$run, $job];
        });
    }

    /**
     * Posts a device request the way the relay delivers it. Options: signed_at, received_at, nonce, direct (no relay headers),
     * headers (extra/override, HTTP_ style names are built from the keys), server (raw server variables), tamper (callable on the header array),
     * relay_secret (sign the attestation with another key).
     *
     * @param  array<string,mixed>  $payload
     * @param  array<string,mixed>  $o
     */
    protected function relayedCall(string $uri, array $payload, Device $device, string $deviceSecret, ?Relay $relay, ?string $relaySecret, array $o = [])
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signedAt = (int) ($o['signed_at'] ?? now()->timestamp);
        $nonce = (string) ($o['nonce'] ?? base64_encode(random_bytes(16)));
        $bodySha = hash('sha256', (string) $json);
        $deviceSignature = base64_encode(sodium_crypto_sign_detached(implode("\n", ['POST', $uri, (string) $signedAt, $nonce, $device->id, $bodySha]), $deviceSecret));

        $headers = [
            'X-DMS-Device-Id' => $device->id, 'X-DMS-Timestamp' => (string) $signedAt, 'X-DMS-Nonce' => $nonce, 'X-DMS-Signature' => $deviceSignature,
        ];
        if (! ($o['direct'] ?? false) && $relay !== null) {
            $receivedAt = (int) ($o['received_at'] ?? ($signedAt + 2));
            $text = implode("\n", ['dms.relayed.v1', $relay->relay_id, strtolower($device->id), $nonce, (string) $receivedAt, $bodySha, $deviceSignature]);
            $headers += [
                'X-DMS-Relayed' => '1', 'X-DMS-Relay-Id' => $relay->relay_id, 'X-DMS-Relay-Received-At' => (string) $receivedAt,
                'X-DMS-Relay-Signature' => base64_encode(sodium_crypto_sign_detached($text, (string) ($o['relay_secret'] ?? $relaySecret))),
                'X-DMS-Via-Relay' => $relay->relay_id, 'X-DMS-Relay-Request-Id' => 'r-'.Str::random(6),
            ];
        }
        if (isset($o['tamper']) && is_callable($o['tamper'])) {
            $headers = $o['tamper']($headers);
        }
        $headers = array_merge($headers, $o['headers'] ?? []);

        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $uri, [], [], [], array_merge($server, $o['server'] ?? []), $json);
    }
}

<?php

namespace App\Services\Relay;

use App\Models\Device;
use App\Models\Relay;
use App\Support\Tenancy;
use Illuminate\Http\Request;

/**
 * Verifies what a branch relay signs (contract: docs/strategy/AGENT_GATEWAY.md section 7, gateway/src/Dms.Gateway/RelayIdentity.cs):
 *
 *  - API requests (heartbeat):   POST \n path+query \n timestamp \n nonce \n relay_id \n sha256_hex(body)
 *  - relayed device request:     dms.relayed.v1 \n relay_id \n device_id \n nonce \n received_at \n sha256_hex(body) \n X-DMS-Signature
 *
 * Signatures are Ed25519 over the UTF-8 text, base64 (libsodium detached).
 */
class RelayRequestVerifier
{
    public function __construct(private readonly RequestNonceStore $nonces)
    {
    }

    public static function requestText(string $method, string $pathAndQuery, string $timestamp, string $nonce, string $relayId, string $bodySha256): string
    {
        return implode("\n", [strtoupper($method), $pathAndQuery, $timestamp, $nonce, $relayId, $bodySha256]);
    }

    public static function attestationText(string $relayId, string $deviceId, string $nonce, string $receivedAt, string $bodySha256, string $deviceSignature): string
    {
        return "dms.relayed.v1\n{$relayId}\n{$deviceId}\n{$nonce}\n{$receivedAt}\n{$bodySha256}\n{$deviceSignature}";
    }

    public static function nonceWindow(): int
    {
        return max(60, (int) config('services.endpoint_intelligence.nonce_window_seconds', 300));
    }

    public static function maxAge(): int
    {
        return max(300, (int) config('relay.max_age_seconds', 7 * 86400));
    }

    /**
     * Relay API request (heartbeat). Does not set the tenant context: the caller does, from the returned relay.
     *
     * @return array{relay:?Relay,reason:string}
     */
    public function verifyApiRequest(Request $request): array
    {
        $relayId = trim((string) $request->header('X-DMS-Relay-Id', ''));
        $timestamp = trim((string) $request->header('X-DMS-Relay-Timestamp', ''));
        $nonce = trim((string) $request->header('X-DMS-Relay-Nonce', ''));
        $signature = trim((string) $request->header('X-DMS-Relay-Signature', ''));
        if ($relayId === '' || $timestamp === '' || $nonce === '' || $signature === '' || strlen($relayId) > 128) {
            return ['relay' => null, 'reason' => 'missing_relay_signature'];
        }

        /** @var Relay|null $relay */
        $relay = Tenancy::runAsPlatform(fn () => Relay::query()->where('relay_id', $relayId)->first());
        if (! $relay) {
            return ['relay' => null, 'reason' => 'unknown_relay'];
        }
        if ($relay->status === Relay::STATUS_REVOKED) {
            return ['relay' => null, 'reason' => 'relay_revoked'];
        }
        if (! $relay->isActive()) {
            return ['relay' => null, 'reason' => $relay->status === Relay::STATUS_DISABLED ? 'relay_disabled' : 'relay_not_enrolled'];
        }
        if (! ctype_digit($timestamp) || abs(now()->timestamp - (int) $timestamp) > self::nonceWindow()) {
            return ['relay' => null, 'reason' => 'timestamp_out_of_window'];
        }

        $bodyHash = hash('sha256', (string) $request->getContent());
        $verified = false;
        foreach ($this->pathCandidates($request) as $path) {
            if ($this->verify((string) $relay->public_key_base64, self::requestText($request->method(), $path, $timestamp, $nonce, $relayId, $bodyHash), $signature)) {
                $verified = true;
                break;
            }
        }
        if (! $verified) {
            return ['relay' => null, 'reason' => 'invalid_signature'];
        }

        // Remembered after the signature check (unsigned noise cannot fill the store). The timestamp is inside the window, so a replay is only
        // possible until timestamp + window; keep the nonce for twice the window.
        if (! $this->nonces->remember('relay:'.$relay->relay_id, $nonce, now()->addSeconds(self::nonceWindow() * 2))) {
            return ['relay' => null, 'reason' => 'replay_detected'];
        }

        return ['relay' => $relay, 'reason' => 'ok'];
    }

    /**
     * Attestation of a relayed device request. The device's own signature has already been verified; the tenant context is the device's,
     * so a relay of another organisation is simply not found.
     *
     * @return array{ok:bool,reason:string,relay:?Relay,received_at:?int,delay_seconds:?int}
     */
    public function verifyAttestation(Request $request, Device $device, string $timestamp, string $nonce, string $bodyHash, string $deviceSignature): array
    {
        $fail = fn (string $reason, ?Relay $relay = null): array => ['ok' => false, 'reason' => $reason, 'relay' => $relay, 'received_at' => null, 'delay_seconds' => null];

        $relayId = trim((string) $request->header('X-DMS-Relay-Id', ''));
        $receivedAt = trim((string) $request->header('X-DMS-Relay-Received-At', ''));
        $signature = trim((string) $request->header('X-DMS-Relay-Signature', ''));
        if ($relayId === '' || strlen($relayId) > 128 || ! ctype_digit($receivedAt) || $signature === '') {
            return $fail('relay_attestation_invalid');
        }

        /** @var Relay|null $relay */
        $relay = Relay::query()->where('relay_id', $relayId)->first(); // scoped to the device's organisation
        if (! $relay || (string) $relay->tenant_id !== (string) $device->tenant_id || ! $relay->isActive()) {
            return $fail('relay_attestation_invalid');
        }

        $deviceId = strtolower(trim((string) $request->header('X-DMS-Device-Id', '')));
        $text = self::attestationText($relay->relay_id, $deviceId, $nonce, $receivedAt, $bodyHash, $deviceSignature);
        if (! $this->verify((string) $relay->public_key_base64, $text, $signature)) {
            return $fail('relay_attestation_invalid');
        }

        $now = now()->timestamp;
        $window = self::nonceWindow();
        $signedAt = (int) $timestamp;
        $received = (int) $receivedAt;
        if (abs($received - $signedAt) > $window || $now - $signedAt > self::maxAge() || $received > $now + $window || $signedAt > $now + $window) {
            return $fail('timestamp_out_of_window', $relay);
        }

        return ['ok' => true, 'reason' => 'attested', 'relay' => $relay, 'received_at' => $received, 'delay_seconds' => max(0, $now - $signedAt)];
    }

    private function verify(string $publicKeyBase64, string $text, string $signatureBase64): bool
    {
        $key = base64_decode($publicKeyBase64, true);
        $signature = base64_decode($signatureBase64, true);
        if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || ! is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($signature, $text, $key);
        } catch (\SodiumException) {
            return false; // malformed (non-canonical) signature
        }
    }

    /** @return list<string> */
    private function pathCandidates(Request $request): array
    {
        $uri = $request->getRequestUri();
        $info = $request->getPathInfo();

        return collect([$uri, '/'.ltrim($uri, '/'), $info, '/'.ltrim($info, '/')])
            ->filter(fn (string $v): bool => trim($v) !== '')->unique()->values()->all();
    }
}

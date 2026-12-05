<?php

namespace App\Domain\Common;

use App\Models\Device;
use App\Models\DeviceIdentity;
use App\Services\Relay\RelayRequestVerifier;
use App\Services\Relay\RelayService;
use App\Services\Relay\RequestNonceStore;
use App\Services\Settings\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class DeviceRequestAuthService
{
    /**
     * @return array{
     *     allowed:bool,
     *     auth_mode:string,
     *     reason:string,
     *     device:?Device,
     *     identity:?DeviceIdentity,
     *     should_log_legacy:bool,
     *     relay?:?array{relay:\App\Models\Relay,received_at:int,delay_seconds:int}
     * }
     */
    public function authorize(Request $request): array
    {
        $claimedDeviceId = $this->resolveClaimedDeviceId($request);
        $device = $claimedDeviceId !== '' ? Device::query()->find($claimedDeviceId) : null;
        $identity = $device ? $this->resolveSigningIdentity($device->id) : null;
        // No downgrade: a device that has (or ever had) a request-signing key must always sign. Unsigned requests are
        // only tolerated in the time-boxed `compat` mode, and only for known devices that never registered a key.
        $legacyAllowed = $device !== null
            && $this->resolveMode()['legacy_allowed']
            && ! $this->hasSigningKeyHistory($device->id);
        // A relayed (delayed) request is never an unsigned legacy request: the device signature is mandatory.
        $relayed = trim((string) $request->header('X-DMS-Relayed', '')) === '1';
        $requiresSignature = ! $legacyAllowed || $relayed;

        $signature = trim((string) $request->header('X-DMS-Signature', ''));
        $timestamp = trim((string) $request->header('X-DMS-Timestamp', ''));
        $nonce = trim((string) $request->header('X-DMS-Nonce', ''));
        $headerDeviceId = trim((string) $request->header('X-DMS-Device-Id', ''));
        $headersPresent = $signature !== '' || $timestamp !== '' || $nonce !== '' || $headerDeviceId !== '';
        $hasSignedHeaders = $signature !== '' && $timestamp !== '' && $nonce !== '' && $headerDeviceId !== '';

        if (! $headersPresent) {
            if ($requiresSignature) {
                return $this->deny('missing_signature', $device, $identity);
            }

            return $this->allowLegacy($device, $identity, 'legacy_unsigned');
        }

        if (! $hasSignedHeaders) {
            if ($requiresSignature) {
                return $this->deny('incomplete_signature_headers', $device, $identity);
            }

            return $this->allowLegacy($device, $identity, 'incomplete_signature_headers');
        }

        if (! Str::isUuid($headerDeviceId)) {
            return $requiresSignature
                ? $this->deny('invalid_header_device_id', $device, $identity)
                : $this->allowLegacy($device, $identity, 'invalid_header_device_id');
        }

        if ($claimedDeviceId !== '' && ! hash_equals($claimedDeviceId, $headerDeviceId)) {
            return $this->deny('device_id_mismatch', $device, $identity);
        }

        if (! $device || ! hash_equals((string) $device->id, $headerDeviceId)) {
            return $requiresSignature
                ? $this->deny('unknown_device', $device, $identity)
                : $this->allowLegacy($device, $identity, 'unknown_device');
        }

        if (! $identity) {
            $reason = $this->hasExpiredSigningIdentity($device->id) ? 'signing_key_expired' : 'missing_signing_identity';

            return $requiresSignature
                ? $this->deny($reason, $device, $identity)
                : $this->allowLegacy($device, $identity, $reason);
        }

        if (! ctype_digit($timestamp)) {
            return $this->deny('invalid_timestamp', $device, $identity);
        }

        $nonceWindow = max(60, (int) config('services.endpoint_intelligence.nonce_window_seconds', 300));
        $timestampValue = (int) $timestamp;
        // A relayed request is judged after its signature (and the relay's attestation) are verified: see below.
        if (! $relayed && abs(now()->timestamp - $timestampValue) > $nonceWindow) {
            return $this->deny('timestamp_out_of_window', $device, $identity);
        }

        $publicKey = base64_decode((string) $identity->public_key_pem, true);
        $signatureBytes = base64_decode($signature, true);
        if (! is_string($publicKey) || $publicKey === '' || ! is_string($signatureBytes) || $signatureBytes === '') {
            return $this->deny('invalid_key_material', $device, $identity);
        }

        $rawBody = (string) $request->getContent();
        $bodyHash = hash('sha256', $rawBody);
        $messages = $this->buildSignatureMessages($request, $timestamp, $nonce, $headerDeviceId, $bodyHash);
        $verified = collect($messages)->contains(
            function (string $message) use ($signatureBytes, $publicKey): bool {
                try {
                    return sodium_crypto_sign_verify_detached($signatureBytes, $message, $publicKey);
                } catch (\SodiumException) {
                    return false; // malformed signature or key: not verified
                }
            }
        );

        if (! $verified) {
            return $this->deny('invalid_signature', $device, $identity);
        }

        // Branch relay (docs/strategy/AGENT_GATEWAY.md 7.3): the device signature above is verified exactly as for a direct request; the
        // relay only vouches for WHEN it received the request, which replaces the freshness test (bounded by relay_max_age).
        $relayAttestation = null;
        if ($relayed) {
            $attested = app(RelayRequestVerifier::class)->verifyAttestation($request, $device, $timestamp, $nonce, $bodyHash, $signature);
            if (! $attested['ok']) {
                return $this->deny($attested['reason'], $device, $identity);
            }
            $relayAttestation = ['relay' => $attested['relay'], 'received_at' => $attested['received_at'], 'delay_seconds' => $attested['delay_seconds']];
        }

        // Replay protection. The volatile cache entry covers the normal window; a durable (database) entry kept for relay_max_age is made for every
        // relayed request and for direct requests of organisations that use relays, so a nonce seen on one path cannot be replayed on the other.
        $replayCacheKey = sprintf('device-request-signature:%s:%s', $headerDeviceId, hash('sha256', $nonce));
        $fresh = Cache::add($replayCacheKey, now()->toIso8601String(), now()->addSeconds($nonceWindow));
        if ($relayed || app(RelayService::class)->organisationUsesRelays()) {
            $retainUntil = now()->setTimestamp($timestampValue + RelayRequestVerifier::maxAge() + 60);
            $fresh = app(RequestNonceStore::class)->remember($headerDeviceId, $nonce, $retainUntil) && $fresh;
        }
        if (! $fresh) {
            return $this->deny('replay_detected', $device, $identity);
        }

        $this->renewSigningIdentity($identity);

        return [
            'allowed' => true,
            'auth_mode' => 'signature',
            'reason' => 'signature_verified',
            'device' => $device,
            'identity' => $identity,
            'should_log_legacy' => false,
            'relay' => $relayAttestation,
        ];
    }

    /**
     * Effective device-auth mode: the `device_auth.mode` platform setting wins, then the legacy env/config value,
     * then the default (`required`). `compat` coming from the platform setting expires at `device_auth.compat_until`.
     *
     * @return array{mode:string,legacy_allowed:bool,compat_until:?\Illuminate\Support\Carbon}
     */
    public function resolveMode(): array
    {
        $settings = app(SettingsService::class);
        $mode = $settings->get('device_auth.mode');
        $fromSettings = is_string($mode) && $mode !== '';
        if (! $fromSettings) {
            $configured = strtolower(trim((string) config('services.endpoint_intelligence.device_request_auth_mode', '')));
            $mode = match ($configured) {
                'compat', 'required_for_signed_devices' => 'compat',
                'required', 'required_for_all' => 'required',
                default => (string) config('dms.device_auth.mode', 'required'),
            };
        }

        $until = null;
        $legacyAllowed = $mode === 'compat';
        if ($legacyAllowed && $fromSettings) {
            $raw = $settings->get('device_auth.compat_until');
            $until = $raw ? \Illuminate\Support\Carbon::parse((string) $raw) : null;
            // A settings-driven compat window must have an end; without one (or once it passed) it is `required`.
            if ($until === null || $until->isPast()) {
                $legacyAllowed = false;
                $mode = 'required';
            }
        }

        return ['mode' => $mode, 'legacy_allowed' => $legacyAllowed, 'compat_until' => $until];
    }

    private function hasSigningKeyHistory(string $deviceId): bool
    {
        return DeviceIdentity::query()
            ->where('device_id', $deviceId)
            ->where('identity_type', 'request_signing_ed25519')
            ->exists();
    }

    private function resolveClaimedDeviceId(Request $request): string
    {
        $headerDeviceId = trim((string) $request->header('X-DMS-Device-Id', ''));
        if ($headerDeviceId !== '') {
            return $headerDeviceId;
        }

        $inputDeviceId = trim((string) $request->input('device_id', ''));

        return $inputDeviceId;
    }

    private function resolveSigningIdentity(string $deviceId): ?DeviceIdentity
    {
        return DeviceIdentity::query()
            ->where('device_id', $deviceId)
            ->where('identity_type', 'request_signing_ed25519')
            ->where('revoked', false)
            ->where(function ($query) {
                $query->whereNull('valid_from')->orWhere('valid_from', '<=', now());
            })
            ->where(function ($query) {
                $query->whereNull('valid_to')->orWhere('valid_to', '>', now());
            })
            ->latest('created_at')
            ->first();
    }

    private function hasExpiredSigningIdentity(string $deviceId): bool
    {
        return DeviceIdentity::query()
            ->where('device_id', $deviceId)
            ->where('identity_type', 'request_signing_ed25519')
            ->where('revoked', false)
            ->whereNotNull('valid_to')
            ->where('valid_to', '<=', now())
            ->exists();
    }

    /**
     * Enrollment registers the key for one year. A key that keeps signing stays valid: a verified request moves
     * valid_to to a year from now, written at most once a month, so only a device that is silent for a year loses it.
     */
    private function renewSigningIdentity(DeviceIdentity $identity): void
    {
        if ($identity->valid_to === null || $identity->valid_to->greaterThan(now()->addYear()->subMonth())) {
            return;
        }

        try {
            $identity->forceFill(['valid_to' => now()->addYear()])->save();
        } catch (Throwable $exception) {
            // The request is already verified; the next one tries the renewal again.
            report($exception);
        }
    }

    /**
     * @return array<int,string>
     */
    private function buildSignatureMessages(
        Request $request,
        string $timestamp,
        string $nonce,
        string $deviceId,
        string $bodyHash
    ): array {
        $requestUri = $request->getRequestUri();
        $pathInfo = $request->getPathInfo();
        $candidates = collect([
            $requestUri,
            '/'.ltrim($requestUri, '/'),
            ltrim($requestUri, '/'),
            $pathInfo,
            '/'.ltrim($pathInfo, '/'),
            ltrim($pathInfo, '/'),
        ])->filter(fn (string $value): bool => trim($value) !== '')->unique()->values();

        return $candidates
            ->map(fn (string $path): string => implode("\n", [
                strtoupper($request->method()),
                $path,
                $timestamp,
                $nonce,
                $deviceId,
                $bodyHash,
            ]))
            ->all();
    }

    /**
     * @return array{
     *     allowed:false,
     *     auth_mode:string,
     *     reason:string,
     *     device:?Device,
     *     identity:?DeviceIdentity,
     *     should_log_legacy:bool
     * }
     */
    private function deny(string $reason, ?Device $device, ?DeviceIdentity $identity): array
    {
        return [
            'allowed' => false,
            'auth_mode' => 'rejected',
            'reason' => $reason,
            'device' => $device,
            'identity' => $identity,
            'should_log_legacy' => false,
        ];
    }

    /**
     * @return array{
     *     allowed:true,
     *     auth_mode:string,
     *     reason:string,
     *     device:?Device,
     *     identity:?DeviceIdentity,
     *     should_log_legacy:bool
     * }
     */
    private function allowLegacy(?Device $device, ?DeviceIdentity $identity, string $reason): array
    {
        return [
            'allowed' => true,
            'auth_mode' => 'legacy_unsigned',
            'reason' => $reason,
            'device' => $device,
            'identity' => $identity,
            'should_log_legacy' => true,
        ];
    }
}

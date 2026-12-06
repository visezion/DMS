<?php

namespace App\Services\Pki;

use App\Models\PkiCertificate;
use App\Models\Relay;
use App\Services\Settings\SettingsService;
use Illuminate\Http\Request;

/**
 * Mutual-TLS check for device requests (setting agent_transport.mtls = off | optional | required; default off).
 *
 * TLS is terminated by the reverse proxy, which verifies the client certificate against the internal CA and forwards:
 *   X-SSL-Client-Verify: SUCCESS | NONE | FAILED:...      X-SSL-Client-Serial: <hex serial>
 *   (X-SSL-Client-Fingerprint: <sha256 hex> is also accepted; nginx only exposes SHA-1, so the serial is the portable key)
 * The proxy MUST overwrite both headers on every request (nginx proxy_set_header does), otherwise a client could forge
 * them. See deploy/docker/nginx/tls.conf and docs/strategy/SETUP_AND_PKI.md.
 *
 * optional: a presented certificate must be valid and belong to the authenticated device; no certificate is accepted.
 * required: a valid certificate belonging to the authenticated device is mandatory.
 *
 * Branch relays (docs/strategy/AGENT_GATEWAY.md 7.4): TLS ends at the relay, so the certificate the proxy sees is the RELAY's. For a request with
 * a verified relay attestation, or one that names a relay in X-DMS-Via-Relay, the client certificate of that registered relay (serial or
 * fingerprint stored on its record, same organisation, relay active) is accepted in place of the device certificate. The end-to-end device
 * certificate binding is lost behind a relay; the device's own request signature remains the binding.
 */
class DeviceCertificateGuard
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function mode(): string
    {
        return (string) $this->settings->get('agent_transport.mtls', 'off');
    }

    /** @return string|null failure reason, null when the request may proceed */
    public function evaluate(Request $request, string $deviceId): ?string
    {
        $mode = $this->mode();
        if ($mode === 'off') {
            return null;
        }

        $verify = strtoupper(trim((string) $request->headers->get('X-SSL-Client-Verify', '')));
        $serial = ltrim(strtolower(str_replace(':', '', trim((string) $request->headers->get('X-SSL-Client-Serial', '')))), '0');
        $fingerprint = strtolower(str_replace(':', '', trim((string) $request->headers->get('X-SSL-Client-Fingerprint', ''))));
        // The serial is set by the proxy on every request; the fingerprint header is only a fallback for proxies that cannot send a serial.
        // When a serial is present it alone decides, so a client-supplied fingerprint can never stand in for another device's certificate.
        if ($serial !== '') {
            $fingerprint = '';
        }
        $presented = $verify !== '' && $verify !== 'NONE' && ($serial !== '' || $fingerprint !== '');

        if (! $presented) {
            return $mode === 'required' ? 'client_certificate_required' : null;
        }
        if ($verify !== 'SUCCESS') {
            return 'client_certificate_invalid';
        }

        // The proxy already proved the chain to our CA; here the certificate must be this device's, current and not revoked.
        $certs = PkiCertificate::query()->where('kind', 'device')->where('device_id', $deviceId)->where('status', 'active')->get();
        foreach ($certs as $cert) {
            if ($cert->not_after && $cert->not_after->isPast()) {
                continue;
            }
            if (($serial !== '' && ltrim(strtolower($cert->serial), '0') === $serial)
                || ($fingerprint !== '' && hash_equals($cert->fingerprint_sha256, $fingerprint))) {
                return null;
            }
        }

        if ($this->relayCertificateAccepted($request, $serial, $fingerprint)) {
            return null;
        }

        return 'client_certificate_rejected';
    }

    /** The presented certificate is the one registered for the relay this request came through (attested, or named in X-DMS-Via-Relay). */
    private function relayCertificateAccepted(Request $request, string $serial, string $fingerprint): bool
    {
        $attested = $request->attributes->get('relay_attestation');
        $relay = is_array($attested) ? ($attested['relay'] ?? null) : null;
        if (! $relay instanceof Relay) {
            $via = trim((string) $request->headers->get('X-DMS-Via-Relay', ''));
            // Scoped to the device's organisation (the tenant context is the device's), so another organisation's relay never matches.
            $relay = $via !== '' ? Relay::query()->where('relay_id', $via)->first() : null;
        }
        if (! $relay instanceof Relay || ! $relay->isActive()) {
            return false;
        }

        $matches = ($serial !== '' && $relay->client_cert_serial !== null && ltrim(strtolower($relay->client_cert_serial), '0') === $serial)
            || ($fingerprint !== '' && $relay->client_cert_fingerprint !== null && hash_equals(strtolower($relay->client_cert_fingerprint), $fingerprint));
        if ($matches) {
            $request->attributes->set('relay_verified', $relay);
        }

        return $matches;
    }
}

<?php

namespace App\Services\Pki;

use App\Models\PkiCertificate;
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

        return 'client_certificate_rejected';
    }
}

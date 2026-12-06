<?php

namespace App\Services\Identity\Logon;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Checks the signature of a request from the DMS Authentication Service (header names and canonical string: SealedSecrets).
 * Headers: X-Dms-Key-Id, X-Dms-Timestamp (unix seconds), X-Dms-Nonce, X-Dms-Signature (base64 DER ECDSA).
 * A request is refused when its timestamp is more than 5 minutes away from now, when its nonce was already seen for this
 * service, or when the signature does not verify. The nonce cache keeps entries for twice the skew window.
 */
class ServiceRequestAuth
{
    public const MAX_SKEW_SECONDS = 300;
    private const NONCE_TTL_SECONDS = 700;

    /**
     * @param  string  $serviceId
     * @param  callable(string):?string  $publicKeyFor  key id => SPKI DER, or null when this service has no such (valid) key
     * @return array{ok:true,kid:string,nonce:string,der:string}|array{ok:false,reason:string}
     */
    public function verify(Request $request, string $serviceId, callable $publicKeyFor): array
    {
        $kid = strtolower(trim((string) $request->header('X-Dms-Key-Id')));
        $ts = trim((string) $request->header('X-Dms-Timestamp'));
        $nonce = trim((string) $request->header('X-Dms-Nonce'));
        $signature = base64_decode(trim((string) $request->header('X-Dms-Signature')), true);
        if ($kid === '' || $ts === '' || $nonce === '' || $signature === false || $signature === '') {
            return ['ok' => false, 'reason' => 'signature_required'];
        }
        if (! ctype_digit($ts) || strlen($ts) > 12 || ! preg_match('/^[A-Za-z0-9_\-]{16,64}$/', $nonce)) {
            return ['ok' => false, 'reason' => 'bad_signature'];
        }
        if (abs(now()->timestamp - (int) $ts) > self::MAX_SKEW_SECONDS) {
            return ['ok' => false, 'reason' => 'stale_timestamp'];
        }
        $der = $publicKeyFor($kid);
        if ($der === null) {
            return ['ok' => false, 'reason' => 'unknown_key'];
        }
        $canonical = SealedSecrets::canonicalRequest($request->getMethod(), $request->getRequestUri(), $ts, $nonce, (string) $request->getContent(), $kid);
        if (! SealedSecrets::verify($der, $canonical, $signature)) {
            return ['ok' => false, 'reason' => 'bad_signature'];
        }
        // Only a correctly signed request may use up a nonce, so nobody can burn another party's nonces.
        if (! Cache::add('identity.svc.nonce.'.$serviceId.'.'.hash('sha256', $nonce), 1, self::NONCE_TTL_SECONDS)) {
            return ['ok' => false, 'reason' => 'replayed_nonce'];
        }

        return ['ok' => true, 'kid' => $kid, 'nonce' => $nonce, 'der' => $der];
    }
}

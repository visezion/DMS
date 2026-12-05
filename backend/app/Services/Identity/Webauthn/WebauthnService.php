<?php

namespace App\Services\Identity\Webauthn;

use App\Models\Identity\WebauthnCredential;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * WebAuthn (passkeys and security keys) as a console second factor, implemented directly on ext-openssl (no library to
 * track; web-auth/webauthn-lib, MIT, would have been the alternative).
 *
 * Scope on purpose: registration with attestation "none" (the attestation statement is not verified; DMS does not need to
 * know which key model it is, only that the same key signs later), assertion with ES256 and RS256, origin and RP id
 * checks, user presence required, signature counter regression refused. Challenges are single use and live in the session.
 */
class WebauthnService
{
    private const REG = 'webauthn_reg_challenge';
    private const AUTH = 'webauthn_auth_challenge';

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** @return array{id:string,origin:string,name:string} */
    public function relyingParty(Request $request): array
    {
        $configured = (string) config('app.url', '');
        $host = (string) (parse_url($configured, PHP_URL_HOST) ?: '');
        if ($host !== '' && $host !== 'localhost' && ! app()->environment('testing')) {
            $scheme = (string) (parse_url($configured, PHP_URL_SCHEME) ?: 'https');
            $port = parse_url($configured, PHP_URL_PORT);

            return ['id' => $host, 'origin' => $scheme.'://'.$host.($port ? ':'.$port : ''), 'name' => 'DMS'];
        }

        return ['id' => $request->getHost(), 'origin' => $request->getSchemeAndHttpHost(), 'name' => 'DMS'];
    }

    public function hasCredentials(User $user): bool
    {
        return WebauthnCredential::query()->where('user_id', $user->id)->exists();
    }

    /**
     * @return array<string,mixed> PublicKeyCredentialCreationOptions (JSON-ready)
     */
    public function registrationOptions(User $user, Session $session, Request $request): array
    {
        $rp = $this->relyingParty($request);
        $challenge = random_bytes(32);
        $session->put(self::REG, ['c' => $this->b64u($challenge), 'at' => time()]);

        return [
            'rp' => ['id' => $rp['id'], 'name' => $rp['name']],
            'user' => ['id' => $this->b64u(hash('sha256', 'dms-webauthn|'.$user->id.'|'.config('app.key'), true)), 'name' => (string) $user->email, 'displayName' => (string) ($user->name ?: $user->email)],
            'challenge' => $this->b64u($challenge),
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
            'timeout' => 120000,
            'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'preferred'],
            'excludeCredentials' => WebauthnCredential::query()->where('user_id', $user->id)->pluck('credential_id')->map(fn ($id) => ['type' => 'public-key', 'id' => $id])->all(),
        ];
    }

    /**
     * @param  array<string,mixed>  $response  clientDataJSON, attestationObject (base64url), optional transports
     *
     * @throws WebauthnException
     */
    public function register(User $user, string $name, array $response, Session $session, Request $request): WebauthnCredential
    {
        $rp = $this->relyingParty($request);
        $flow = $session->pull(self::REG);
        $clientDataRaw = $this->b64uDecode((string) ($response['clientDataJSON'] ?? ''));
        $this->checkClientData($clientDataRaw, 'webauthn.create', $flow, $rp['origin']);

        $attestation = Cbor::decode($this->b64uDecode((string) ($response['attestationObject'] ?? '')));
        if (! is_array($attestation) || ! isset($attestation['authData']) || ! is_string($attestation['authData'])) {
            throw new WebauthnException('The key response is not understood.');
        }
        $auth = $attestation['authData'];
        $this->checkAuthData($auth, $rp['id']);
        if ((ord($auth[32]) & 0x40) === 0) {
            throw new WebauthnException('The key did not return a credential.');
        }
        if (strlen($auth) < 55) {
            throw new WebauthnException('The key response is truncated.');
        }
        $idLen = unpack('n', substr($auth, 53, 2))[1];
        $credentialId = substr($auth, 55, $idLen);
        if ($idLen < 16 || $idLen > 1023 || strlen($credentialId) !== $idLen) {
            throw new WebauthnException('The key returned an unusable credential id.');
        }
        [$cose] = Cbor::decodeFirst($auth, 55 + $idLen);
        if (! is_array($cose)) {
            throw new WebauthnException('The key returned an unusable public key.');
        }
        [$pem, $alg] = $this->coseToPem($cose);

        $cid = $this->b64u($credentialId);
        if (WebauthnCredential::query()->where('credential_id', $cid)->exists()) {
            throw new WebauthnException('This key is already registered.');
        }
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 120) : 'Security key';
        $credential = WebauthnCredential::query()->create([
            'user_id' => $user->id, 'name' => $name, 'credential_id' => $cid, 'public_key' => $pem, 'cose_alg' => $alg,
            'sign_count' => unpack('N', substr($auth, 33, 4))[1],
            'transports' => is_array($response['transports'] ?? null) ? array_values(array_filter(array_map('strval', $response['transports']))) : null,
        ]);
        $this->audit->log('mfa.passkey_registered', 'user', (string) $user->id, null, ['name' => $name], $user->id);

        return $credential;
    }

    /**
     * @return array<string,mixed> PublicKeyCredentialRequestOptions (JSON-ready)
     */
    public function assertionOptions(User $user, Session $session, Request $request): array
    {
        $rp = $this->relyingParty($request);
        $challenge = random_bytes(32);
        $session->put(self::AUTH, ['c' => $this->b64u($challenge), 'at' => time()]);

        return [
            'challenge' => $this->b64u($challenge), 'rpId' => $rp['id'], 'timeout' => 120000, 'userVerification' => 'preferred',
            'allowCredentials' => WebauthnCredential::query()->where('user_id', $user->id)->get()->map(fn ($c) => ['type' => 'public-key', 'id' => $c->credential_id] + ($c->transports ? ['transports' => $c->transports] : []))->all(),
        ];
    }

    /**
     * @param  array<string,mixed>  $response  id, clientDataJSON, authenticatorData, signature (base64url)
     *
     * @throws WebauthnException
     */
    public function assert(User $user, array $response, Session $session, Request $request): WebauthnCredential
    {
        $rp = $this->relyingParty($request);
        $flow = $session->pull(self::AUTH);
        $credential = WebauthnCredential::query()->where('user_id', $user->id)->where('credential_id', (string) ($response['id'] ?? ''))->first();
        if (! $credential) {
            throw new WebauthnException('That key is not registered for this account.');
        }
        $clientDataRaw = $this->b64uDecode((string) ($response['clientDataJSON'] ?? ''));
        $this->checkClientData($clientDataRaw, 'webauthn.get', $flow, $rp['origin']);
        $auth = $this->b64uDecode((string) ($response['authenticatorData'] ?? ''));
        $this->checkAuthData($auth, $rp['id']);
        $signature = $this->b64uDecode((string) ($response['signature'] ?? ''));
        $signed = $auth.hash('sha256', $clientDataRaw, true);
        if (openssl_verify($signed, $signature, $credential->public_key, OPENSSL_ALGO_SHA256) !== 1) {
            $this->audit->log('mfa.passkey_failed', 'user', (string) $user->id, null, ['credential' => $credential->id], $user->id);
            throw new WebauthnException('The key signature was not valid.');
        }
        $count = unpack('N', substr($auth, 33, 4))[1];
        $stored = (int) $credential->sign_count;
        if ($count !== 0 || $stored !== 0) {
            if ($count <= $stored) {
                $this->audit->log('mfa.passkey_clone_suspected', 'user', (string) $user->id, null, ['credential' => $credential->id, 'stored' => $stored, 'received' => $count], $user->id);
                throw new WebauthnException('This key looks like a copy (its counter went backwards), so it was refused.');
            }
        }
        $credential->forceFill(['sign_count' => $count, 'last_used_at' => now()])->save();
        $this->audit->log('mfa.passkey_used', 'user', (string) $user->id, null, ['credential' => $credential->id], $user->id);

        return $credential;
    }

    // ------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>|null  $flow
     *
     * @throws WebauthnException
     */
    private function checkClientData(string $raw, string $type, ?array $flow, string $origin): void
    {
        $data = json_decode($raw, true);
        if (! is_array($data) || ! is_array($flow) || (time() - (int) ($flow['at'] ?? 0)) > 300) {
            throw new WebauthnException('The key request expired. Please try again.');
        }
        if (($data['type'] ?? null) !== $type) {
            throw new WebauthnException('The key response is for something else.');
        }
        if (! hash_equals((string) $flow['c'], (string) ($data['challenge'] ?? ''))) {
            throw new WebauthnException('The key response does not belong to this request.');
        }
        if (($data['origin'] ?? null) !== $origin) {
            throw new WebauthnException('The key was used on a different web address than this console.');
        }
    }

    /**
     * @throws WebauthnException
     */
    private function checkAuthData(string $auth, string $rpId): void
    {
        if (strlen($auth) < 37) {
            throw new WebauthnException('The key response is truncated.');
        }
        if (! hash_equals(hash('sha256', $rpId, true), substr($auth, 0, 32))) {
            throw new WebauthnException('The key was made for a different site.');
        }
        if ((ord($auth[32]) & 0x01) === 0) {
            throw new WebauthnException('Touch the key (user presence) and try again.');
        }
    }

    /**
     * @param  array<int|string,mixed>  $cose
     * @return array{0:string,1:int} PEM public key and COSE algorithm
     *
     * @throws WebauthnException
     */
    public function coseToPem(array $cose): array
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;
        if ($kty === 2 && ($cose[-1] ?? null) === 1 && is_string($cose[-2] ?? null) && is_string($cose[-3] ?? null) && ($alg === -7 || $alg === null)) {
            $x = str_pad($cose[-2], 32, "\0", STR_PAD_LEFT);
            $y = str_pad($cose[-3], 32, "\0", STR_PAD_LEFT);
            if (strlen($x) !== 32 || strlen($y) !== 32) {
                throw new WebauthnException('The key returned an unusable public key.');
            }
            $der = (string) hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200')."\x04".$x.$y;

            return [$this->pem($der), -7];
        }
        if ($kty === 3 && is_string($cose[-1] ?? null) && is_string($cose[-2] ?? null) && ($alg === -257 || $alg === null)) {
            $n = ltrim($cose[-1], "\0");
            if (strlen($n) < 256) {
                throw new WebauthnException('The key uses an RSA key that is too small.');
            }
            $rsa = $this->seq($this->asn1Int($n).$this->asn1Int($cose[-2]));
            $algId = $this->seq("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
            $der = $this->seq($algId."\x03".$this->len(strlen($rsa) + 1)."\x00".$rsa);

            return [$this->pem($der), -257];
        }
        throw new WebauthnException('This key type is not supported (DMS accepts ES256 and RS256).');
    }

    private function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private function asn1Int(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
            $bytes = "\0".$bytes;
        }

        return "\x02".$this->len(strlen($bytes)).$bytes;
    }

    private function seq(string $c): string
    {
        return "\x30".$this->len(strlen($c)).$c;
    }

    private function len(int $n): string
    {
        if ($n < 128) {
            return chr($n);
        }
        $b = ltrim(pack('N', $n), "\0");

        return chr(0x80 | strlen($b)).$b;
    }

    public function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public function b64uDecode(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'), false);
    }
}

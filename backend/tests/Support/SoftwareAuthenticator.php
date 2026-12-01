<?php

namespace Tests\Support;

use App\Support\OpenSslKeys;
use OpenSSLAsymmetricKey;

/**
 * A software WebAuthn authenticator for tests (ES256 or RS256, attestation "none"): produces the exact wire structures a
 * browser would return from navigator.credentials.create() / get().
 */
final class SoftwareAuthenticator
{
    public OpenSSLAsymmetricKey $key;
    public string $credentialId;
    public int $counter = 0;

    public function __construct(public readonly string $alg = 'ES256', public string $rpId = 'localhost', public string $origin = 'http://localhost')
    {
        $this->key = $alg === 'ES256' ? OpenSslKeys::generateEc() : OpenSslKeys::generate(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->credentialId = random_bytes(32);
    }

    public function id(): string
    {
        return self::b64u($this->credentialId);
    }

    /**
     * @return array{clientDataJSON:string,attestationObject:string,transports:array<int,string>}
     */
    public function create(string $challengeB64u, ?string $origin = null, int $flags = 0x45): array
    {
        $clientData = json_encode(['type' => 'webauthn.create', 'challenge' => $challengeB64u, 'origin' => $origin ?? $this->origin]);
        $authData = hash('sha256', $this->rpId, true).chr($flags).pack('N', $this->counter).str_repeat("\0", 16).pack('n', strlen($this->credentialId)).$this->credentialId.$this->coseKey();
        $att = self::map([['text', 'fmt'], ['text', 'none'], ['text', 'attStmt'], ['rawmap', ''], ['text', 'authData'], ['bytes', $authData]]);

        return ['clientDataJSON' => self::b64u((string) $clientData), 'attestationObject' => self::b64u($att), 'transports' => ['usb']];
    }

    /**
     * @return array{id:string,clientDataJSON:string,authenticatorData:string,signature:string}
     */
    public function get(string $challengeB64u, ?string $origin = null, int $flags = 0x05, ?int $counter = null, ?string $rpId = null): array
    {
        $this->counter = $counter ?? $this->counter + 1;
        $clientData = (string) json_encode(['type' => 'webauthn.get', 'challenge' => $challengeB64u, 'origin' => $origin ?? $this->origin]);
        $authData = hash('sha256', $rpId ?? $this->rpId, true).chr($flags).pack('N', $this->counter);
        openssl_sign($authData.hash('sha256', $clientData, true), $sig, $this->key, OPENSSL_ALGO_SHA256);

        return ['id' => $this->id(), 'clientDataJSON' => self::b64u($clientData), 'authenticatorData' => self::b64u($authData), 'signature' => self::b64u($sig)];
    }

    private function coseKey(): string
    {
        $d = openssl_pkey_get_details($this->key);
        if ($this->alg === 'ES256') {
            return self::mapOf([[1, 2], [3, -7], [-1, 1], [-2, ['bytes', str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT)]], [-3, ['bytes', str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT)]]]);
        }

        return self::mapOf([[1, 3], [3, -257], [-1, ['bytes', $d['rsa']['n']]], [-2, ['bytes', $d['rsa']['e']]]]);
    }

    /** @param array<int,array{0:int,1:mixed}> $pairs */
    private static function mapOf(array $pairs): string
    {
        $out = chr(0xa0 | count($pairs));
        foreach ($pairs as [$k, $v]) {
            $out .= self::int($k).(is_array($v) ? self::bytes($v[1]) : self::int($v));
        }

        return $out;
    }

    /** @param array<int,array{0:string,1:string}> $flat key/value items alternating */
    private static function map(array $flat): string
    {
        $out = chr(0xa0 | intdiv(count($flat), 2));
        foreach ($flat as [$type, $value]) {
            $out .= match ($type) {
                'text' => self::head(3, strlen($value)).$value,
                'bytes' => self::bytes($value),
                'rawmap' => "\xa0",
            };
        }

        return $out;
    }

    private static function int(int $n): string
    {
        return $n >= 0 ? self::head(0, $n) : self::head(1, -1 - $n);
    }

    private static function bytes(string $b): string
    {
        return self::head(2, strlen($b)).$b;
    }

    private static function head(int $major, int $n): string
    {
        $m = $major << 5;
        if ($n < 24) {
            return chr($m | $n);
        }
        if ($n < 256) {
            return chr($m | 24).chr($n);
        }

        return chr($m | 25).pack('n', $n);
    }

    public static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}

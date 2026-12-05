<?php

namespace App\Services\Identity\Sso;

/**
 * Minimal, strict JWT (JWS compact) verifier for OIDC ID tokens: RS256 and ES256 against a JWKS, built on ext-openssl so
 * DMS needs no JWT dependency (firebase/php-jwt, BSD-3, would have been the alternative).
 *
 * Strictness: the algorithm comes from an allow-list that the caller fixes (never from the token alone), "none" and HMAC
 * algorithms are refused (no alg-confusion with a public key as an HMAC secret), the key is chosen by kid from the JWKS, and
 * iss, aud (plus azp when there are several audiences), exp, nbf and nonce are all checked.
 */
final class JwtVerifier
{
    private const ALGS = ['RS256' => OPENSSL_ALGO_SHA256, 'ES256' => OPENSSL_ALGO_SHA256];

    /**
     * @param  array<string,mixed>  $jwks  decoded JWKS document ({"keys":[...]})
     * @return array<string,mixed> the verified claims
     *
     * @throws SsoException
     */
    public function verify(string $jwt, array $jwks, string $issuer, string $audience, ?string $nonce, int $leeway = 60, ?int $now = null): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new SsoException('The identity provider returned a malformed token.');
        }
        $header = $this->json($parts[0]);
        $claims = $this->json($parts[1]);
        $signature = $this->b64uDecode($parts[2]);
        $alg = (string) ($header['alg'] ?? '');
        if (! isset(self::ALGS[$alg])) {
            throw new SsoException('The token uses a signing algorithm DMS does not accept ('.preg_replace('/[^A-Za-z0-9_-]/', '', $alg).').');
        }
        $key = $this->selectKey($jwks, $header, $alg);
        $pem = $this->jwkToPem($key);
        $data = $parts[0].'.'.$parts[1];
        if ($alg === 'ES256') {
            if (strlen($signature) !== 64) {
                throw new SsoException('The token signature is malformed.');
            }
            $signature = $this->ecdsaRawToDer($signature);
        }
        if (openssl_verify($data, $signature, $pem, self::ALGS[$alg]) !== 1) {
            throw new SsoException('The token signature is not valid.');
        }

        $now ??= time();
        if (($claims['iss'] ?? null) !== $issuer) {
            throw new SsoException('The token was issued by a different identity provider.');
        }
        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? $aud : [$aud];
        if (! in_array($audience, $audiences, true)) {
            throw new SsoException('The token was issued for a different application.');
        }
        if (count($audiences) > 1 && ($claims['azp'] ?? null) !== $audience) {
            throw new SsoException('The token has several audiences and was not authorised for DMS.');
        }
        if (! isset($claims['exp']) || ! is_numeric($claims['exp']) || (int) $claims['exp'] < $now - $leeway) {
            throw new SsoException('The sign-in has expired. Please try again.');
        }
        if (isset($claims['nbf']) && is_numeric($claims['nbf']) && (int) $claims['nbf'] > $now + $leeway) {
            throw new SsoException('The token is not valid yet. Check that the server clocks agree.');
        }
        if (isset($claims['iat']) && is_numeric($claims['iat']) && (int) $claims['iat'] > $now + $leeway + 300) {
            throw new SsoException('The token was issued in the future. Check that the server clocks agree.');
        }
        if ($nonce !== null && ! hash_equals($nonce, (string) ($claims['nonce'] ?? ''))) {
            throw new SsoException('The sign-in response does not belong to this sign-in attempt.');
        }

        return $claims;
    }

    /**
     * @param  array<string,mixed>  $jwks
     * @param  array<string,mixed>  $header
     * @return array<string,mixed>
     */
    private function selectKey(array $jwks, array $header, string $alg): array
    {
        $kty = $alg === 'ES256' ? 'EC' : 'RSA';
        $candidates = array_values(array_filter((array) ($jwks['keys'] ?? []), fn ($k) => is_array($k)
            && ($k['kty'] ?? '') === $kty && (($k['use'] ?? 'sig') === 'sig') && (! isset($k['alg']) || $k['alg'] === $alg)));
        $kid = $header['kid'] ?? null;
        if ($kid !== null) {
            $candidates = array_values(array_filter($candidates, fn ($k) => ($k['kid'] ?? null) === $kid));
        }
        if (count($candidates) !== 1) {
            throw new SsoException($candidates === [] ? 'No matching signing key was found at the identity provider.' : 'The token does not say which signing key to use.');
        }

        return $candidates[0];
    }

    /**
     * @param  array<string,mixed>  $jwk
     */
    public function jwkToPem(array $jwk): string
    {
        if (($jwk['kty'] ?? '') === 'RSA') {
            $n = $this->b64uDecode((string) ($jwk['n'] ?? ''));
            $e = $this->b64uDecode((string) ($jwk['e'] ?? ''));
            if ($n === '' || $e === '' || strlen($n) < 256) {
                throw new SsoException('The identity provider published an unusable (or too small) RSA key.');
            }
            $rsaKey = $this->seq($this->int($n).$this->int($e));
            $algId = $this->seq("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
            $der = $this->seq($algId."\x03".$this->len(strlen($rsaKey) + 1)."\x00".$rsaKey);
        } elseif (($jwk['kty'] ?? '') === 'EC' && ($jwk['crv'] ?? '') === 'P-256') {
            $x = str_pad($this->b64uDecode((string) ($jwk['x'] ?? '')), 32, "\0", STR_PAD_LEFT);
            $y = str_pad($this->b64uDecode((string) ($jwk['y'] ?? '')), 32, "\0", STR_PAD_LEFT);
            if (strlen($x) !== 32 || strlen($y) !== 32) {
                throw new SsoException('The identity provider published an unusable EC key.');
            }
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200')."\x04".$x.$y;
        } else {
            throw new SsoException('The identity provider published a key type DMS does not support.');
        }

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /** Raw r||s (JWS ES256) to the DER SEQUENCE OpenSSL expects. */
    public function ecdsaRawToDer(string $raw): string
    {
        return $this->seq($this->int(substr($raw, 0, 32)).$this->int(substr($raw, 32, 32)));
    }

    private function int(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
            $bytes = "\0".$bytes;
        }

        return "\x02".$this->len(strlen($bytes)).$bytes;
    }

    private function seq(string $content): string
    {
        return "\x30".$this->len(strlen($content)).$content;
    }

    private function len(int $n): string
    {
        if ($n < 128) {
            return chr($n);
        }
        $bytes = ltrim(pack('N', $n), "\0");

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    /**
     * @return array<string,mixed>
     */
    private function json(string $b64u): array
    {
        $decoded = json_decode($this->b64uDecode($b64u), true);
        if (! is_array($decoded)) {
            throw new SsoException('The identity provider returned a malformed token.');
        }

        return $decoded;
    }

    private function b64uDecode(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'), false);
    }
}

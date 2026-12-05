<?php

namespace Tests\Support;

use App\Integrations\Connectors\Oidc\OidcTransport;
use App\Support\OpenSslKeys;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * An in-memory OpenID Connect provider for tests: publishes discovery and a JWKS, signs ID tokens with real keys
 * (RS256 or ES256), and answers the token endpoint. No network.
 */
final class FakeIdp implements OidcTransport
{
    public const ISSUER = 'https://idp.example.org/realms/dms';

    public static ?self $current = null;

    public OpenSSLAsymmetricKey $rsa;
    public OpenSSLAsymmetricKey $ec;
    /** @var array<int,array{url:string,form:array<string,string>,headers:array<string,string>}> */
    public array $tokenRequests = [];
    /** @var array<string,mixed>|null claims to put into the next id_token */
    public ?array $nextClaims = null;
    public string $alg = 'RS256';
    public string $kid = 'k1';
    public ?OpenSSLAsymmetricKey $signWith = null;
    /** @var array<string,mixed> */
    public array $discoveryOverride = [];
    public bool $tokenError = false;

    public function __construct()
    {
        $this->rsa = OpenSslKeys::generate(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->ec = OpenSslKeys::generateEc();
    }

    public static function boot(): self
    {
        return self::$current = new self();
    }

    public function discovery(): array
    {
        return $this->discoveryOverride + [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER.'/protocol/openid-connect/auth',
            'token_endpoint' => self::ISSUER.'/protocol/openid-connect/token',
            'jwks_uri' => self::ISSUER.'/protocol/openid-connect/certs',
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic'],
        ];
    }

    public function jwks(): array
    {
        $rsa = openssl_pkey_get_details($this->rsa)['rsa'];
        $ec = openssl_pkey_get_details($this->ec)['ec'];

        return ['keys' => [
            ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => 'k1', 'n' => self::b64u($rsa['n']), 'e' => self::b64u($rsa['e'])],
            ['kty' => 'EC', 'use' => 'sig', 'alg' => 'ES256', 'kid' => 'k2', 'crv' => 'P-256', 'x' => self::b64u(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)), 'y' => self::b64u(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))],
        ]];
    }

    /**
     * @param  array<string,mixed>  $claims
     * @param  array<string,mixed>  $headerOverride
     */
    public function sign(array $claims, ?string $alg = null, array $headerOverride = []): string
    {
        $alg ??= $this->alg;
        $header = $headerOverride + ['alg' => $alg, 'typ' => 'JWT', 'kid' => $alg === 'ES256' ? 'k2' : $this->kid];
        $data = self::b64u((string) json_encode($header)).'.'.self::b64u((string) json_encode($claims));
        if ($alg === 'none') {
            return $data.'.';
        }
        if ($alg === 'HS256') {
            return $data.'.'.self::b64u(hash_hmac('sha256', $data, 'secret', true));
        }
        $key = $this->signWith ?? ($alg === 'ES256' ? $this->ec : $this->rsa);
        openssl_sign($data, $sig, $key, OPENSSL_ALGO_SHA256);
        if ($alg === 'ES256') {
            $sig = self::derToRaw($sig);
        }

        return $data.'.'.self::b64u($sig);
    }

    /**
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    public function claims(string $nonce, array $extra = []): array
    {
        return $extra + [
            'iss' => self::ISSUER, 'aud' => 'dms-console', 'sub' => 'sub-1', 'exp' => time() + 300, 'iat' => time(), 'nonce' => $nonce,
            'email' => 'alice@example.org', 'email_verified' => true, 'name' => 'Alice Admin', 'groups' => ['dms-admins'],
        ];
    }

    public function getJson(string $url, bool $allowPrivate): array
    {
        return match (true) {
            str_ends_with($url, '/.well-known/openid-configuration') => $this->discovery(),
            str_ends_with($url, '/certs') => $this->jwks(),
            default => throw new RuntimeException('HTTP 404'),
        };
    }

    public function postForm(string $url, array $form, array $headers, bool $allowPrivate): array
    {
        $this->tokenRequests[] = ['url' => $url, 'form' => $form, 'headers' => $headers];
        if ($this->tokenError) {
            return ['error' => 'invalid_grant'];
        }
        $nonce = (string) ($this->nextClaims['nonce'] ?? 'unset');

        return ['id_token' => $this->sign($this->nextClaims ?? $this->claims($nonce)), 'token_type' => 'Bearer', 'access_token' => 'opaque'];
    }

    public static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function derToRaw(string $der): string
    {
        $o = 2;
        if (ord($der[1]) & 0x80) {
            $o += ord($der[1]) & 0x7f;
        }
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$o + 1]);
            $int = substr($der, $o + 2, $len);
            $parts[] = str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $o += 2 + $len;
        }

        return $parts[0].$parts[1];
    }
}

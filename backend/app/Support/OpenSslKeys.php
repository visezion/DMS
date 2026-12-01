<?php

namespace App\Support;

use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Key generation that works on hosts without a global openssl.cnf (typical on Windows): a throw-away minimal config is
 * passed explicitly, the same approach the PKI service uses.
 */
final class OpenSslKeys
{
    /**
     * @param  array<string,mixed>  $options  openssl_pkey_new options
     */
    public static function generate(array $options): OpenSSLAsymmetricKey
    {
        return self::withConfig(function (string $cnf) use ($options) {
            $key = openssl_pkey_new($options + ["private_key_bits" => 2048, "config" => $cnf]);
            if ($key === false) {
                throw new RuntimeException('OpenSSL could not generate a key: '.(string) openssl_error_string());
            }

            return $key;
        });
    }

    public static function generateEc(): OpenSSLAsymmetricKey
    {
        return self::generate(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    }

    public static function privatePem(OpenSSLAsymmetricKey $key): string
    {
        return self::withConfig(function (string $cnf) use ($key) {
            $pem = '';
            if (! openssl_pkey_export($key, $pem, null, ['config' => $cnf])) {
                throw new RuntimeException('OpenSSL could not export the key.');
            }

            return $pem;
        });
    }

    public static function publicPem(OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);

        return (string) ($details['key'] ?? throw new RuntimeException('No public key.'));
    }

    /** DER (SubjectPublicKeyInfo) of a public key PEM. */
    public static function pemToDer(string $pem): string
    {
        $body = preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem) ?? '';

        return (string) base64_decode($body, true);
    }

    public static function derToPem(string $der, string $label = 'PUBLIC KEY'): string
    {
        return "-----BEGIN {$label}-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END {$label}-----\n";
    }

    private static function withConfig(callable $callback): mixed
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'dmsk');
        file_put_contents($path, "[req]\ndistinguished_name = dn\nprompt = no\n[dn]\nCN = dms\n");
        try {
            return $callback($path);
        } finally {
            @unlink($path);
        }
    }
}

<?php

namespace Tests\Support;

/**
 * Test helper: generates an Ed25519 request-signing keypair for enrolment and posts signed device requests.
 */
trait SignsDeviceRequests
{
    /**
     * @return array{0:string,1:string} [public key base64, secret key raw]
     */
    protected function newRequestSigningKeypair(): array
    {
        $keypair = sodium_crypto_sign_keypair();

        return [base64_encode(sodium_crypto_sign_publickey($keypair)), sodium_crypto_sign_secretkey($keypair)];
    }

    protected function signedDevicePost(string $uri, array $payload, string $deviceId, string $secretKey, string $method = 'POST')
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) now()->timestamp;
        $nonce = base64_encode(random_bytes(16));
        $message = implode("\n", [strtoupper($method), $uri, $timestamp, $nonce, $deviceId, hash('sha256', (string) $json)]);

        return $this->call($method, $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DMS_DEVICE_ID' => $deviceId,
            'HTTP_X_DMS_TIMESTAMP' => $timestamp,
            'HTTP_X_DMS_NONCE' => $nonce,
            'HTTP_X_DMS_SIGNATURE' => base64_encode(sodium_crypto_sign_detached($message, $secretKey)),
        ], $json);
    }
}

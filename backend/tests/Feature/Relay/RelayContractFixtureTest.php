<?php

namespace Tests\Feature\Relay;

use App\Services\Relay\RelayRequestVerifier;
use Tests\TestCase;

/**
 * Ties the backend to the C# gateway: tests/Fixtures/relay_contract.json is produced by gateway/tests/Dms.Gateway.Tests/ServerContractFixtureTests.cs
 * (fixed Ed25519 key, fixed inputs, deterministic signatures). The backend must build the same signed strings and verify the gateway's signatures.
 */
class RelayContractFixtureTest extends TestCase
{
    /** @return array<string,mixed> */
    private function fixture(): array
    {
        $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/relay_contract.json')), true);
        $this->assertIsArray($data);

        return $data;
    }

    public function test_the_attestation_text_and_signature_of_the_gateway_are_what_the_server_expects(): void
    {
        $f = $this->fixture();
        $a = $f['attestation'];

        $this->assertSame($a['text'], RelayRequestVerifier::attestationText($f['relay_id'], $a['device_id'], $a['nonce'], (string) $a['received_at'], hash('sha256', $a['body']), $a['device_signature']));
        $this->assertSame($a['body_sha256'], hash('sha256', $a['body']));
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($a['signature'], true), $a['text'], base64_decode($f['public_key_base64'], true)));
    }

    public function test_the_heartbeat_text_and_signature_of_the_gateway_are_what_the_server_expects(): void
    {
        $f = $this->fixture();
        $h = $f['heartbeat'];

        $this->assertSame($h['text'], RelayRequestVerifier::requestText('POST', $h['path'], $h['timestamp'], $h['nonce'], $f['relay_id'], hash('sha256', $h['body'])));
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($h['signature'], true), $h['text'], base64_decode($f['public_key_base64'], true)));
    }

    public function test_php_signing_with_the_same_key_gives_byte_identical_signatures(): void
    {
        $f = $this->fixture();
        $seed = implode('', array_map('chr', range(1, 32)));
        $keypair = sodium_crypto_sign_seed_keypair($seed);

        $this->assertSame($f['public_key_base64'], base64_encode(sodium_crypto_sign_publickey($keypair)));
        $this->assertSame($f['attestation']['signature'], base64_encode(sodium_crypto_sign_detached($f['attestation']['text'], sodium_crypto_sign_secretkey($keypair))));
        $this->assertSame($f['heartbeat']['signature'], base64_encode(sodium_crypto_sign_detached($f['heartbeat']['text'], sodium_crypto_sign_secretkey($keypair))));
    }
}

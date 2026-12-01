<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceIdentity;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Request-signing keys are registered at enrollment for one year. A verified request renews the key, so a device that
 * keeps reporting is never locked out; a key that did expire is named as such and can be renewed by an administrator.
 */
class DeviceRequestSigningTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_verified_request_moves_an_expiring_key_a_year_ahead(): void
    {
        $device = $this->makeDevice();
        [$identity, $secretKey] = $this->registerSigningKey($device, now()->addDays(10));

        $this->signedHeartbeat($device, $secretKey)->assertOk();

        $this->assertTrue($identity->fresh()->valid_to->isSameDay(now()->addYear()));
    }

    public function test_a_key_renewed_within_the_last_month_is_not_written_again(): void
    {
        $device = $this->makeDevice();
        $validTo = now()->addYear()->subDays(5)->startOfSecond();
        [$identity, $secretKey] = $this->registerSigningKey($device, $validTo);

        $this->signedHeartbeat($device, $secretKey)->assertOk();

        $this->assertTrue($identity->fresh()->valid_to->equalTo($validTo));
    }

    public function test_a_key_without_an_end_date_keeps_none(): void
    {
        $device = $this->makeDevice();
        [$identity, $secretKey] = $this->registerSigningKey($device, null);

        $this->signedHeartbeat($device, $secretKey)->assertOk();

        $this->assertNull($identity->fresh()->valid_to);
    }

    public function test_unsigned_and_badly_signed_requests_do_not_renew_the_key(): void
    {
        $device = $this->makeDevice();
        $validTo = now()->addDays(10)->startOfSecond();
        [$identity] = $this->registerSigningKey($device, $validTo);

        $this->signedHeartbeat($device, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))
            ->assertStatus(401)
            ->assertJsonPath('reason', 'invalid_signature');
        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'missing_signature');

        $this->assertTrue($identity->fresh()->valid_to->equalTo($validTo));
    }

    public function test_a_device_that_keeps_reporting_is_still_accepted_after_its_first_year_when_every_request_must_be_signed(): void
    {
        config(['services.endpoint_intelligence.device_request_auth_mode' => 'required_for_all']);
        $device = $this->makeDevice();
        [, $secretKey] = $this->registerSigningKey($device, now()->addYear());

        for ($month = 1; $month <= 18; $month++) {
            $this->travelTo(now()->addMonth());

            $this->signedHeartbeat($device, $secretKey)->assertOk();
        }
    }

    public function test_an_expired_key_is_refused_with_its_own_reason_when_every_request_must_be_signed(): void
    {
        config(['services.endpoint_intelligence.device_request_auth_mode' => 'required_for_all']);
        $device = $this->makeDevice();
        [$identity, $secretKey] = $this->registerSigningKey($device, now()->subDay());

        $this->signedHeartbeat($device, $secretKey)
            ->assertStatus(401)
            ->assertJsonPath('reason', 'signing_key_expired');

        $this->assertTrue($identity->fresh()->valid_to->isPast());
    }

    public function test_an_expired_key_is_never_downgraded_to_unsigned_access_in_compat_mode(): void
    {
        // compat (the test default) only tolerates devices that never had a key; an expired key still has to sign.
        $device = $this->makeDevice();
        [, $secretKey] = $this->registerSigningKey($device, now()->subDay());

        $this->signedHeartbeat($device, $secretKey)
            ->assertStatus(401)
            ->assertJsonPath('reason', 'signing_key_expired');
        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'])
            ->assertStatus(401);
    }

    public function test_the_renew_command_gives_an_expired_key_another_year_and_audits_it(): void
    {
        config(['services.endpoint_intelligence.device_request_auth_mode' => 'required_for_all']);
        $device = $this->makeDevice();
        [$identity, $secretKey] = $this->registerSigningKey($device, now()->subDays(3));
        $other = $this->makeDevice();
        [$otherIdentity] = $this->registerSigningKey($other, now()->subDays(3));

        $this->artisan('dms:device-keys:renew', ['device_id' => [$device->id]])
            ->expectsOutputToContain('Renewed request-signing keys: 1')
            ->assertExitCode(0);

        $this->assertTrue($identity->fresh()->valid_to->isSameDay(now()->addYear()));
        $this->assertTrue($otherIdentity->fresh()->valid_to->isPast());
        $this->assertTrue(AuditLog::query()
            ->where('action', 'device.signing_key.renewed')
            ->where('entity_id', $identity->id)
            ->exists());
        $this->signedHeartbeat($device, $secretKey)->assertOk();
    }

    public function test_the_renew_command_with_expired_renews_only_expired_unrevoked_keys(): void
    {
        $expiredValidTo = now()->subDays(3)->startOfSecond();
        $futureValidTo = now()->addMonths(6)->startOfSecond();
        [$expired] = $this->registerSigningKey($this->makeDevice(), $expiredValidTo);
        [$revoked] = $this->registerSigningKey($this->makeDevice(), $expiredValidTo, revoked: true);
        [$current] = $this->registerSigningKey($this->makeDevice(), $futureValidTo);
        [$endless] = $this->registerSigningKey($this->makeDevice(), null);

        $this->artisan('dms:device-keys:renew', ['--expired' => true])
            ->expectsOutputToContain('Renewed request-signing keys: 1')
            ->assertExitCode(0);

        $this->assertTrue($expired->fresh()->valid_to->isSameDay(now()->addYear()));
        $this->assertTrue($revoked->fresh()->valid_to->equalTo($expiredValidTo));
        $this->assertTrue($current->fresh()->valid_to->equalTo($futureValidTo));
        $this->assertNull($endless->fresh()->valid_to);
    }

    public function test_the_renew_command_needs_a_device_or_the_expired_option(): void
    {
        $this->artisan('dms:device-keys:renew')
            ->expectsOutputToContain('Name one or more device ids, or use --expired.')
            ->assertExitCode(1);
    }

    private function makeDevice(): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'PC-'.Str::upper(Str::random(6)),
            'os_name' => 'Windows 11',
            'agent_version' => '2.0.0',
            'status' => 'online',
        ]);
    }

    /**
     * Registers an Ed25519 request-signing key as enrollment does.
     *
     * @return array{0:DeviceIdentity,1:string} the identity and the secret key
     */
    private function registerSigningKey(Device $device, ?CarbonInterface $validTo, bool $revoked = false): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $identity = DeviceIdentity::query()->create([
            'device_id' => $device->id,
            'identity_type' => 'request_signing_ed25519',
            'public_key_pem' => base64_encode(sodium_crypto_sign_publickey($keypair)),
            'valid_from' => now()->subYear(),
            'valid_to' => $validTo,
            'revoked' => $revoked,
        ]);

        return [$identity, sodium_crypto_sign_secretkey($keypair)];
    }

    /**
     * A heartbeat signed the way the agent signs its device requests (VerifyDeviceRequest).
     */
    private function signedHeartbeat(Device $device, string $secretKey): TestResponse
    {
        $uri = '/api/v1/device/heartbeat';
        $json = json_encode(['device_id' => $device->id, 'agent_version' => '2.0.0'], JSON_UNESCAPED_SLASHES);
        $timestamp = (string) now()->timestamp;
        $nonce = base64_encode(random_bytes(16));
        $message = implode("\n", ['POST', $uri, $timestamp, $nonce, $device->id, hash('sha256', (string) $json)]);

        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DMS_DEVICE_ID' => $device->id,
            'HTTP_X_DMS_TIMESTAMP' => $timestamp,
            'HTTP_X_DMS_NONCE' => $nonce,
            'HTTP_X_DMS_SIGNATURE' => base64_encode(sodium_crypto_sign_detached($message, $secretKey)),
        ], (string) $json);
    }
}

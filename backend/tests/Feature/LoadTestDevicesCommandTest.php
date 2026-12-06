<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Synthetic signed devices for the load test driver: refused on production, signatures accepted, purge removes everything. */
class LoadTestDevicesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_seed_is_refused_on_production(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('dms:loadtest:devices', ['action' => 'seed', '--count' => 2, '--out' => sys_get_temp_dir().'/lt.json'])->assertFailed();
        $this->assertSame(0, Device::query()->count());
    }

    public function test_seeded_devices_sign_like_agents_and_purge_removes_them(): void
    {
        $out = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-loadtest-'.uniqid().'.json';
        $this->artisan('dms:loadtest:devices', ['action' => 'seed', '--count' => 3, '--out' => $out])->assertSuccessful();
        $devices = json_decode((string) file_get_contents($out), true)['devices'];
        $this->assertCount(3, $devices);
        $this->assertSame(3, DeviceIdentity::query()->where('identity_type', 'request_signing_ed25519')->count());

        // A request signed the way the driver (and the agent) signs it passes device authentication.
        $device = $devices[0];
        $body = json_encode(['device_id' => $device['id'], 'accounts' => []]);
        $ts = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $message = implode("\n", ['POST', '/api/v1/device/signed-in-users', $ts, $nonce, $device['id'], hash('sha256', $body)]);
        $signature = base64_encode(sodium_crypto_sign_detached($message, base64_decode($device['secret_key'])));
        $this->call('POST', '/api/v1/device/signed-in-users', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_DMS_DEVICE_ID' => $device['id'],
            'HTTP_X_DMS_TIMESTAMP' => $ts, 'HTTP_X_DMS_NONCE' => $nonce, 'HTTP_X_DMS_SIGNATURE' => $signature,
        ], $body)->assertOk();

        // A wrong signature is refused.
        $this->call('POST', '/api/v1/device/signed-in-users', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_DMS_DEVICE_ID' => $device['id'],
            'HTTP_X_DMS_TIMESTAMP' => $ts, 'HTTP_X_DMS_NONCE' => bin2hex(random_bytes(16)), 'HTTP_X_DMS_SIGNATURE' => $signature,
        ], $body)->assertStatus(401);

        $this->artisan('dms:loadtest:devices', ['action' => 'purge'])->assertSuccessful();
        $this->assertSame(0, Device::query()->count());
        $this->assertSame(0, DeviceIdentity::query()->count());
        @unlink($out);
    }
}

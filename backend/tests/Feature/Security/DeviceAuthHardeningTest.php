<?php

namespace Tests\Feature\Security;

use App\Domain\Common\DeviceAuthStatus;
use App\Models\Device;
use App\Models\DeviceIdentity;
use App\Models\DmsJob;
use App\Models\EnrollmentToken;
use App\Models\JobRun;
use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\User;
use App\Services\Settings\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\Support\SignsDeviceRequests;
use Tests\TestCase;

/**
 * S-1 / S-4 / S-9 / S-10: device request authentication has no downgrade path, enrolment needs a signing key,
 * package metadata is scoped to the assigned device and the behaviour-ingest token is stored hashed.
 */
class DeviceAuthHardeningTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;
    use SignsDeviceRequests;

    public function test_required_mode_rejects_unsigned_requests_from_devices_without_a_key(): void
    {
        app(SettingsService::class)->set('device_auth.mode', 'required');
        $device = $this->makeDevice();

        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'missing_signature');
    }

    public function test_compat_mode_tolerates_only_known_devices_that_never_had_a_key(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('device_auth.mode', 'compat');
        $settings->set('device_auth.compat_until', now()->addDays(10)->toIso8601String());
        $legacy = $this->makeDevice();

        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $legacy->id, 'agent_version' => '2.0.0'])->assertOk();

        // A device that has a key can never fall back to unsigned, even in compat mode.
        $keyed = $this->makeDevice();
        [, $secret] = $this->registerKey($keyed);
        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $keyed->id, 'agent_version' => '2.0.0'])
            ->assertStatus(401)
            ->assertJsonPath('reason', 'missing_signature');
        $this->signedDevicePost('/api/v1/device/heartbeat', ['device_id' => $keyed->id, 'agent_version' => '2.0.0'], $keyed->id, $secret)->assertOk();

        // Unknown device ids are never accepted unsigned.
        $this->postJson('/api/v1/device/heartbeat', ['device_id' => (string) Str::uuid(), 'agent_version' => '2.0.0'])->assertStatus(401);
        $this->postJson('/api/v1/device/heartbeat', [])->assertStatus(401);
    }

    public function test_a_revoked_key_does_not_reopen_unsigned_access(): void
    {
        app(SettingsService::class)->set('device_auth.mode', 'compat');
        app(SettingsService::class)->set('device_auth.compat_until', now()->addDays(10)->toIso8601String());
        $device = $this->makeDevice();
        $this->registerKey($device, revoked: true);

        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'])->assertStatus(401);
    }

    public function test_the_compat_window_expires_and_then_behaves_like_required(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('device_auth.mode', 'compat');
        $settings->set('device_auth.compat_until', now()->addDay()->toIso8601String());
        $device = $this->makeDevice();

        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'])->assertOk();

        $this->travelTo(now()->addDays(2));
        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'])->assertStatus(401);
    }

    public function test_a_compat_setting_without_an_end_date_is_not_honoured(): void
    {
        app(SettingsService::class)->set('device_auth.mode', 'compat');
        $device = $this->makeDevice();

        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'])->assertStatus(401);
    }

    public function test_fresh_install_default_is_required(): void
    {
        config(['services.endpoint_intelligence.device_request_auth_mode' => null]);
        $device = $this->makeDevice();

        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $device->id, 'agent_version' => '2.0.0'])->assertStatus(401);
    }

    public function test_unsigned_devices_are_listed_for_the_dashboard_warning(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('device_auth.mode', 'compat');
        $settings->set('device_auth.compat_until', now()->addDays(5)->toIso8601String());
        $legacy = $this->makeDevice();
        $keyed = $this->makeDevice();
        $this->registerKey($keyed);

        $summary = app(DeviceAuthStatus::class)->summary();
        $this->assertSame(1, $summary['unsigned_count']);
        $this->assertSame($legacy->id, $summary['unsigned'][0]['id']);
        $this->assertTrue($summary['legacy_allowed']);

        $admin = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('device-auth-warning', false)
            ->assertSee($legacy->id);
    }

    public function test_dashboard_has_no_warning_when_every_device_is_signed_and_mode_is_required(): void
    {
        app(SettingsService::class)->set('device_auth.mode', 'required');
        $this->registerKey($this->makeDevice());

        $admin = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('device-auth-warning', false);
    }

    public function test_the_device_auth_command_switches_modes_and_caps_the_compat_window(): void
    {
        $this->artisan('dms:device-auth', ['action' => 'compat', '--days' => 9999])->assertExitCode(0);
        $settings = app(SettingsService::class);
        $this->assertSame('compat', $settings->get('device_auth.mode'));
        $this->assertTrue(now()->addDays(91)->isAfter((string) $settings->get('device_auth.compat_until')));

        $this->artisan('dms:device-auth', ['action' => 'required'])->assertExitCode(0);
        $settings->flush();
        $this->assertSame('required', $settings->get('device_auth.mode'));
        $this->assertNull($settings->get('device_auth.compat_until'));
    }

    public function test_enrolment_without_a_signing_key_is_rejected(): void
    {
        $token = $this->makeEnrollmentToken();

        $this->postJson('/api/v1/device/enroll', $this->enrollPayload($token))
            ->assertStatus(422)
            ->assertJsonValidationErrors('request_signing_public_key');

        $this->postJson('/api/v1/device/enroll', $this->enrollPayload($token, ['request_signing_public_key' => base64_encode('short')]))
            ->assertStatus(422);

        // The failed attempts did not consume the token.
        [$public] = $this->newRequestSigningKeypair();
        $this->postJson('/api/v1/device/enroll', $this->enrollPayload($token, ['request_signing_public_key' => $public]))->assertStatus(201);
    }

    public function test_enrolment_token_is_single_use_and_registers_the_key(): void
    {
        $token = $this->makeEnrollmentToken();
        [$public, $secret] = $this->newRequestSigningKeypair();
        $payload = $this->enrollPayload($token, ['request_signing_public_key' => $public]);

        $first = $this->postJson('/api/v1/device/enroll', $payload)->assertStatus(201);
        $this->postJson('/api/v1/device/enroll', $payload)->assertStatus(422);

        $deviceId = (string) $first->json('device_id');
        $this->assertTrue(DeviceIdentity::query()->where('device_id', $deviceId)->where('identity_type', 'request_signing_ed25519')->exists());
        $this->assertSame(1, Device::query()->count());
        // The new device must sign from its very first request in the default `required` mode.
        app(SettingsService::class)->set('device_auth.mode', 'required');
        $this->postJson('/api/v1/device/heartbeat', ['device_id' => $deviceId, 'agent_version' => '2.0.0'])->assertStatus(401);
        $this->signedDevicePost('/api/v1/device/heartbeat', ['device_id' => $deviceId, 'agent_version' => '2.0.0'], $deviceId, $secret)->assertOk();
    }

    public function test_enrolment_is_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/v1/device/enroll', ['enrollment_token' => 'x'])->assertStatus(422);
        }

        $this->postJson('/api/v1/device/enroll', ['enrollment_token' => 'x'])->assertStatus(429);
    }

    public function test_oversized_inventory_is_refused(): void
    {
        $token = $this->makeEnrollmentToken();
        [$public] = $this->newRequestSigningKeypair();
        $payload = $this->enrollPayload($token, ['request_signing_public_key' => $public]);
        $payload['device_facts']['inventory'] = ['blob' => str_repeat('A', 600000)];

        $this->postJson('/api/v1/device/enroll', $payload)->assertStatus(413);
    }

    public function test_download_meta_requires_device_authentication(): void
    {
        [, , $version] = $this->makePackageVersion();
        app(SettingsService::class)->set('device_auth.mode', 'required');

        $this->getJson('/api/v1/device/packages/'.$version->id.'/download-meta')->assertStatus(401);
    }

    public function test_download_meta_is_limited_to_packages_assigned_to_the_device(): void
    {
        [, , $version] = $this->makePackageVersion();
        $assigned = $this->makeDevice();
        [, $assignedSecret] = $this->registerKey($assigned);
        $other = $this->makeDevice();
        [, $otherSecret] = $this->registerKey($other);

        $job = DmsJob::query()->create([
            'job_type' => 'install_package',
            'payload' => ['package_version_id' => $version->id],
            'target_type' => 'device',
            'target_id' => $assigned->id,
        ]);
        JobRun::query()->create(['job_id' => $job->id, 'device_id' => $assigned->id, 'status' => 'pending']);

        $uri = '/api/v1/device/packages/'.$version->id.'/download-meta';
        $this->signedDevicePost($uri, [], $assigned->id, $assignedSecret, 'GET')
            ->assertOk()
            ->assertJsonPath('package_version_id', $version->id);

        // Another (authenticated) device gets nothing, and the answer does not reveal that the version exists.
        $this->signedDevicePost($uri, [], $other->id, $otherSecret, 'GET')->assertStatus(404);
        $this->signedDevicePost('/api/v1/device/packages/'.Str::uuid().'/download-meta', [], $assigned->id, $assignedSecret, 'GET')->assertStatus(404);
    }

    public function test_download_meta_does_not_cross_tenants(): void
    {
        [, $package, $version] = $this->makePackageVersion();
        $tenantA = (string) Str::uuid();
        $device = $this->makeDevice();
        // Moving rows between tenants is a platform-only operation.
        \App\Support\Tenancy::runAsPlatform(function () use ($package, $device, $tenantA): void {
            $package->forceFill(['tenant_id' => $tenantA])->save();
            $device->forceFill(['tenant_id' => (string) Str::uuid()])->save();
        });
        [, $secret] = $this->registerKey($device);
        $job = DmsJob::query()->withoutGlobalScopes()->create([
            'job_type' => 'install_package',
            'payload' => ['package_version_id' => $version->id],
            'target_type' => 'device',
            'target_id' => $device->id,
        ]);
        JobRun::query()->create(['job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);

        $this->signedDevicePost('/api/v1/device/packages/'.$version->id.'/download-meta', [], $device->id, $secret, 'GET')
            ->assertStatus(404);
    }

    public function test_the_behaviour_ingest_token_is_stored_hashed_and_still_authenticates(): void
    {
        app(SettingsService::class)->set('device_auth.mode', 'required');
        $token = $this->makeEnrollmentToken();
        [$public, $secret] = $this->newRequestSigningKeypair();
        $response = $this->postJson('/api/v1/device/enroll', $this->enrollPayload($token, ['request_signing_public_key' => $public]))->assertStatus(201);
        $deviceId = (string) $response->json('device_id');
        $plain = (string) $response->json('bootstrap.behavior_ingest_token');
        $this->assertSame(64, strlen($plain));

        $tags = Device::query()->findOrFail($deviceId)->tags;
        $this->assertArrayNotHasKey('behavior_ingest_token', $tags['security']);
        $this->assertSame(hash('sha256', $plain), $tags['security']['behavior_ingest_token_hash']);
        $this->assertStringNotContainsString($plain, json_encode(Device::query()->findOrFail($deviceId)->toArray()));

        // The device header token still works, a wrong one does not, and later check-ins never re-send the secret.
        $payload = ['device_id' => $deviceId, 'events' => [['event_type' => 'app_launch', 'occurred_at' => now()->toIso8601String(), 'process_name' => 'a.exe']]];
        $this->withHeader('X-DMS-Behavior-Token', $plain);
        $this->signedBehavior($payload, $deviceId, $secret, $plain)->assertSuccessful();
        $this->signedBehavior($payload, $deviceId, $secret, 'not-the-token')->assertStatus(401);

        $checkin = $this->signedDevicePost('/api/v1/device/checkin', ['device_id' => $deviceId], $deviceId, $secret)->assertOk();
        $this->assertNull($checkin->json('bootstrap.behavior_ingest_token'));
    }

    public function test_a_legacy_plaintext_ingest_token_is_migrated_to_a_hash_on_checkin(): void
    {
        $device = $this->makeDevice();
        $device->forceFill(['tags' => ['security' => ['behavior_ingest_token' => 'legacy-plain-token']]])->save();

        app(\App\Domain\Common\DeviceIngestionAuthService::class)->ensureBehaviorIngestToken($device);

        $tags = $device->fresh()->tags;
        $this->assertArrayNotHasKey('behavior_ingest_token', $tags['security']);
        $this->assertSame(hash('sha256', 'legacy-plain-token'), $tags['security']['behavior_ingest_token_hash']);
    }

    private function signedBehavior(array $payload, string $deviceId, string $secret, string $behaviorToken)
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $uri = '/api/v1/device/behavior-log';
        $timestamp = (string) now()->timestamp;
        $nonce = base64_encode(random_bytes(16));
        $message = implode("\n", ['POST', $uri, $timestamp, $nonce, $deviceId, hash('sha256', (string) $json)]);

        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DMS_DEVICE_ID' => $deviceId,
            'HTTP_X_DMS_TIMESTAMP' => $timestamp,
            'HTTP_X_DMS_NONCE' => $nonce,
            'HTTP_X_DMS_SIGNATURE' => base64_encode(sodium_crypto_sign_detached($message, $secret)),
            'HTTP_X_DMS_BEHAVIOR_TOKEN' => $behaviorToken,
        ], $json);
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
     * @return array{0:DeviceIdentity,1:string}
     */
    private function registerKey(Device $device, bool $revoked = false): array
    {
        [$public, $secret] = $this->newRequestSigningKeypair();
        $identity = DeviceIdentity::query()->create([
            'device_id' => $device->id,
            'identity_type' => 'request_signing_ed25519',
            'public_key_pem' => $public,
            'valid_from' => now()->subDay(),
            'valid_to' => now()->addYear(),
            'revoked' => $revoked,
        ]);

        return [$identity, $secret];
    }

    private function makeEnrollmentToken(): string
    {
        $raw = Str::random(40);
        EnrollmentToken::query()->create([
            'id' => (string) Str::uuid(),
            'token_hash' => hash('sha256', $raw),
            'expires_at' => now()->addHour(),
        ]);

        return $raw;
    }

    /**
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private function enrollPayload(string $token, array $extra = []): array
    {
        return array_merge([
            'enrollment_token' => $token,
            'device_facts' => [
                'hostname' => 'ENROLL-PC',
                'os_name' => 'Windows 11',
                'os_version' => '23H2',
                'agent_version' => '2.0.0',
            ],
        ], $extra);
    }

    /**
     * @return array{0:null,1:PackageModel,2:PackageVersion}
     */
    private function makePackageVersion(): array
    {
        $package = PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Tool',
            'slug' => 'tool-'.Str::lower(Str::random(5)),
            'package_type' => 'exe',
        ]);
        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $package->id,
            'version' => '1.0.0',
            'install_args' => ['license_key' => 'SECRET-LICENSE'],
            'detection_rules' => ['type' => 'file', 'value' => 'C:\\x.exe'],
        ]);
        PackageFile::query()->create([
            'id' => (string) Str::uuid(),
            'package_version_id' => $version->id,
            'file_name' => 'tool.exe',
            'source_uri' => 'https://example.test/tool.exe',
            'size_bytes' => 1,
            'sha256' => str_repeat('a', 64),
        ]);

        return [null, $package, $version];
    }
}

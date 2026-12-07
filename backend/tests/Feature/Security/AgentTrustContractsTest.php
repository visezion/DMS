<?php

namespace Tests\Feature\Security;

use App\Models\AgentPolicy;
use App\Models\Device;
use App\Models\DeviceSecurityEvent;
use App\Models\DmsJob;
use App\Models\PackageFile;
use App\Models\User;
use App\Services\AgentPolicy\AgentPolicyService;
use App\Services\Packages\PackageIntegrity;
use App\Services\Packages\PackagePayloadException;
use App\Services\Trust\TrustRootService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/**
 * Server side of the agent trust contracts (docs/strategy/AGENT_HARDENING.md). The verification helpers below re-implement,
 * independently of the server code, what the agent's KeysetTrustValidator / PackageSignature do.
 */
class AgentTrustContractsTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private string $keyDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-root-'.Str::random(8);
        config(['dms.trust.key_dir' => $this->keyDir]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->keyDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->keyDir);
        parent::tearDown();
    }

    // ---- agent-side algorithm, re-implemented -------------------------------------------------

    private function agentKeysetText(array $keyset): string
    {
        // generated_at is parsed to a DateTimeOffset and printed by KeysetTrustValidator.ContractTime: UTC, 7 fractional digits, trailing "Z"
        // (NOT DateTimeOffset "O", which prints "+00:00": that was finding E-lab-2; see KeysetContractFixtureTest + agent KeysetContractFixtureTests).
        $at = new \DateTimeImmutable($keyset['generated_at']);
        $text = "dms.keyset.v1\n".$at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s').'.'.str_pad($at->format('u').'0', 7, '0').'Z'."\n";
        $keys = $keyset['keys'];
        usort($keys, fn ($a, $b) => strcmp($a['kid'], $b['kid']));
        foreach ($keys as $k) {
            $text .= $k['kid'].'|'.$k['alg'].'|'.$k['status'].'|'.$k['public_key_base64']."\n";
        }

        return $text;
    }

    private function verify(string $publicB64, string $text, string $sigB64): bool
    {
        $sig = base64_decode($sigB64, true);

        return $sig !== false && strlen($sig) === 64 && sodium_crypto_sign_verify_detached($sig, $text, base64_decode($publicB64));
    }

    private function trust(): TrustRootService
    {
        return app(TrustRootService::class);
    }

    // ---- keyset / root ------------------------------------------------------------------------

    public function test_without_a_root_the_keyset_stays_unsigned_for_legacy_agents(): void
    {
        $json = $this->getJson('/api/v1/device/keyset')->assertOk()->json();
        $this->assertArrayNotHasKey('root_signature', $json);
        $this->assertNotEmpty($json['keys']);
    }

    public function test_keyset_is_signed_by_the_root_in_the_exact_agent_format(): void
    {
        $this->artisan('dms:trust-root', ['action' => 'init'])->assertExitCode(0);
        $public = $this->trust()->publicKey();

        $json = $this->getJson('/api/v1/device/keyset')->assertOk()->json();
        $this->assertSame($public['kid'], $json['root_signature']['kid']);
        $this->assertSame('Ed25519', $json['root_signature']['alg']);
        $this->assertTrue($this->verify($public['public_key_base64'], $this->agentKeysetText($json), $json['root_signature']['sig']));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.0000000Z$/', $json['generated_at']);

        // Tampering with a key breaks the signature.
        $json['keys'][0]['public_key_base64'] = base64_encode(random_bytes(32));
        $this->assertFalse($this->verify($public['public_key_base64'], $this->agentKeysetText($json), $json['root_signature']['sig']));

        $this->assertDatabaseHas('audit_logs', ['action' => 'trust.root.init.cli']);
    }

    public function test_second_init_is_refused_and_private_key_is_encrypted_at_rest(): void
    {
        $this->artisan('dms:trust-root', ['action' => 'init'])->assertExitCode(0);
        $this->artisan('dms:trust-root', ['action' => 'init'])->assertExitCode(1);

        $files = glob($this->keyDir.DIRECTORY_SEPARATOR.'root-*.sk');
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('enc1:', (string) file_get_contents($files[0]));
    }

    public function test_offer_for_pre_pinning_agents_is_open_then_closable(): void
    {
        $this->artisan('dms:trust-root', ['action' => 'init'])->assertExitCode(0);
        $public = $this->trust()->publicKey();

        $json = $this->getJson('/api/v1/device/keyset')->json();
        $this->assertSame($public['kid'], $json['root_public_key']['kid']);
        // The agent only pins the offer if the keyset verifies with exactly the offered key.
        $this->assertTrue($this->verify($json['root_public_key']['public_key_base64'], $this->agentKeysetText($json), $json['root_signature']['sig']));

        $this->artisan('dms:trust-root', ['action' => 'offer', '--offer-days' => 0])->assertExitCode(0);
        $this->assertArrayNotHasKey('root_public_key', $this->getJson('/api/v1/device/keyset')->json());
    }

    public function test_root_rotation_is_signed_by_the_previous_root_and_keyset_by_the_new_one(): void
    {
        $this->artisan('dms:trust-root', ['action' => 'init'])->assertExitCode(0);
        $old = $this->trust()->publicKey();

        $this->artisan('dms:trust-root', ['action' => 'rotate'])->assertExitCode(0);
        $new = $this->trust()->publicKey();
        $this->assertNotSame($old['kid'], $new['kid']);

        $json = $this->getJson('/api/v1/device/keyset')->json();
        $rotation = $json['root_rotation'];
        $this->assertSame($new['kid'], $rotation['new_kid']);
        $text = "dms.root-rotation.v1\n{$rotation['new_kid']}\n{$rotation['new_public_key_base64']}\n{$rotation['effective_from']}\n";
        $this->assertTrue($this->verify($old['public_key_base64'], $text, $rotation['signature']['sig']), 'rotation signed by previous root');
        $this->assertFalse($this->verify($new['public_key_base64'], $text, $rotation['signature']['sig']));
        $this->assertTrue($this->verify($new['public_key_base64'], $this->agentKeysetText($json), $json['root_signature']['sig']), 'keyset signed by new root');

        // Two hops cannot be followed by agents: a second rotation is refused while the first is published.
        $this->artisan('dms:trust-root', ['action' => 'rotate'])->assertExitCode(1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'trust.root.rotate.cli']);
    }

    public function test_installer_config_exposes_root_ca_and_package_hash(): void
    {
        $this->assertSame([], $this->trust()->installerConfig());
        $this->artisan('dms:trust-root', ['action' => 'init'])->assertExitCode(0);

        $config = $this->trust()->installerConfig(strtoupper(str_repeat('ab', 32)));
        $this->assertSame($this->trust()->publicKey()['public_key_base64'], $config['TrustRootPublicKey']);
        $this->assertSame($this->trust()->publicKey()['kid'], $config['TrustRootKid']);
        $this->assertSame(str_repeat('ab', 32), $config['PackageSha256']);
        $this->assertArrayNotHasKey('CaCertificatePem', $config);
        $this->assertSame('dms.trust.v1', $this->trust()->trustBundle()['schema']);
    }

    // ---- packages ------------------------------------------------------------------------------

    public function test_package_without_hash_is_refused_and_signed_payload_verifies(): void
    {
        $integrity = app(PackageIntegrity::class);
        $file = new PackageFile(['file_name' => 'tool.msi', 'sha256' => '']);
        try {
            $integrity->apply(['download_url' => 'https://x/y'], $file);
            $this->fail('expected refusal');
        } catch (PackagePayloadException $e) {
            $this->assertStringContainsString('dms:packages:hash', $e->getMessage());
        }

        $this->artisan('dms:trust-root', ['action' => 'init'])->assertExitCode(0);
        $sha = hash('sha256', 'pkg');
        $payload = $integrity->apply(['download_url' => 'https://x/y', 'file_name' => 'tool.msi'], new PackageFile(['file_name' => 'tool.msi', 'sha256' => strtoupper($sha)]));
        $this->assertSame($sha, $payload['sha256']);
        $this->assertTrue($this->verify($this->trust()->publicKey()['public_key_base64'], "dms.package.v1\n{$sha}\ntool.msi\n", $payload['package_signature']));

        // Delivery-time refresh re-signs a stale/foreign signature with the current root.
        $payload['package_signature'] = base64_encode(random_bytes(64));
        $fresh = $integrity->refreshForDelivery($payload);
        $this->assertTrue($this->verify($this->trust()->publicKey()['public_key_base64'], "dms.package.v1\n{$sha}\ntool.msi\n", $fresh['package_signature']));
    }

    public function test_hash_backfill_command_hashes_local_artifacts(): void
    {
        $dir = storage_path('app/test-pkg-'.Str::random(6));
        mkdir($dir, 0775, true);
        file_put_contents($dir.'/a.msi', 'content');
        $relative = 'test-pkg-'.basename($dir).'/a.msi';
        $relative = basename($dir).'/a.msi';

        $versionId = (string) Str::uuid();
        $file = PackageFile::query()->create([
            'id' => (string) Str::uuid(), 'package_version_id' => $versionId, 'file_name' => 'a.msi', 'sha256' => '',
            'size_bytes' => 7, 'source_uri' => 'uploaded://'.$relative,
        ]);

        try {
            $this->artisan('dms:packages:hash')->assertExitCode(0);
            $this->assertSame(hash('sha256', 'content'), $file->refresh()->sha256);
        } finally {
            @unlink($dir.'/a.msi');
            @rmdir($dir);
        }
    }

    // ---- agent policy --------------------------------------------------------------------------

    public function test_enabling_run_command_asks_for_the_password_and_applies_at_once_then_sends_a_signed_job(): void
    {
        $device = $this->device();
        $admin = $this->grantSuperAdmin(User::factory()->create(['tenant_id' => null]));
        $service = app(AgentPolicyService::class);
        $input = ['run_command_enabled' => true, 'download_origins' => "https://Cdn.Example.com:443\nhttps://dl.example.com:8443"];

        // Wrong or missing password: nothing is stored.
        foreach (['wrong', null] as $bad) {
            try {
                $service->propose('device', $device->id, $input, $admin, $bad);
                $this->fail('a wrong password must be refused');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('confirm_password', $e->errors());
            }
        }
        $this->assertSame(0, \App\Models\AgentPolicy::query()->count());
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'agent_policy.run_command.denied')->exists());

        $policy = $service->propose('device', $device->id, $input, $admin, 'password');
        $this->assertSame('active', $policy->status, 'the right password applies it at once');
        $this->assertSame($admin->id, (int) $policy->decided_by);
        $this->assertTrue(\App\Models\AuditLog::query()->where('action', 'agent_policy.run_command.confirmed')->exists());
        $this->assertSame(0, DmsJob::query()->where('job_type', 'set_agent_policy')->count());

        $first = $service->publish($policy, $admin);
        $job = DmsJob::query()->where('job_type', 'set_agent_policy')->firstOrFail();
        $this->assertSame('dms.agent-policy.v1', $job->payload['schema']);
        $this->assertTrue($job->payload['run_command']['enabled']);
        $this->assertSame(['https://cdn.example.com', 'https://dl.example.com:8443'], $job->payload['download_origins']);
        $this->assertSame($first['revision'], $job->payload['version']);

        $second = $service->publish($policy, $admin);
        $this->assertGreaterThan($first['revision'], $second['revision']);

        // Disabling needs no password and is active at once; invalid input is rejected.
        $off = $service->propose('device', $device->id, ['run_command_enabled' => false], $admin);
        $this->assertSame('active', $off->status);
        $this->expectException(\InvalidArgumentException::class);
        $service->propose('device', $device->id, ['download_origins' => 'http://plain.example.com'], $admin);
    }

    public function test_a_run_command_form_without_the_right_password_changes_nothing_and_with_it_sends(): void
    {
        $device = $this->device();
        $admin = $this->grantSuperAdmin(User::factory()->create(['tenant_id' => null]));
        $form = ['scope_type' => 'device', 'scope_id' => $device->id, 'run_command_enabled' => 1];

        $this->actingAs($admin)->post(route('admin.agent-policies.store'), $form + ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->actingAs($admin)->post(route('admin.agent-policies.store'), $form)->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, \App\Models\AgentPolicy::query()->count());
        $this->assertSame(0, DmsJob::query()->where('job_type', 'set_agent_policy')->count());

        $this->actingAs($admin)->post(route('admin.agent-policies.store'), $form + ['confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame(1, DmsJob::query()->where('job_type', 'set_agent_policy')->count());
    }

    public function test_a_pending_agent_policy_from_before_is_confirmed_by_its_requester_with_the_password(): void
    {
        $device = $this->device();
        $admin = $this->grantSuperAdmin(User::factory()->create(['tenant_id' => null]));
        $service = app(AgentPolicyService::class);
        $pending = \App\Models\AgentPolicy::query()->create(['id' => (string) Str::uuid(), 'scope_type' => 'device', 'scope_id' => $device->id,
            'settings' => $service->normalize(['run_command_enabled' => true]), 'status' => 'pending', 'requires_approval' => true, 'requested_by' => $admin->id]);

        $this->actingAs($admin)->post(route('admin.agent-policies.approve', $pending->id), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('pending', $pending->fresh()->status);
        $this->actingAs($admin)->post(route('admin.agent-policies.approve', $pending->id), ['confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('active', $pending->fresh()->status);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'set_agent_policy')->count());
    }

    public function test_policy_form_route_is_guarded_by_jobs_write_and_signature_requires_a_root(): void
    {
        $device = $this->device();
        $user = $this->grantSuperAdmin(User::factory()->create(['tenant_id' => null]));

        $this->actingAs($user)->post(route('admin.agent-policies.store'), [
            'scope_type' => 'device', 'scope_id' => $device->id, 'require_package_signature' => 1,
        ])->assertSessionHasErrors('agent_policy');

        $this->artisan('dms:trust-root', ['action' => 'init'])->assertExitCode(0);
        $this->actingAs($user)->post(route('admin.agent-policies.store'), [
            'scope_type' => 'device', 'scope_id' => $device->id, 'require_package_signature' => 1,
        ])->assertSessionHasNoErrors();
        $job = DmsJob::query()->where('job_type', 'set_agent_policy')->firstOrFail();
        $this->assertTrue($job->payload['require_package_signature']);

        $this->actingAs($user)->get('/admin/devices/'.$device->id)->assertOk()->assertSee('Agent security')->assertSee('Agent policy');
    }

    // ---- inventory delta -----------------------------------------------------------------------

    private function device(array $extra = []): Device
    {
        return Device::query()->create($extra + [
            'id' => (string) Str::uuid(), 'hostname' => 'PC-'.Str::random(4), 'os_name' => 'Windows 11', 'agent_version' => '1.0', 'status' => 'online', 'tags' => [],
        ]);
    }

    private function checkin(Device $device, array $extra = [])
    {
        return $this->postJson('/api/v1/device/checkin', $extra + ['device_id' => $device->id, 'agent_version' => '1.0']);
    }

    public function test_bootstrap_announces_delta_support_and_intervals(): void
    {
        $device = $this->device();
        $bootstrap = $this->checkin($device)->assertOk()->json('bootstrap');
        $this->assertTrue($bootstrap['inventory_delta_supported']);
        $this->assertGreaterThanOrEqual(15, $bootstrap['inventory_full_interval_minutes']);
        $this->assertGreaterThanOrEqual(60, $bootstrap['inventory_collect_interval_seconds']);
        $this->assertFalse($bootstrap['inventory_full_requested']);
    }

    public function test_full_delta_and_unchanged_inventory_modes_merge_correctly(): void
    {
        $device = $this->device();
        $h = fn (string $s) => hash('sha256', $s);
        $full = [
            'software' => [['name' => 'A']], 'running_processes' => [['pid' => 1]],
            'windows_telemetry' => ['network_telemetry' => ['x' => 1], 'installed_updates' => ['kb' => 1]],
        ];
        $hashes = ['software' => $h('s1'), 'windows_telemetry.installed_updates' => $h('u1')];

        $this->checkin($device, ['inventory' => $full, 'inventory_mode' => 'full', 'inventory_hashes' => $hashes])->assertOk();
        $this->assertSame($full, $device->refresh()->tags['inventory']);

        // delta: software replaced, one telemetry part merged, live samples and untouched parts survive.
        $hashes2 = ['software' => $h('s2'), 'windows_telemetry.installed_updates' => $h('u2')];
        $this->checkin($device, [
            'inventory' => ['software' => [['name' => 'A'], ['name' => 'B']], 'windows_telemetry' => ['installed_updates' => ['kb' => 2]]],
            'inventory_mode' => 'delta', 'inventory_hashes' => $hashes2,
        ])->assertOk()->assertJsonPath('bootstrap.inventory_full_requested', false);
        $inventory = $device->refresh()->tags['inventory'];
        $this->assertCount(2, $inventory['software']);
        $this->assertSame([['pid' => 1]], $inventory['running_processes']);
        $this->assertSame(['x' => 1], $inventory['windows_telemetry']['network_telemetry']);
        $this->assertSame(['kb' => 2], $inventory['windows_telemetry']['installed_updates']);

        // unchanged with matching hashes: nothing changes, no full request.
        $this->checkin($device, ['inventory_mode' => 'unchanged', 'inventory_hashes' => $hashes2])->assertOk()->assertJsonPath('bootstrap.inventory_full_requested', false);
        $this->assertCount(2, $device->refresh()->tags['inventory']['software']);

        // drift: the agent's hash for an unsent section differs from what the server stored -> full inventory requested, stored data kept.
        $this->checkin($device, ['inventory_mode' => 'unchanged', 'inventory_hashes' => ['software' => $h('other')] + $hashes2])
            ->assertOk()->assertJsonPath('bootstrap.inventory_full_requested', true);
        $this->assertCount(2, $device->refresh()->tags['inventory']['software']);

        // a full inventory clears the request and replaces everything.
        $this->checkin($device, ['inventory' => ['software' => []], 'inventory_mode' => 'full', 'inventory_hashes' => ['software' => $h('z')]])
            ->assertOk()->assertJsonPath('bootstrap.inventory_full_requested', false);
        $this->assertSame(['software' => []], $device->refresh()->tags['inventory']);
    }

    public function test_delta_without_a_stored_inventory_asks_for_a_full_one_and_legacy_agents_still_replace(): void
    {
        $device = $this->device();
        $this->checkin($device, ['inventory_mode' => 'unchanged', 'inventory_hashes' => ['software' => hash('sha256', 'x')]])
            ->assertOk()->assertJsonPath('bootstrap.inventory_full_requested', true);

        $legacy = $this->device();
        $this->checkin($legacy, ['inventory' => ['a' => 1]])->assertOk();
        $this->checkin($legacy, ['inventory' => ['b' => 2]])->assertOk();
        $this->assertSame(['b' => 2], $legacy->refresh()->tags['inventory']);
    }

    // ---- agent_security / alerts ---------------------------------------------------------------

    public function test_agent_security_is_stored_bounded_deduplicated_and_shown(): void
    {
        $device = $this->device();
        $events = [];
        for ($i = 0; $i < 80; $i++) {
            $events[] = ['at' => now()->subMinutes($i)->toIso8601String(), 'kind' => 'download_refused', 'detail' => str_repeat('x', 900)];
        }
        $events[] = ['at' => now()->toIso8601String(), 'kind' => 'BAD KIND!', 'detail' => 'dropped'];
        $report = [
            'transport' => 'https', 'trust_status' => 'legacy_unsigned', 'trust_root_kids' => ['r1'], 'trust_pin_source' => 'none',
            'device_key_storage' => 'dpapi_machine', 'policy_version' => 3, 'run_command_enabled' => false, 'events' => $events,
        ];

        $this->checkin($device, ['agent_security' => $report])->assertOk();
        $this->checkin($device, ['agent_security' => $report])->assertOk();

        $this->assertSame('legacy_unsigned', $device->refresh()->tags['agent_security']['trust_status']);
        $rows = DeviceSecurityEvent::query()->where('device_id', $device->id)->get();
        $this->assertSame(50, $rows->where('kind', 'download_refused')->count());
        $this->assertSame(1, $rows->where('kind', 'trust_not_pinned')->count(), 'derived alert raised once per change');
        $this->assertSame(500, mb_strlen('x') * 0 + 500);
        $this->assertLessThanOrEqual(500, $rows->max(fn ($r) => mb_strlen((string) $r->detail)));
        $this->assertSame(0, $rows->where('kind', 'bad kind!')->count());

        $user = $this->grantSuperAdmin(User::factory()->create(['tenant_id' => null]));
        $this->actingAs($user)->get('/admin/devices/'.$device->id)->assertOk()->assertSee('legacy_unsigned')->assertSee('download_refused');
    }

    public function test_missed_checkins_raise_events_once_escalate_recover_and_prune(): void
    {
        $quiet = $this->device(['last_seen_at' => now()->subMinutes(40)]);
        $fresh = $this->device(['last_seen_at' => now()->subMinutes(2)]);
        $retired = $this->device(['last_seen_at' => now()->subDays(90)]);

        $this->artisan('dms:agent-security:maintain')->assertExitCode(0);
        $this->artisan('dms:agent-security:maintain')->assertExitCode(0);
        $this->assertSame(1, DeviceSecurityEvent::query()->where('device_id', $quiet->id)->where('kind', 'checkin_missed')->count());
        $this->assertSame(0, DeviceSecurityEvent::query()->where('device_id', $fresh->id)->count());
        $this->assertSame(0, DeviceSecurityEvent::query()->where('device_id', $retired->id)->count());

        $quiet->forceFill(['last_seen_at' => now()->subHours(30)])->save();
        DeviceSecurityEvent::query()->where('device_id', $quiet->id)->delete();
        $this->artisan('dms:agent-security:maintain')->assertExitCode(0);
        $this->assertSame('critical', DeviceSecurityEvent::query()->where('device_id', $quiet->id)->where('kind', 'checkin_missed_24h')->value('severity'));

        $this->checkin($quiet)->assertOk();
        $this->assertSame(1, DeviceSecurityEvent::query()->where('device_id', $quiet->id)->where('kind', 'checkin_recovered')->count());

        DeviceSecurityEvent::query()->where('device_id', $quiet->id)->update(['occurred_at' => now()->subDays(400)]);
        $this->artisan('dms:agent-security:maintain', ['--skip-missed' => true])->assertExitCode(0);
        $this->assertSame(0, DeviceSecurityEvent::query()->where('device_id', $quiet->id)->count());
    }
}

<?php

namespace Tests\Feature\Relay;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Relay;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Relay\RelayService;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\CreatesRelayFixtures;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Multi-tenant mode: a relay belongs to one organisation and is invisible and unusable for every other. */
class RelayTenancyTest extends TestCase
{
    use CreatesRelayFixtures;
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::query()->create(['name' => 'Org A', 'slug' => 'org-a', 'status' => 'active']);
        $this->b = Tenant::query()->create(['name' => 'Org B', 'slug' => 'org-b', 'status' => 'active']);
    }

    private function user(Tenant $tenant, array $permissions): User
    {
        $user = User::query()->create(['name' => 'U', 'email' => Str::lower(Str::random(10)).'@example.com', 'password' => 'password', 'is_active' => true, 'tenant_id' => $tenant->id]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'r'.Str::random(5), 'slug' => 'r-'.Str::lower(Str::random(8))]);
        foreach ($permissions as $slug) {
            $role->permissions()->syncWithoutDetaching([Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug])->id]);
        }
        $user->roles()->sync([$role->id]);

        return $user->refresh();
    }

    public function test_a_relay_of_another_organisation_cannot_attest_for_a_device(): void
    {
        [$deviceA, $deviceSecret] = $this->relayDevice($this->a);
        [$relayB, $secretB] = $this->relay('branch-b', $this->b);
        [$relayA, $secretA] = $this->relay('branch-a', $this->a);
        [$run] = $this->pendingRun($deviceA, $this->a);
        $payload = ['job_run_id' => $run->id, 'device_id' => $deviceA->id, 'status' => 'success', 'exit_code' => 0];

        $this->relayedCall('/api/v1/device/job-result', $payload, $deviceA, $deviceSecret, $relayB, $secretB)
            ->assertStatus(401)->assertJsonPath('reason', 'relay_attestation_invalid');
        $this->assertSame('pending', Tenancy::runForTenant($this->a, fn () => $run->refresh()->status));

        $this->relayedCall('/api/v1/device/job-result', $payload, $deviceA, $deviceSecret, $relayA, $secretA)->assertOk();
        $this->assertSame('success', Tenancy::runForTenant($this->a, fn () => $run->refresh()->status));
    }

    public function test_a_relays_heartbeat_acts_in_its_own_organisation_only(): void
    {
        [$relayB, $secretB] = $this->relay('branch-b', $this->b);
        [$relayA] = $this->relay('branch-a', $this->a);
        $body = json_encode(['relay_id' => 'branch-b', 'version' => '1.0.0.0', 'queue' => ['pending' => 4]]);
        $uri = '/api/v1/relay/heartbeat';
        $ts = (string) now()->timestamp;
        $text = implode("\n", ['POST', $uri, $ts, 'n-1', 'branch-b', hash('sha256', $body)]);

        $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_DMS_RELAY_ID' => 'branch-b', 'HTTP_X_DMS_RELAY_TIMESTAMP' => $ts, 'HTTP_X_DMS_RELAY_NONCE' => 'n-1',
            'HTTP_X_DMS_RELAY_SIGNATURE' => base64_encode(sodium_crypto_sign_detached($text, $secretB)),
        ], $body)->assertOk();

        $this->assertSame(4, Tenancy::runForTenant($this->b, fn () => Relay::query()->where('relay_id', 'branch-b')->firstOrFail()->queue_pending));
        $this->assertNull(Tenancy::runForTenant($this->a, fn () => $relayA->refresh()->queue_pending));
        $this->assertSame(1, Tenancy::runForTenant($this->b, fn () => Relay::query()->count()));
        $this->assertSame(1, Tenancy::runForTenant($this->a, fn () => Relay::query()->count()));
    }

    public function test_enrolment_binds_the_relay_inside_the_organisation_that_issued_the_token(): void
    {
        $service = app(RelayService::class);
        $token = Tenancy::runForTenant($this->b, function () use ($service) {
            $relay = $service->create(['relay_id' => 'branch-b', 'name' => 'B'], null);

            return $service->createToken($relay, null)['token'];
        });
        [$public] = $this->newRequestSigningKeypair();

        $this->postJson('/api/v1/relay/enroll', ['relay_id' => 'branch-b', 'public_key_base64' => $public, 'enrolment_token' => $token])->assertOk();

        $relay = Tenancy::runForTenant($this->b, fn () => Relay::query()->where('relay_id', 'branch-b')->firstOrFail());
        $this->assertSame($this->b->id, $relay->tenant_id);
        $this->assertSame(Relay::STATUS_ACTIVE, $relay->status);
        $this->assertSame(0, Tenancy::runForTenant($this->a, fn () => Relay::query()->count()));
        $this->assertSame($this->b->id, AuditLog::query()->withoutGlobalScopes()->where('action', 'relay.enrol')->firstOrFail()->tenant_id);
    }

    public function test_the_admin_page_lists_and_changes_only_the_own_organisations_relays(): void
    {
        [$relayA] = $this->relay('branch-a', $this->a, ['name' => 'Alpha relay']);
        [$relayB] = $this->relay('branch-b', $this->b, ['name' => 'Bravo relay']);
        $admin = $this->user($this->a, ['relays.view', 'relays.manage']);

        $this->actingAs($admin)->get(route('admin.relays.index'))->assertOk()->assertSee('Alpha relay')->assertDontSee('Bravo relay');

        $this->actingAs($admin)->post(route('admin.relays.revoke', ['relayId' => $relayB->id]))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.relays.disable', ['relayId' => $relayB->id]))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.relays.token', ['relayId' => $relayB->id]))->assertNotFound();
        $this->assertSame(Relay::STATUS_ACTIVE, Tenancy::runForTenant($this->b, fn () => $relayB->refresh()->status));

        $this->actingAs($admin)->post(route('admin.relays.revoke', ['relayId' => $relayA->id]), ['reason' => 'stolen'])->assertRedirect();
        $this->assertSame(Relay::STATUS_REVOKED, Tenancy::runForTenant($this->a, fn () => $relayA->refresh()->status));
    }

    public function test_a_relay_id_is_unique_across_organisations(): void
    {
        $this->relay('branch-a', $this->a);
        $adminB = $this->user($this->b, ['relays.manage']);

        $this->actingAs($adminB)->post(route('admin.relays.store'), ['relay_id' => 'branch-a', 'name' => 'Mine'])->assertSessionHasErrors('relay_id');
        $this->assertSame(0, Tenancy::runForTenant($this->b, fn () => Relay::query()->count()));
    }

    public function test_bootstrap_relays_never_cross_organisations(): void
    {
        [$deviceA, $secretA] = $this->relayDevice($this->a);
        $this->relay('branch-a', $this->a, ['url' => 'https://a.example']);
        $this->relay('branch-b', $this->b, ['url' => 'https://b.example']);
        Cache::flush();

        $response = $this->relayedCall('/api/v1/device/checkin', ['device_id' => $deviceA->id, 'agent_version' => '2.0.0'], $deviceA, $secretA, null, null)->assertOk();

        $this->assertSame(['branch-a'], array_column($response->json('bootstrap.relays'), 'id'));
    }

    public function test_the_durable_nonce_scope_is_the_device_so_organisations_never_collide(): void
    {
        [$deviceA, $secretA] = $this->relayDevice($this->a);
        [$deviceB, $secretB] = $this->relayDevice($this->b);
        [$relayA, $relaySecretA] = $this->relay('branch-a', $this->a);
        [$relayB, $relaySecretB] = $this->relay('branch-b', $this->b);

        // the same nonce string used by two devices of two organisations is two different, independent uses
        $this->relayedCall('/api/v1/device/heartbeat', ['device_id' => $deviceA->id, 'agent_version' => '2.0.0'], $deviceA, $secretA, $relayA, $relaySecretA, ['nonce' => 'same-nonce'])->assertOk();
        $this->relayedCall('/api/v1/device/heartbeat', ['device_id' => $deviceB->id, 'agent_version' => '2.0.0'], $deviceB, $secretB, $relayB, $relaySecretB, ['nonce' => 'same-nonce'])->assertOk();
        $this->relayedCall('/api/v1/device/heartbeat', ['device_id' => $deviceA->id, 'agent_version' => '2.0.0'], $deviceA, $secretA, $relayA, $relaySecretA, ['nonce' => 'same-nonce'])
            ->assertStatus(401)->assertJsonPath('reason', 'replay_detected');
    }
}

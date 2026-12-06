<?php

namespace Tests\Feature\Identity;

use App\Models\Identity\IdentityLogonEvent;
use App\Models\Identity\IdentityLogonService;
use App\Models\Tenant;
use App\Services\Identity\Logon\LogonServiceManager;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Windows sign-in is tenant-scoped: each organisation has its own service token, events and pages. */
class WindowsSignInTenancyTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private string $tokenDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokenDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-logon-tenant-'.bin2hex(random_bytes(4));
        config(['dms.identity_token_dir' => $this->tokenDir]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tokenDir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tokenDir);
        parent::tearDown();
    }

    /** @return array{0:Tenant,1:string} tenant and the plain token read from its token file */
    private function org(string $slug): array
    {
        $tenant = Tenant::query()->create(['name' => 'Org '.$slug, 'slug' => $slug, 'status' => 'active']);
        $token = Tenancy::runForTenant($tenant, function () {
            $manager = app(LogonServiceManager::class);
            $manager->enable(null);
            $manager->setAllowLegacy($manager->current(), true, null); // these tests exercise the bearer-only channel; sealed delivery has its own test

            return trim((string) file_get_contents($manager->tokenPath()));
        });

        return [$tenant, $token];
    }

    /** @return array<string,mixed> */
    private function event(string $user): array
    {
        return ['at' => now()->subMinute()->toIso8601String(), 'request_id' => (string) Str::uuid(), 'username' => $user, 'computer' => 'PC', 'op' => 'logon', 'result' => 'ok', 'latency_ms' => 50];
    }

    public function test_each_organisation_has_its_own_token_file_service_and_events(): void
    {
        [$a, $tokenA] = $this->org('org-a');
        [$b, $tokenB] = $this->org('org-b');
        $this->assertNotSame($tokenA, $tokenB);
        $this->assertFileExists($this->tokenDir.DIRECTORY_SEPARATOR.'service-'.$a->id.'.token');
        $this->assertFileExists($this->tokenDir.DIRECTORY_SEPARATOR.'service-'.$b->id.'.token');

        $this->postJson('/api/v1/identity/logon-events', ['events' => [$this->event('alice-of-a')]], ['Authorization' => 'Bearer '.$tokenA])->assertOk()->assertJson(['accepted' => 1]);
        $this->postJson('/api/v1/identity/logon-events', ['events' => [$this->event('bob-of-b'), $this->event('bea-of-b')]], ['Authorization' => 'Bearer '.$tokenB])->assertOk()->assertJson(['accepted' => 2]);

        $this->assertSame(['alice-of-a'], Tenancy::runForTenant($a, fn () => IdentityLogonEvent::query()->pluck('username')->all()));
        $this->assertSame(['bea-of-b', 'bob-of-b'], Tenancy::runForTenant($b, fn () => IdentityLogonEvent::query()->orderBy('username')->pluck('username')->all()));
        $this->assertSame($a->id, Tenancy::runAsPlatform(fn () => IdentityLogonEvent::query()->where('username', 'alice-of-a')->value('tenant_id')));
        $this->assertSame(1, Tenancy::runForTenant($a, fn () => IdentityLogonService::query()->count()));

        // the same request id in another organisation is not a duplicate: idempotency is per service
        $shared = $this->event('shared');
        $this->postJson('/api/v1/identity/logon-events', ['events' => [$shared]], ['Authorization' => 'Bearer '.$tokenA])->assertOk()->assertJson(['accepted' => 1]);
        $this->postJson('/api/v1/identity/logon-events', ['events' => [$shared]], ['Authorization' => 'Bearer '.$tokenB])->assertOk()->assertJson(['accepted' => 1]);
    }

    public function test_a_token_never_reads_another_organisations_configuration(): void
    {
        [$a, $tokenA] = $this->org('org-a');
        [$b, $tokenB] = $this->org('org-b');
        Tenancy::runForTenant($a, fn () => app(\App\Services\Identity\Logon\LogonSettings::class)->set(['tile_label' => 'Org A tile']));
        Tenancy::runForTenant($b, fn () => app(\App\Services\Identity\Logon\LogonSettings::class)->set(['tile_label' => 'Org B tile']));

        $this->getJson('/api/v1/identity/service/health', ['Authorization' => 'Bearer '.$tokenA])->assertStatus(405);
        $this->postJson('/api/v1/identity/service/health', ['version' => '9.9'], ['Authorization' => 'Bearer '.$tokenA])->assertOk();
        $this->assertSame('9.9', Tenancy::runForTenant($a, fn () => IdentityLogonService::query()->value('version')));
        $this->assertNull(Tenancy::runForTenant($b, fn () => IdentityLogonService::query()->value('version')));
        $this->getJson('/api/v1/identity/service/config', ['Authorization' => 'Bearer '.$tokenB])->assertOk()->assertJsonPath('policy.service_port', 9443);
    }
}

<?php

namespace Tests\Feature\Security;

use App\Models\Device;
use App\Services\Packages\PackageIntegrity;
use App\Services\Trust\TrustRootService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lab finding E-lab-3: agent 1.7.0 never pinned the trust root and refused root-signed packages as "invalid", so it could not take the
 * update that fixes it. At delivery the package signature is attached only for devices that report a pinned root; the SHA-256 stays.
 */
class PackageSignatureDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function device(?string $trustStatus): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'LAB-PC-'.Str::random(4),
            'os_name' => 'Windows',
            'os_version' => '10.0.26300',
            'status' => 'online',
            'last_seen_at' => now(),
            'agent_version' => '1.7.0',
            'tags' => $trustStatus === null ? [] : ['agent_security' => ['trust_status' => $trustStatus]],
        ]);
    }

    public function test_signature_is_kept_for_pinned_devices_and_left_off_for_unpinned_ones(): void
    {
        $this->app->make(TrustRootService::class)->init();
        $payload = ['download_url' => 'https://dms.test/x', 'sha256' => str_repeat('a', 64), 'file_name' => 'dms-agent.zip'];
        $integrity = $this->app->make(PackageIntegrity::class);

        $pinned = $integrity->refreshForDelivery($payload, $this->device('pinned'));
        $this->assertNotEmpty($pinned['package_signature'] ?? null);

        foreach (['legacy_unsigned', 'not_provisioned', 'unknown', null] as $status) {
            $unpinned = $integrity->refreshForDelivery($payload + ['package_signature' => 'stale'], $this->device($status));
            $this->assertArrayNotHasKey('package_signature', $unpinned, 'status '.var_export($status, true));
            $this->assertSame(str_repeat('a', 64), $unpinned['sha256']);
        }

        // Without a device (job creation, previews) the behaviour is unchanged: signed when a root exists.
        $this->assertNotEmpty($integrity->refreshForDelivery($payload)['package_signature'] ?? null);
    }
}

<?php

namespace Tests\Feature\Web;

use App\Models\Device;
use App\Models\Permission;
use App\Models\PkiCertificate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceReenrollRevokesCertificatesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Ops', 'slug' => 'ops-'.Str::lower(Str::random(6))]);
        $permission = Permission::query()->firstOrCreate(['slug' => 'devices.write'], ['id' => (string) Str::uuid(), 'name' => 'devices.write']);
        $role->permissions()->sync([$permission->id]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    private function deviceWithCertificate(): Device
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => 'PC-9', 'os_name' => 'Windows', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.7.0',
        ]);
        PkiCertificate::query()->create([
            'kind' => 'device', 'serial' => 'abc123', 'subject' => '/CN='.$device->id, 'sans' => [], 'fingerprint_sha256' => str_repeat('a', 64),
            'device_id' => $device->id, 'status' => 'active', 'not_before' => now()->subDay(), 'not_after' => now()->addDays(60),
            'certificate_pem' => "-----BEGIN CERTIFICATE-----\n-----END CERTIFICATE-----\n",
        ]);

        return $device;
    }

    public function test_reenroll_revokes_the_devices_client_certificates(): void
    {
        $device = $this->deviceWithCertificate();

        $this->actingAs($this->admin())->post('/admin/devices/'.$device->id.'/reenroll')->assertRedirect();

        $cert = PkiCertificate::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('revoked', $cert->status);
        $this->assertNotNull($cert->revoked_at);
    }

    public function test_force_delete_revokes_the_devices_client_certificates(): void
    {
        $device = $this->deviceWithCertificate();
        $admin = $this->admin();
        $admin->forceFill(['password' => 'password123'])->save();

        $this->actingAs($admin)->post('/admin/devices/'.$device->id.'/force-delete', ['admin_password' => 'password123'])->assertRedirect();

        $this->assertSame('revoked', PkiCertificate::query()->where('device_id', $device->id)->value('status'));
    }
}

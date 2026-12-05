<?php

namespace Tests\Feature\Api;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminApiHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function actAsAdmin(): User
    {
        $user = User::query()->create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password123', 'is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'R', 'slug' => 'r']);
        $ids = [];
        foreach (['devices.write', 'jobs.write'] as $slug) {
            $ids[] = Permission::query()->create(['id' => (string) Str::uuid(), 'name' => $slug, 'slug' => $slug])->id;
        }
        $role->permissions()->sync($ids);
        $user->roles()->sync([$role->id]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function device(): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => 'PC-1', 'os_name' => 'Windows', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.7.0',
        ]);
    }

    public function test_device_patch_validates_status_and_tags(): void
    {
        $this->actAsAdmin();
        $device = $this->device();

        $this->patchJson('/api/v1/admin/devices/'.$device->id, ['status' => 'bogus'])->assertStatus(422);
        $this->patchJson('/api/v1/admin/devices/'.$device->id, ['tags' => 'not-an-array'])->assertStatus(422);
        $this->patchJson('/api/v1/admin/devices/'.$device->id, ['status' => 'quarantined'])->assertOk();
        $this->assertSame('quarantined', $device->fresh()->status);
    }

    public function test_job_creation_rejects_unknown_targets(): void
    {
        $this->actAsAdmin();

        $this->postJson('/api/v1/admin/jobs', [
            'job_type' => 'run_command', 'payload' => ['command' => 'whoami'], 'target_type' => 'device', 'target_id' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->postJson('/api/v1/admin/jobs', [
            'job_type' => 'run_command', 'payload' => ['command' => 'whoami'], 'target_type' => 'group', 'target_id' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_uninstall_confirmation_fields_cannot_be_forged_by_the_caller(): void
    {
        $admin = $this->actAsAdmin();
        $device = $this->device();

        $this->postJson('/api/v1/admin/jobs', [
            'job_type' => 'uninstall_agent',
            'payload' => ['admin_confirmed_by_user_id' => 'someone-else', 'admin_confirmation_ttl_minutes' => 99999, 'admin_confirmation_nonce' => 'fixed'],
            'target_type' => 'device', 'target_id' => $device->id,
        ])->assertStatus(201);

        $payload = DmsJob::query()->firstOrFail()->payload;
        $this->assertSame((string) $admin->id, (string) $payload['admin_confirmed_by_user_id']);
        $this->assertSame(30, $payload['admin_confirmation_ttl_minutes']);
        $this->assertNotSame('fixed', $payload['admin_confirmation_nonce']);
    }
}

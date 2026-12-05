<?php

namespace Tests\Feature\Imaging;

use App\Domain\Remediation\ProtectionJobGuard;
use App\Models\Device;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Imaging\ImageDeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Imaging jobs are created only by the Imaging pages: never through the generic job API, never by AI or remediation, never retried. */
class ImagingJobReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_imaging_jobs_are_reserved_person_only_and_never_retried(): void
    {
        $user = User::query()->create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password123', 'is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'R', 'slug' => 'r']);
        $role->permissions()->sync([Permission::query()->create(['id' => (string) Str::uuid(), 'name' => 'jobs.write', 'slug' => 'jobs.write'])->id]);
        $user->roles()->sync([$role->id]);
        Sanctum::actingAs($user, ['*']);
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC-1', 'os_name' => 'Windows', 'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.8.0']);

        foreach (ImageDeploymentService::JOB_TYPES as $type) {
            $this->postJson('/api/v1/admin/jobs', ['job_type' => $type, 'payload' => ['deployment_id' => 'x'], 'target_type' => 'device', 'target_id' => $device->id])
                ->assertStatus(403);
            $this->assertTrue(ImageDeploymentService::disablesAutoRetry($type));
        }
        $this->assertFalse(ImageDeploymentService::isImagingJobType('install_package'));
    }
}

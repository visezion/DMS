<?php

namespace Tests\Feature\Security;

use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Packages\PackageDeliveryService;
use App\Services\Packages\PackagePayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PackageStoragePathTraversalTest extends TestCase
{
    use RefreshDatabase;

    private function file(array $attrs): PackageFile
    {
        return new PackageFile($attrs + ['id' => (string) Str::uuid(), 'file_name' => 'a.bin', 'sha256' => str_repeat('a', 64), 'size_bytes' => 1]);
    }

    public function test_resolvers_reject_paths_that_leave_storage_app(): void
    {
        foreach (['../../.env', 'package-artifacts/../../.env', '..\\..\\.env', 'C:/Windows/win.ini', "a/b\0c", './x'] as $bad) {
            $viaMeta = $this->file(['signature_metadata' => ['storage_path' => $bad]]);
            $viaUri = $this->file(['source_uri' => 'uploaded://'.$bad]);
            foreach ([$viaMeta, $viaUri] as $f) {
                $this->assertNull(app(PackageDeliveryService::class)->resolvePackageArtifactStoragePath($f), $bad);
                $this->assertNull(app(PackagePayloadBuilder::class)->resolveArtifactStoragePath($f), $bad);
            }
        }

        $ok = $this->file(['signature_metadata' => ['storage_path' => 'package-artifacts/p/v/a.msi']]);
        $this->assertSame('package-artifacts/p/v/a.msi', app(PackageDeliveryService::class)->resolvePackageArtifactStoragePath($ok));
    }

    public function test_api_add_version_cannot_plant_a_storage_path(): void
    {
        $user = User::query()->create(['name' => 'A', 'email' => 'p@example.com', 'password' => 'password123', 'is_active' => true]);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'R', 'slug' => 'r']);
        $perm = Permission::query()->create(['id' => (string) Str::uuid(), 'name' => 'packages.write', 'slug' => 'packages.write']);
        $role->permissions()->sync([$perm->id]);
        $user->roles()->sync([$role->id]);
        Sanctum::actingAs($user, ['*']);

        $package = PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => 'P', 'slug' => 'p', 'package_type' => 'msi']);
        $body = [
            'version' => '1.0', 'detection_rules' => ['type' => 'file', 'value' => 'x'],
            'file' => ['file_name' => 'a.msi', 'source_uri' => 'https://example.com/a.msi', 'size_bytes' => 5, 'sha256' => str_repeat('A', 64),
                'signature_metadata' => ['storage_path' => '../../.env', 'note' => 'keep']],
        ];

        $this->postJson('/api/v1/admin/packages/'.$package->id.'/versions', $body)->assertStatus(201);
        $stored = PackageFile::query()->firstOrFail();
        $this->assertSame(['note' => 'keep'], $stored->signature_metadata);
        $this->assertSame(str_repeat('a', 64), $stored->sha256);

        $bad = $body;
        $bad['file']['source_uri'] = 'uploaded://../../.env';
        $this->postJson('/api/v1/admin/packages/'.$package->id.'/versions', $bad)->assertStatus(422);

        $bad = $body;
        $bad['file']['file_name'] = '..\\..\\evil.exe';
        $this->postJson('/api/v1/admin/packages/'.$package->id.'/versions', $bad)->assertStatus(422);

        $this->postJson('/api/v1/admin/packages/'.Str::uuid().'/versions', $body)->assertNotFound();
    }
}

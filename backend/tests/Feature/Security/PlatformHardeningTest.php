<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\KeyMaterial;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CommandEnvelopeSigner;
use App\Services\Settings\SettingsService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionMethod;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/**
 * S-3, S-5, S-6, S-7, S-11, S-14, S-25: no default credentials, encrypted signing key, platform.admin gating,
 * no bypass switch / .env writes, safe uploads and SSRF-safe hashing.
 */
class PlatformHardeningTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Horse-Battery-9';

    public function test_seeding_outside_testing_creates_no_default_admin(): void
    {
        $this->app['env'] = 'production';

        (new RolePermissionSeeder())->run();

        $this->assertSame(0, User::query()->withoutGlobalScopes()->count());
        $this->assertTrue(Permission::query()->where('slug', 'platform.admin')->exists());
        $this->assertFalse(User::query()->where('email', 'admin@example.com')->exists());
    }

    public function test_setup_command_creates_the_first_admin_with_a_generated_password_and_only_once(): void
    {
        $this->artisan('dms:setup', ['--email' => 'first@example.test', '--generate-password' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Generated password')
            ->assertExitCode(0);

        $admin = User::query()->where('email', 'first@example.test')->firstOrFail();
        $this->assertTrue($admin->hasPermission('platform.admin'));
        $this->assertFalse(\Hash::check('admin123', $admin->password));

        $this->artisan('dms:setup', ['--email' => 'second@example.test', '--generate-password' => true, '--no-interaction' => true])
            ->assertExitCode(1);
        $this->assertSame(1, User::query()->withoutGlobalScopes()->count());
    }

    public function test_setup_command_rejects_weak_passwords(): void
    {
        $this->artisan('dms:setup', ['--email' => 'a@example.test', '--password' => 'admin123', '--no-interaction' => true])->assertExitCode(1);
        $this->artisan('dms:setup', ['--email' => 'a@example.test', '--password' => 'short', '--no-interaction' => true])->assertExitCode(1);
        $this->assertSame(0, User::query()->withoutGlobalScopes()->count());
    }

    public function test_the_signing_key_is_encrypted_at_rest_and_legacy_plaintext_is_upgraded(): void
    {
        $signer = app(CommandEnvelopeSigner::class);
        $key = $signer->rotate();
        $path = $key->metadata['private_key_path'];
        $contents = (string) file_get_contents($path);
        $this->assertStringStartsWith('enc1:', $contents);

        $envelope = ['command_id' => 'c1', 'device_id' => 'd1'];
        $before = $signer->signEnvelope($envelope, 'digest', $key->kid);
        $this->assertSame($key->kid, $before['kid']);

        // Simulate a key file written by an older version (plaintext base64): still usable, re-encrypted on read.
        $secret = base64_decode(\Crypt::decryptString(substr($contents, 5)), true);
        file_put_contents($path, base64_encode($secret));
        $after = $signer->signEnvelope($envelope, 'digest', $key->kid);
        $this->assertSame($before['sig'], $after['sig']);
        $this->assertStringStartsWith('enc1:', (string) file_get_contents($path));
        $this->assertStringNotContainsString(base64_encode($secret), (string) file_get_contents($path));

        @unlink($path);
    }

    public function test_tenant_admin_with_jobs_write_cannot_rotate_the_signing_key(): void
    {
        $tenantAdmin = $this->grantTenantPermissions(User::factory()->create(['tenant_id' => null]), ['jobs.write']);
        $kidBefore = KeyMaterial::query()->where('purpose', 'command_signing')->count();

        $this->actingAs($tenantAdmin)->post(route('admin.ops.rotate-key'), ['confirm_password' => 'x'])->assertForbidden();
        $this->assertSame($kidBefore, KeyMaterial::query()->where('purpose', 'command_signing')->count());
    }

    public function test_a_tenant_super_admin_slug_is_not_a_platform_admin(): void
    {
        $tenant = Str::uuid()->toString();
        $user = User::factory()->create(['tenant_id' => $tenant]);
        $role = Role::query()->withoutGlobalScope('tenant')->create(['id' => (string) Str::uuid(), 'slug' => 'super-admin', 'name' => 'x', 'tenant_id' => $tenant]);
        $user->roles()->attach($role->id);

        $this->assertFalse($user->fresh()->hasPermission('platform.admin'));
        $this->actingAs($user->fresh())->post(route('admin.ops.rotate-key'), ['confirm_password' => 'x'])->assertForbidden();
        $this->actingAs($user->fresh())->post(route('admin.agent.releases.autobuild'))->assertForbidden();
        // The web launcher for the agent backend was removed (the server runs it as a service): nobody can start processes from a page.
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.agent.backend.start'));
        $this->actingAs($user->fresh())->post('/admin/agent/backend/start')->assertNotFound();
        $this->actingAs($user->fresh())->post(route('admin.settings.https-app-url'), ['app_url' => 'https://x.test'])->assertForbidden();
        $this->actingAs($user->fresh())->post(route('admin.settings.environment-posture'), [])->assertForbidden();
    }

    public function test_platform_admin_rotation_needs_password_confirmation_and_is_audited(): void
    {
        $admin = $this->platformAdmin();
        app(CommandEnvelopeSigner::class)->ensureActiveKey();
        $count = KeyMaterial::query()->where('purpose', 'command_signing')->count();

        $this->actingAs($admin)->post(route('admin.ops.rotate-key'), ['confirm_password' => 'wrong'])->assertSessionHasErrors('rotate_key');
        $this->assertSame($count, KeyMaterial::query()->where('purpose', 'command_signing')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'keys.rotate.denied.web')->exists());

        $this->actingAs($admin)->post(route('admin.ops.rotate-key'), ['confirm_password' => self::PASSWORD])->assertSessionHasNoErrors();
        $this->assertSame($count + 1, KeyMaterial::query()->where('purpose', 'command_signing')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'keys.rotate.requested.web')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'keys.rotate.web')->exists());
    }

    public function test_the_signature_bypass_switch_is_gone(): void
    {
        $admin = $this->platformAdmin();

        $this->assertFalse(\Route::has('admin.settings.signature-bypass'));
        $this->actingAs($admin)->post('/admin/settings/signature-bypass', ['signature_bypass_enabled' => 1])->assertStatus(404);
        $this->actingAs($admin)->get(route('admin.settings'))->assertOk()->assertDontSee('DMS_SIGNATURE_BYPASS');
    }

    public function test_runtime_settings_go_to_the_database_and_never_to_env(): void
    {
        $admin = $this->platformAdmin();
        $envPath = base_path('.env');
        $hash = is_file($envPath) ? md5_file($envPath) : null;

        $this->actingAs($admin)->post(route('admin.settings.https-app-url'), ['app_url' => 'https://dms.example.test', 'enforce_secure_cookie' => 1])
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.settings.environment-posture'), ['app_env' => 'local', 'disable_debug_mode' => 1, 'secure_session_cookies' => 1])
            ->assertSessionHasNoErrors();

        $settings = app(SettingsService::class);
        $settings->flush();
        $this->assertSame('https://dms.example.test', $settings->get('app.url'));
        $this->assertTrue($settings->get('session.secure_cookie'));
        $this->assertTrue($settings->get('app.force_debug_off'));
        $this->assertSame($hash, is_file($envPath) ? md5_file($envPath) : null);
        $this->assertSame('testing', config('app.env'));
    }

    public function test_settings_service_is_typed_and_closed(): void
    {
        $settings = app(SettingsService::class);

        $this->expectException(InvalidArgumentException::class);
        $settings->set('device_auth.mode', 'off');
    }

    public function test_settings_service_rejects_unknown_keys_and_out_of_range_values(): void
    {
        $settings = app(SettingsService::class);
        foreach ([['nope', 1], ['auth.token_ttl_minutes', 1], ['auth.token_ttl_minutes', 'abc']] as [$key, $value]) {
            try {
                $settings->set($key, $value);
                $this->fail("{$key} should be rejected");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_uploaded_avatar_is_stored_outside_public_with_a_server_chosen_extension(): void
    {
        $admin = $this->platformAdmin();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $file = $this->realUpload('photo.jpg', $png);

        $this->actingAs($admin)->post(route('admin.profile.update'), [
            'name' => $admin->name,
            'email' => $admin->email,
            'avatar' => $file,
        ])->assertSessionHasNoErrors();

        $url = (string) data_get(\App\Models\ControlPlaneSetting::query()->where('key', 'users.profile.'.$admin->id)->first()?->value, 'value.avatar_url');
        $this->assertMatchesRegularExpression('#^/uploads/avatars/[a-z0-9-]+\.png$#', $url);
        $this->assertFileDoesNotExist(public_path($url));
        $this->assertFileExists(storage_path('app/uploads/avatars/'.basename($url)));

        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'image/png');
        $this->get('/uploads/avatars/..%2F..%2F.env')->assertNotFound();
        $this->get('/uploads/avatars/evil.php')->assertNotFound();
        @unlink(storage_path('app/uploads/avatars/'.basename($url)));
    }

    public function test_non_image_content_is_refused_as_an_avatar(): void
    {
        $admin = $this->platformAdmin();
        $file = $this->realUpload('shell.png', '<?php echo 1; ?>');

        $this->actingAs($admin)->post(route('admin.profile.update'), [
            'name' => $admin->name,
            'email' => $admin->email,
            'avatar' => $file,
        ])->assertSessionHasErrors();
    }

    public function test_hash_fetch_refuses_redirects_into_private_ranges_and_bad_schemes(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data'])]);
        $controller = app(\App\Services\Packages\RemoteArtifactService::class);
        $method = new ReflectionMethod($controller, 'computeRemoteArtifactSha256');

        foreach (['http://93.184.216.34/pkg.exe' => 'Link-local|Private', 'file:///etc/passwd' => 'Only http', 'http://127.0.0.1/x' => 'Private', 'http://10.0.0.5/x' => 'Private'] as $url => $expected) {
            try {
                $method->invoke($controller, $url);
                $this->fail("{$url} must be refused");
            } catch (\RuntimeException $e) {
                $this->assertMatchesRegularExpression('/'.$expected.'/', $e->getMessage());
            }
        }
    }

    public function test_the_debug_script_is_not_shipped(): void
    {
        $this->assertFileDoesNotExist(base_path('tmp_check_job_state.php'));
    }

    /** A real temp file (content-sniffed by finfo, unlike UploadedFile::fake()). */
    private function realUpload(string $clientName, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'dms');
        file_put_contents($path, $content);

        return new UploadedFile($path, $clientName, null, null, true);
    }

    private function platformAdmin(): User
    {
        $user = User::factory()->create(['tenant_id' => null, 'password' => self::PASSWORD, 'is_active' => true]);
        $role = $this->seedPlatformRole();
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user->refresh();
    }

    private function seedPlatformRole(): Role
    {
        $role = Role::query()->firstOrCreate(['slug' => 'super-admin', 'tenant_id' => null], ['id' => (string) Str::uuid(), 'name' => 'Super Admin']);
        $permission = Permission::query()->firstOrCreate(['slug' => 'platform.admin'], ['name' => 'platform.admin']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);

        return $role;
    }
}

<?php

namespace App\Services\Setup;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CommandEnvelopeSigner;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * First-run setup: permissions, the platform super-admin role, the default tenant and the first administrator.
 * There is no default password anywhere: the caller supplies one or lets generatePassword() make one.
 */
class InitialSetupService
{
    public const MIN_PASSWORD_LENGTH = 12;

    public const PERMISSION_SLUGS = [
        'devices.read', 'devices.write', 'devices.diagnose',
        'groups.read', 'groups.write',
        'packages.read', 'packages.write',
        'policies.read', 'policies.write',
        'jobs.read', 'jobs.write',
        'audit.read',
        'access.read', 'access.write',
        'health.read',
        'risk.read', 'risk.write',
        'incidents.read', 'incidents.review',
        'assistant.use', 'assistant.convert',
        'remediation.read', 'remediation.plan', 'remediation.execute', 'remediation.approve',
        'autonomy.manage',
        'autonomous.read', 'autonomous.manage', 'autonomous.approve', 'autonomous.execute',
        'protection.view', 'protection.operate', 'protection.manage', 'protection.recovery', 'protection.releases',
        'power.view', 'power.manage',
        'software_usage.view', 'software_usage.manage',
        'platform.admin',
    ];

    public function hasAnyUser(): bool
    {
        return User::query()->withoutGlobalScopes()->exists();
    }

    public function generatePassword(): string
    {
        return Str::random(20);
    }

    public function assertPasswordAcceptable(string $password, bool $enforce = true): void
    {
        if (! $enforce) {
            return;
        }
        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new InvalidArgumentException('Password must be at least '.self::MIN_PASSWORD_LENGTH.' characters.');
        }
        if (in_array(strtolower($password), ['admin123', 'password', 'password123', 'changeme', 'administrator'], true)) {
            throw new InvalidArgumentException('Password is too common.');
        }
    }

    /**
     * Idempotent: permissions, the platform super-admin role (all permissions) and the default tenant.
     */
    public function ensureRbac(string $tenantName = 'Default Tenant', string $tenantSlug = 'default'): Role
    {
        app(CommandEnvelopeSigner::class)->ensureActiveKey();

        foreach (self::PERMISSION_SLUGS as $slug) {
            Permission::query()->firstOrCreate(['slug' => $slug], ['id' => (string) Str::uuid(), 'name' => $slug]);
        }

        $slug = Str::slug($tenantSlug) ?: 'default';
        $tenant = Tenant::query()->firstOrCreate(['slug' => $slug], [
            'id' => (string) Str::uuid(),
            'name' => trim($tenantName) !== '' ? trim($tenantName) : 'Default Tenant',
            'status' => 'active',
            'settings' => [],
        ]);
        if ($tenant->status !== 'active') {
            $tenant->forceFill(['status' => 'active'])->save();
        }

        $role = Role::query()->firstOrCreate(['slug' => 'super-admin', 'tenant_id' => null], [
            'id' => (string) Str::uuid(),
            'name' => 'Super Admin',
        ]);
        $role->permissions()->sync(Permission::query()->pluck('id'));

        return $role;
    }

    /**
     * @param  bool  $enforcePolicy  false only for test fixtures seeded under APP_ENV=testing
     */
    public function createAdmin(string $name, string $email, string $password, bool $enforcePolicy = true): User
    {
        $this->assertPasswordAcceptable($password, $enforcePolicy);
        $email = strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid e-mail address is required.');
        }

        $role = $this->ensureRbac();
        $admin = User::query()->withoutGlobalScopes()->firstOrCreate(['email' => $email], [
            'tenant_id' => null,
            'name' => trim($name) !== '' ? trim($name) : 'DMS Admin',
            'password' => Hash::make($password),
            'is_active' => true,
        ]);
        if (! empty($admin->tenant_id)) {
            $admin->forceFill(['tenant_id' => null])->save();
        }
        $admin->roles()->syncWithoutDetaching([$role->id]);

        return $admin;
    }
}

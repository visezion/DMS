<?php

namespace Database\Seeders;

use App\Services\Setup\InitialSetupService;
use Illuminate\Database\Seeder;
use InvalidArgumentException;

/**
 * Seeds permissions, the platform super-admin role and the default tenant. It never invents credentials:
 * the first administrator is created only when DMS_SEED_ADMIN_EMAIL and DMS_SEED_ADMIN_PASSWORD are both set
 * (and the password passes the policy). Otherwise run `php artisan dms:setup`.
 * Under APP_ENV=testing a fixture admin is created so test suites keep their fixtures.
 */
class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $setup = app(InitialSetupService::class);

        $tenantName = trim((string) env('DMS_SEED_TENANT_NAME', 'Default Tenant'));
        $tenantSlug = trim((string) env('DMS_SEED_TENANT_SLUG', 'default'));
        $setup->ensureRbac($tenantName !== '' ? $tenantName : 'Default Tenant', $tenantSlug !== '' ? $tenantSlug : 'default');

        $testing = app()->environment('testing');
        $adminName = trim((string) env('DMS_SEED_ADMIN_NAME', 'DMS Admin'));
        $adminEmail = trim((string) env('DMS_SEED_ADMIN_EMAIL', $testing ? 'admin@example.com' : ''));
        $adminPassword = trim((string) env('DMS_SEED_ADMIN_PASSWORD', $testing ? 'admin123' : ''));

        if ($adminEmail === '' || $adminPassword === '') {
            $this->command?->warn('No administrator seeded (DMS_SEED_ADMIN_EMAIL / DMS_SEED_ADMIN_PASSWORD not set). Run: php artisan dms:setup');

            return;
        }

        try {
            $setup->createAdmin($adminName, $adminEmail, $adminPassword, enforcePolicy: ! $testing);
        } catch (InvalidArgumentException $exception) {
            $this->command?->error('Administrator not seeded: '.$exception->getMessage().' Run: php artisan dms:setup');
        }
    }
}

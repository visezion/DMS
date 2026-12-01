<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The tenant (organisation) the current request / job / command acts for.
 *
 * Fail-closed contract (see docs/strategy/TENANCY.md):
 *  - `tenantId()` is the resolved tenant: an explicit one (middleware, device auth, job restore, Tenancy::runForTenant)
 *    or, only in a standalone install, the single default organisation (same code path, resolved lazily).
 *  - `null` means "unresolved": tenant-scoped models then throw, they never return every organisation's rows.
 *  - Platform mode (`isPlatform()`) is an explicit opt-in (Tenancy::runAsPlatform, audited all-organisations switch).
 */
class TenantContext
{
    private ?string $tenantId = null;

    private bool $platform = false;

    private ?string $defaultTenantId = null;

    /** @var array<string,array{tenant:?string,platform:bool}> */
    private array $jobSnapshots = [];

    public function setTenantId(?string $tenantId): void
    {
        $value = is_string($tenantId) ? trim($tenantId) : null;
        $this->tenantId = $value !== '' ? $value : null;
        if ($this->tenantId !== null) {
            $this->platform = false;
        }
        $this->syncDatabase();
    }

    public function setPlatform(bool $platform): void
    {
        $this->platform = $platform;
        if ($platform) {
            $this->tenantId = null;
        }
        $this->syncDatabase();
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->platform = false;
        $this->syncDatabase();
    }

    /** Explicitly selected tenant only (never the standalone default). */
    public function explicitTenantId(): ?string
    {
        return $this->tenantId;
    }

    /** Resolved tenant: explicit, else the standalone install's default organisation. */
    public function tenantId(): ?string
    {
        if ($this->tenantId !== null) {
            return $this->tenantId;
        }

        return self::standalone() ? $this->defaultTenantId() : null;
    }

    public function hasTenant(): bool
    {
        return $this->tenantId() !== null;
    }

    public function isPlatform(): bool
    {
        return $this->platform && $this->tenantId === null;
    }

    public static function standalone(): bool
    {
        return (bool) config('dms.standalone_mode', true);
    }

    /**
     * The organisation of a standalone install: the oldest active tenant, created on first use when none exists.
     * Returns null before the tenants table exists (fresh install mid-migration).
     */
    public function defaultTenantId(): ?string
    {
        if ($this->defaultTenantId !== null) {
            return $this->defaultTenantId;
        }

        try {
            if (! Schema::hasTable('tenants')) {
                return null;
            }

            $id = Tenant::query()->where('status', 'active')->orderBy('created_at')->orderBy('id')->value('id')
                ?? Tenant::query()->orderBy('created_at')->orderBy('id')->value('id');
            if (! is_string($id) || $id === '') {
                $tenant = Tenant::query()->create([
                    'name' => (string) config('dms.default_tenant_name', 'Default organisation'),
                    'slug' => 'default',
                    'status' => 'active',
                ]);
                $id = (string) $tenant->id;
            }

            return $this->defaultTenantId = $id;
        } catch (Throwable) {
            return null;
        }
    }

    public function forgetDefaultTenant(): void
    {
        $this->defaultTenantId = null;
    }

    /** @return array{tenant:?string,platform:bool} */
    public function snapshot(): array
    {
        return ['tenant' => $this->tenantId, 'platform' => $this->platform];
    }

    /** @param array{tenant:?string,platform:bool} $snapshot */
    public function restore(array $snapshot): void
    {
        $this->tenantId = $snapshot['tenant'];
        $this->platform = $snapshot['platform'];
        $this->syncDatabase();
    }

    public function rememberJobSnapshot(string $jobKey): void
    {
        $this->jobSnapshots[$jobKey] = $this->snapshot();
    }

    public function restoreJobSnapshot(string $jobKey): void
    {
        if (isset($this->jobSnapshots[$jobKey])) {
            $this->restore($this->jobSnapshots[$jobKey]);
            unset($this->jobSnapshots[$jobKey]);
        }
    }

    /**
     * Defence in depth: PostgreSQL row-level-security policies key on app.tenant_id / app.platform
     * (migration 2026_12_01_000300). No effect on SQLite / MySQL.
     */
    private function syncDatabase(): void
    {
        try {
            $connection = DB::connection();
            if ($connection->getDriverName() !== 'pgsql') {
                return;
            }
            $connection->select("select set_config('app.tenant_id', ?, false), set_config('app.platform', ?, false)", [
                $this->tenantId ?? '',
                $this->isPlatform() ? 'on' : 'off',
            ]);
        } catch (Throwable) {
            // best effort: application-level scoping remains authoritative
        }
    }
}

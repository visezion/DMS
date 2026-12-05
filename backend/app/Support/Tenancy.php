<?php

namespace App\Support;

use App\Models\Tenant;
use Closure;

/**
 * Explicit entry points for changing tenant context. Everything outside a request (commands, scheduler, seeders,
 * tests, platform maintenance) must go through one of these in a multi-tenant install.
 */
final class Tenancy
{
    public static function context(): TenantContext
    {
        return app(TenantContext::class);
    }

    public static function currentId(): ?string
    {
        return self::context()->tenantId();
    }

    /** Run as platform: tenant-scoped models are not filtered. Use sparingly; every use is a review item. */
    public static function runAsPlatform(Closure $callback): mixed
    {
        $context = self::context();
        $snapshot = $context->snapshot();
        $context->setPlatform(true);
        try {
            return $callback();
        } finally {
            $context->restore($snapshot);
        }
    }

    /** Run for one organisation. */
    public static function runForTenant(Tenant|string $tenant, Closure $callback): mixed
    {
        $id = $tenant instanceof Tenant ? (string) $tenant->id : $tenant;
        $context = self::context();
        $snapshot = $context->snapshot();
        $context->setPlatform(false);
        $context->setTenantId($id);
        try {
            return $callback($tenant);
        } finally {
            $context->restore($snapshot);
        }
    }

    /** Scheduler / commands: run the callback once per active tenant, each under its own context. */
    public static function eachTenant(Closure $callback): void
    {
        $tenants = Tenant::query()->where('status', 'active')->orderBy('created_at')->get();
        foreach ($tenants as $tenant) {
            self::runForTenant($tenant, $callback);
        }
    }
}

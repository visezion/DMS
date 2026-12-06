<?php

namespace App\Models\Concerns;

use App\Exceptions\Tenancy\CrossTenantViolationException;
use App\Exceptions\Tenancy\MissingTenantContextException;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Fail-closed multi-tenancy for a model (docs/strategy/TENANCY.md).
 *
 *  - Reads: filtered to the current tenant. No resolved tenant => MissingTenantContextException (never "all rows").
 *    Only explicit platform mode (Tenancy::runAsPlatform / audited all-organisations switch) is unfiltered.
 *  - Creates: tenant_id is filled from the context, else from a declared parent row, else creation fails.
 *  - Writes: a row can neither be created in, nor moved to, another tenant; declared parents must be in the same tenant.
 *
 * Optional per-model overrides: tenantParents(), tenantAllowsPlatformRows(), tenantIncludesNullRows().
 */
trait BelongsToTenant
{
    /**
     * @var array<string,bool>
     */
    protected static array $tenantColumnCache = [];

    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder): void {
            $model = $builder->getModel();
            if (! static::hasTenantColumn($model)) {
                return;
            }

            $context = app(TenantContext::class);
            if ($context->isPlatform()) {
                return;
            }

            $tenantId = $context->tenantId();
            if ($tenantId === null) {
                throw new MissingTenantContextException($model::class);
            }

            $column = $model->qualifyColumn('tenant_id');
            if ($model->tenantIncludesNullRows()) {
                $builder->where(function (Builder $query) use ($column, $tenantId): void {
                    $query->where($column, $tenantId)->orWhereNull($column);
                });

                return;
            }

            $builder->where($column, $tenantId);
        });

        static::creating(function (Model $model): void {
            if (! static::hasTenantColumn($model)) {
                return;
            }

            $context = app(TenantContext::class);
            $explicit = $context->explicitTenantId();
            $current = $model->getAttribute('tenant_id');

            if (empty($current)) {
                // An explicit tenant_id = null on a model that has platform rows is a deliberate platform row, but only
                // outside a tenant context (inside one, the row always belongs to that tenant).
                if ($explicit === null
                    && $model->tenantAllowsPlatformRows()
                    && (array_key_exists('tenant_id', $model->getAttributes()) || TenantContext::standalone())) {
                    static::assertParentsInTenant($model, null);

                    return;
                }
                $tenantId = $explicit
                    ?? static::tenantFromParents($model)
                    ?? $context->tenantId();
                if ($tenantId === null) {
                    if ($model->tenantAllowsPlatformRows() && ($context->isPlatform() || $model->tenantPlatformRowsWithoutContext())) {
                        static::assertParentsInTenant($model, null);

                        return;
                    }
                    throw new MissingTenantContextException($model::class, 'tenant_id cannot be determined for this write.');
                }
                $model->setAttribute('tenant_id', $tenantId);
            } elseif ($explicit !== null && (string) $current !== $explicit) {
                throw new CrossTenantViolationException(sprintf('%s cannot be created in another tenant.', $model::class));
            }

            static::assertParentsInTenant($model, (string) $model->getAttribute('tenant_id'));
        });

        static::deleting(function (Model $model): void {
            if (static::hasTenantColumn($model)) {
                static::assertSharedRowWritable($model, app(TenantContext::class));
            }
        });

        static::updating(function (Model $model): void {
            if (! static::hasTenantColumn($model)) {
                return;
            }

            $context = app(TenantContext::class);
            static::assertSharedRowWritable($model, $context);
            if ($model->isDirty('tenant_id')) {
                $original = $model->getOriginal('tenant_id');
                $new = $model->getAttribute('tenant_id');
                $explicit = $context->explicitTenantId();
                $allowed = $context->isPlatform()
                    || (empty($original) && ($explicit === null || (string) $new === $explicit));
                if (! $allowed) {
                    throw new CrossTenantViolationException(sprintf('%s cannot be moved to another tenant.', $model::class));
                }
            }

            if (! empty($model->getAttribute('tenant_id'))) {
                static::assertParentsInTenant($model, (string) $model->getAttribute('tenant_id'), true);
            }
        });
    }

    protected static function assertSharedRowWritable(Model $model, TenantContext $context): void
    {
        if ($model->tenantSharedRows()
            && empty($model->getOriginal('tenant_id'))
            && $context->explicitTenantId() !== null
            && ! $context->isPlatform()) {
            throw new CrossTenantViolationException(sprintf('%s: a shared platform row cannot be changed from inside a tenant.', $model::class));
        }
    }

    public function scopeForTenant(Builder $query, string $tenantId): Builder
    {
        return $query
            ->withoutGlobalScope('tenant')
            ->where($this->qualifyColumn('tenant_id'), $tenantId);
    }

    /**
     * Foreign key => parent model class. Parents must belong to the same tenant (cross-tenant attachment is refused),
     * and the tenant of a new row is inherited from the first parent when no context is available.
     *
     * @return array<string,class-string<Model>>
     */
    public function tenantParents(): array
    {
        return [];
    }

    /** Rows without a tenant are legitimate platform rows (e.g. audit entries of platform actions, platform releases). */
    public function tenantAllowsPlatformRows(): bool
    {
        return false;
    }

    /** Platform rows may be written even with no context at all (append-only audit trail). */
    public function tenantPlatformRowsWithoutContext(): bool
    {
        return false;
    }

    /**
     * Shared catalogue rows: NULL-tenant rows (seeded defaults) are readable from every tenant (a tenant overrides them
     * with its own rows) but cannot be changed from inside a tenant.
     */
    public function tenantSharedRows(): bool
    {
        return false;
    }

    /**
     * Visible NULL-tenant rows: shared rows everywhere; in a standalone install every platform row, because the platform
     * *is* the one organisation there (and those rows predate tenancy).
     */
    public function tenantIncludesNullRows(): bool
    {
        return $this->tenantSharedRows()
            || ($this->tenantAllowsPlatformRows() && TenantContext::standalone());
    }

    protected static function tenantFromParents(Model $model): ?string
    {
        foreach ($model->tenantParents() as $foreignKey => $parentClass) {
            $value = $model->getAttribute($foreignKey);
            if ($value === null || $value === '') {
                continue;
            }
            $tenantId = static::parentTenantId($parentClass, $value);
            if (is_string($tenantId) && $tenantId !== '') {
                return $tenantId;
            }
        }

        return null;
    }

    protected static function assertParentsInTenant(Model $model, ?string $tenantId, bool $onlyDirty = false): void
    {
        foreach ($model->tenantParents() as $foreignKey => $parentClass) {
            if ($onlyDirty && ! $model->isDirty($foreignKey)) {
                continue;
            }
            $value = $model->getAttribute($foreignKey);
            if ($value === null || $value === '') {
                continue;
            }
            $parentTenant = static::parentTenantId($parentClass, $value);
            if ($parentTenant === null || $tenantId === null || $parentTenant !== $tenantId) {
                // Unknown parents are left to the database foreign key; known parents of another tenant are refused.
                if ($parentTenant !== null && $parentTenant !== $tenantId) {
                    throw new CrossTenantViolationException(sprintf(
                        '%s.%s references a %s of another tenant.',
                        $model::class,
                        $foreignKey,
                        class_basename($parentClass)
                    ));
                }
            }
        }
    }

    protected static function parentTenantId(string $parentClass, mixed $key): ?string
    {
        /** @var Model $parent */
        $parent = new $parentClass;
        if (! static::hasTenantColumn($parent)) {
            return null;
        }
        $value = $parentClass::query()->withoutGlobalScopes()->whereKey($key)->value('tenant_id');

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected static function hasTenantColumn(Model $model): bool
    {
        $table = $model->getTable();
        if (static::$tenantColumnCache[$table] ?? false) {
            return true;
        }

        $has = Schema::hasColumn($table, 'tenant_id');
        if ($has) {
            static::$tenantColumnCache[$table] = true;
        }

        return $has;
    }
}

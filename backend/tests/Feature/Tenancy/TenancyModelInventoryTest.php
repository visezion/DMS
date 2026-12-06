<?php

namespace Tests\Feature\Tenancy;

use App\Models\Concerns\BelongsToTenant;
use App\Support\TenancyRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * CI guard: a new model cannot be added without deciding its tenancy. Either it uses BelongsToTenant (and its table has
 * a tenant_id column), or it is listed in TenancyRegistry::PLATFORM_MODELS with a reason.
 */
class TenancyModelInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_model_is_tenant_scoped_or_listed_as_platform_level(): void
    {
        $unclassified = [];
        foreach (TenancyRegistry::allModels() as $class) {
            $scoped = in_array(BelongsToTenant::class, class_uses_recursive($class), true);
            $platform = array_key_exists($class, TenancyRegistry::PLATFORM_MODELS);
            if (! $scoped && ! $platform) {
                $unclassified[] = $class;
            }
            $this->assertFalse($scoped && $platform, "{$class} is both tenant-scoped and listed as platform-level.");
        }

        $this->assertSame([], $unclassified, "Models neither tenant-scoped nor listed in TenancyRegistry::PLATFORM_MODELS:\n".implode("\n", $unclassified));
    }

    public function test_platform_models_carry_a_reason_and_exist(): void
    {
        foreach (TenancyRegistry::PLATFORM_MODELS as $class => $reason) {
            $this->assertTrue(class_exists($class), "{$class} is listed as platform-level but does not exist.");
            $this->assertGreaterThan(20, strlen($reason), "{$class} needs a real reason.");
        }
    }

    public function test_every_scoped_model_table_has_a_tenant_id_column(): void
    {
        foreach (TenancyRegistry::scopedModels() as $class) {
            $table = (new $class)->getTable();
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), "{$class}: table {$table} has no tenant_id column.");
        }
    }

    public function test_declared_tenant_parents_are_real_columns_and_scoped_models(): void
    {
        foreach (TenancyRegistry::scopedModels() as $class) {
            $model = new $class;
            foreach ($model->tenantParents() as $foreignKey => $parent) {
                $this->assertTrue(Schema::hasColumn($model->getTable(), $foreignKey), "{$class}: tenantParents key {$foreignKey} is not a column.");
                $this->assertTrue(class_exists($parent), "{$class}: parent {$parent} does not exist.");
                $this->assertTrue(in_array(BelongsToTenant::class, class_uses_recursive($parent), true), "{$class}: parent {$parent} is not tenant-scoped.");
            }
        }
    }

    public function test_tenant_id_is_indexed_on_every_scoped_table(): void
    {
        foreach (TenancyRegistry::scopedTables() as $table) {
            $indexed = collect(Schema::getIndexes($table))->contains(
                fn (array $index): bool => ($index['columns'][0] ?? null) === 'tenant_id'
            );
            $this->assertTrue($indexed, "{$table}: no index starting with tenant_id.");
        }
    }
}

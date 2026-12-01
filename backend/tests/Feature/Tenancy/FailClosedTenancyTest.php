<?php

namespace Tests\Feature\Tenancy;

use App\Exceptions\Tenancy\CrossTenantViolationException;
use App\Exceptions\Tenancy\MissingTenantContextException;
use App\Models\Device;
use App\Models\DeviceIdentity;
use App\Models\DmsJob;
use App\Models\Tenant;
use App\Support\Tenancy;
use App\Support\TenancyRegistry;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ForcesMultiTenantMode;
use Tests\TestCase;

/** Multi-tenant mode: no resolved tenant means no data, never all data. */
class FailClosedTenancyTest extends TestCase
{
    use ForcesMultiTenantMode;
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertFalse((bool) config('dms.standalone_mode'));
        $this->a = Tenant::query()->create(['name' => 'Org A', 'slug' => 'org-a', 'status' => 'active']);
        $this->b = Tenant::query()->create(['name' => 'Org B', 'slug' => 'org-b', 'status' => 'active']);
    }

    private function device(Tenant $tenant, string $host): Device
    {
        return Tenancy::runForTenant($tenant, fn () => Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => $host, 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online', 'tags' => [],
        ]));
    }

    public function test_every_scoped_model_throws_without_a_context_and_filters_with_one(): void
    {
        app(TenantContext::class)->clear();
        foreach (TenancyRegistry::scopedModels() as $class) {
            try {
                $class::query()->toBase()->get();
                $class::query()->get();
                $this->fail("{$class} returned rows without a tenant context.");
            } catch (MissingTenantContextException) {
                $this->assertTrue(true);
            }

            $sql = Tenancy::runForTenant($this->a, fn () => $class::query()->toSql());
            $this->assertStringContainsString('tenant_id', $sql, "{$class} is not filtered by tenant_id inside a tenant context.");

            $platformSql = Tenancy::runAsPlatform(fn () => $class::query()->toSql());
            $this->assertStringNotContainsString('tenant_id', $platformSql, "{$class} is filtered in platform mode.");
        }
    }

    public function test_reading_and_writing_without_context_is_refused_and_platform_mode_is_explicit(): void
    {
        $deviceA = $this->device($this->a, 'a-pc');
        $this->device($this->b, 'b-pc');

        $this->expectException(MissingTenantContextException::class);
        try {
            Device::query()->count();
        } finally {
            $this->assertSame(2, Tenancy::runAsPlatform(fn () => Device::query()->count()));
            $this->assertSame([$deviceA->id], Tenancy::runForTenant($this->a, fn () => Device::query()->pluck('id')->all()));
        }
    }

    public function test_creating_without_a_context_or_a_derivable_tenant_fails(): void
    {
        $this->expectException(MissingTenantContextException::class);
        Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'orphan', 'os_name' => 'Windows', 'agent_version' => '1', 'status' => 'online']);
    }

    public function test_tenant_id_is_filled_from_the_context_and_cannot_be_forged_or_moved(): void
    {
        $device = $this->device($this->a, 'a-pc');
        $this->assertSame($this->a->id, $device->tenant_id);

        Tenancy::runForTenant($this->a, function () {
            try {
                Device::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => $this->b->id, 'hostname' => 'x', 'os_name' => 'W', 'agent_version' => '1', 'status' => 'online']);
                $this->fail('A row was created in another tenant.');
            } catch (CrossTenantViolationException) {
                $this->assertTrue(true);
            }

            $own = Device::query()->firstOrFail();
            $own->tenant_id = $this->b->id;
            $this->expectException(CrossTenantViolationException::class);
            $own->save();
        });
    }

    public function test_other_tenants_rows_are_invisible_to_find_update_and_delete(): void
    {
        $deviceB = $this->device($this->b, 'b-pc');

        Tenancy::runForTenant($this->a, function () use ($deviceB) {
            $this->assertNull(Device::query()->find($deviceB->id));
            $this->assertSame(0, Device::query()->whereKey($deviceB->id)->update(['hostname' => 'pwned']));
            $this->assertSame(0, Device::query()->whereKey($deviceB->id)->delete());
        });
        $this->assertSame('b-pc', Tenancy::runAsPlatform(fn () => Device::query()->findOrFail($deviceB->id)->hostname));
    }

    public function test_attaching_a_child_to_another_tenants_parent_is_refused(): void
    {
        $deviceB = $this->device($this->b, 'b-pc');

        $this->expectException(CrossTenantViolationException::class);
        Tenancy::runForTenant($this->a, fn () => DeviceIdentity::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $deviceB->id, 'identity_type' => 'request_signing_ed25519',
            'public_key_pem' => 'x', 'revoked' => false,
        ]));
    }

    public function test_child_rows_inherit_the_parent_tenant_when_run_as_platform(): void
    {
        $deviceB = $this->device($this->b, 'b-pc');

        $identity = Tenancy::runAsPlatform(fn () => DeviceIdentity::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $deviceB->id, 'identity_type' => 'request_signing_ed25519',
            'public_key_pem' => 'x', 'revoked' => false,
        ]));
        $this->assertSame($this->b->id, $identity->tenant_id);
    }

    public function test_context_is_restored_after_runners_and_jobs_carry_their_tenant(): void
    {
        $context = app(TenantContext::class);
        Tenancy::runForTenant($this->a, function () use ($context) {
            $this->assertSame($this->a->id, $context->tenantId());
            Tenancy::runAsPlatform(fn () => $this->assertTrue($context->isPlatform()));
            $this->assertSame($this->a->id, $context->tenantId());
        });
        $this->assertNull($context->tenantId());

        RecordTenantJob::$seen = [];
        // (PendingDispatch queues in its destructor, so the dispatch must finish inside the callback.)
        Tenancy::runForTenant($this->b, function () {
            dispatch(new RecordTenantJob);
        });
        Tenancy::runAsPlatform(function () {
            dispatch(new RecordTenantJob);
        });
        dispatch(new RecordTenantJob);

        $this->assertSame([$this->b->id, 'platform', null], RecordTenantJob::$seen);
        $this->assertNull($context->tenantId());
        $this->assertFalse($context->isPlatform());
    }

    public function test_platform_commands_run_explicitly_as_platform(): void
    {
        $this->device($this->a, 'a-pc');
        $exit = Artisan::call('dms:tenancy:audit');
        $this->assertSame(0, $exit);
        $this->assertNull(app(TenantContext::class)->tenantId());
    }

    public function test_each_tenant_runs_the_callback_once_per_active_tenant(): void
    {
        $this->b->update(['status' => 'inactive']);
        $seen = [];
        Tenancy::eachTenant(function () use (&$seen) {
            $seen[] = Tenancy::currentId();
        });
        $this->assertContains($this->a->id, $seen);
        $this->assertNotContains($this->b->id, $seen);
    }

    public function test_control_plane_settings_fail_closed_without_a_context(): void
    {
        $this->expectException(MissingTenantContextException::class);
        \App\Models\ControlPlaneSetting::query()->updateOrCreate(['key' => 'jobs.kill_switch'], ['value' => ['enabled' => true]]);
    }

    public function test_every_tenant_scoped_table_cross_tenant_rows_are_isolated(): void
    {
        Schema::disableForeignKeyConstraints();
        $checked = 0;
        $skipped = [];
        foreach (TenancyRegistry::scopedModels() as $class) {
            $model = new $class;
            $table = $model->getTable();
            if (in_array($table, ['users', 'roles'], true)) {
                continue; // identity tables are covered by the HTTP tests
            }

            $rowA = $this->fabricate($table, $this->a->id);
            $rowB = $this->fabricate($table, $this->b->id);
            if ($rowA === null || $rowB === null) {
                $skipped[] = $class;

                continue;
            }
            $keyName = $model->getKeyName();
            $keyB = $rowB[$keyName] ?? null;
            if ($keyB === null) {
                $skipped[] = $class;

                continue;
            }

            Tenancy::runForTenant($this->a, function () use ($class, $keyName, $keyB, $rowA, $table) {
                $ids = $class::query()->pluck($keyName)->map(fn ($v) => (string) $v)->all();
                $this->assertContains((string) $rowA[$keyName], $ids, "{$class}: own row not visible.");
                $this->assertNotContains((string) $keyB, $ids, "{$class}: another tenant's row is visible.");
                $this->assertNull($class::query()->whereKey($keyB)->first(), "{$class}: read of another tenant's row.");
                $this->assertSame(0, $class::query()->whereKey($keyB)->delete(), "{$class}: delete of another tenant's row.");
            });
            $this->assertTrue(DB::table($table)->where($keyName, $keyB)->exists(), "{$class}: other tenant's row was deleted.");
            $checked++;
        }
        Schema::enableForeignKeyConstraints();

        $this->assertGreaterThan(60, $checked, 'Too few models could be exercised; skipped: '.implode(', ', $skipped));
    }

    /** Inserts one row with fabricated values for every NOT NULL column without a default. */
    private function fabricate(string $table, string $tenantId): ?array
    {
        $row = [];
        foreach (Schema::getColumns($table) as $column) {
            $name = $column['name'];
            if ($name === 'tenant_id') {
                $row[$name] = $tenantId;

                continue;
            }
            if ($column['auto_increment'] || $column['nullable'] || $column['default'] !== null) {
                continue;
            }
            $type = strtolower($column['type_name']);
            $row[$name] = match (true) {
                str_contains($type, 'int') => 1,
                str_contains($type, 'bool') => 0,
                in_array($type, ['numeric', 'decimal', 'float', 'double', 'real'], true) => 1,
                in_array($type, ['datetime', 'timestamp'], true) => now()->toDateTimeString(),
                $type === 'date' => now()->toDateString(),
                $type === 'text' || $type === 'json' => '{}',
                $name === 'id' || str_ends_with($name, '_id') => (string) Str::uuid(),
                default => Str::lower(Str::random(12)),
            };
        }
        $row['tenant_id'] = $tenantId;
        try {
            DB::table($table)->insert($row);
        } catch (\Throwable) {
            return null;
        }

        return $row;
    }
}

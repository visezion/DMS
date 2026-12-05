<?php

namespace App\Console\Commands;

use App\Support\TenancyRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TenancyAuditCommand extends Command
{
    protected $signature = 'dms:tenancy:audit {--fix : Assign rows without tenant_id to the default tenant (never touches platform tables)}';

    protected $description = 'Report (and optionally repair) rows of tenant-scoped tables that have no tenant_id';

    /** Tables where a NULL tenant_id is a legitimate platform row. */
    private const PLATFORM_ROW_TABLES = [
        'users', 'roles', 'audit_logs', 'agent_releases', 'protection_engine_releases', 'key_materials', 'connector_instances',
    ];

    public function handle(): int
    {
        $default = DB::table('tenants')->where('status', 'active')->orderBy('created_at')->orderBy('id')->value('id');
        $problems = 0;

        foreach (TenancyRegistry::scopedTables() as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
                $this->error("{$table}: no tenant_id column (run migrations).");
                $problems++;

                continue;
            }
            $platformRows = in_array($table, self::PLATFORM_ROW_TABLES, true);
            $nulls = DB::table($table)->whereNull('tenant_id')->count();
            if ($nulls === 0) {
                continue;
            }
            if ($platformRows) {
                $this->line("{$table}: {$nulls} platform row(s) (NULL tenant is legitimate here).");

                continue;
            }
            $problems++;
            $this->warn("{$table}: {$nulls} row(s) without tenant_id.");
            if ($this->option('fix') && is_string($default)) {
                $fixed = 0;
                foreach (DB::table($table)->whereNull('tenant_id')->get() as $row) {
                    $key = property_exists($row, 'id') ? 'id' : null;
                    if ($key === null) {
                        continue;
                    }
                    try {
                        $fixed += DB::table($table)->where('id', $row->id)->update(['tenant_id' => $default]);
                    } catch (\Throwable $e) {
                        $this->error("  {$table} {$row->id}: ".$e->getMessage());
                    }
                }
                $this->info("  assigned {$fixed} row(s) to tenant {$default}.");
            }
        }

        $this->info($problems === 0 ? 'Tenancy audit: clean.' : "Tenancy audit: {$problems} table(s) need attention.");

        return $problems === 0 || $this->option('fix') ? self::SUCCESS : self::FAILURE;
    }
}

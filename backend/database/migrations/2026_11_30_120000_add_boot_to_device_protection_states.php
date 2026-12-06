<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DMS Native Protection (`vhdx`, experimental): the report's `boot` object (booted-from child, baseline versions, host free space,
 * boot entry consistency, rotation, integrity). One nullable JSON column; null for every other provider. Plain additive column,
 * safe on SQLite and MySQL.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('device_protection_states', 'boot')) {
            Schema::table('device_protection_states', function (Blueprint $table) {
                $table->json('boot')->nullable()->after('persistent_spaces');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('device_protection_states', 'boot')) {
            Schema::table('device_protection_states', function (Blueprint $table) {
                $table->dropColumn('boot');
            });
        }
    }
};

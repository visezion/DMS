<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Capabilities listed in `driver/driver.json` of an engine release (DMS Freeze Phase 6, for example disk_overlay,
 * system_volume). Nullable: older releases and releases without a driver have none.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('protection_engine_releases', function (Blueprint $table) {
            $table->json('driver_capabilities')->nullable()->after('driver_sys_sha256');
        });
    }

    public function down(): void
    {
        Schema::table('protection_engine_releases', function (Blueprint $table) {
            $table->dropColumn('driver_capabilities');
        });
    }
};

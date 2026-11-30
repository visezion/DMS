<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kernel driver bundled in an engine release zip (`driver/driver.json`, DMS Freeze Phase 5). All columns are
 * nullable: releases without a driver, and releases registered before this migration, simply have none.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('protection_engine_releases', function (Blueprint $table) {
            $table->string('driver_version', 64)->nullable()->after('sha256');
            $table->unsignedSmallInteger('driver_protocol_version')->nullable()->after('driver_version');
            $table->string('driver_signing', 16)->nullable()->after('driver_protocol_version'); // test | production
            $table->string('driver_sys_sha256', 64)->nullable()->after('driver_signing');
        });
    }

    public function down(): void
    {
        Schema::table('protection_engine_releases', function (Blueprint $table) {
            $table->dropColumn(['driver_version', 'driver_protocol_version', 'driver_signing', 'driver_sys_sha256']);
        });
    }
};

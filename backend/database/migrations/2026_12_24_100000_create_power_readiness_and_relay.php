<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wake-up readiness (docs/POWER_SCHEDULES.md): what a PC reported about Wake-on-LAN (network card, Fast Startup, BIOS) and the proof DMS
 * collected after real wake-ups. One row per PC. Also the "wake relay" flag of a PC and the schedule's "keep one PC on per network" option.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('power_readiness', function (Blueprint $table) {
            $table->uuid('device_id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->timestamp('checked_at')->nullable();
            $table->string('mode', 12)->nullable();              // check | apply | undo
            $table->json('report')->nullable();                  // the sanitized report (only the fields DMS uses)
            $table->string('wol_from_off', 24)->nullable();      // ready | needs_bios | no_wired_nic | unknown
            $table->string('bios_status', 24)->nullable();
            $table->timestamp('verified_wake_at')->nullable();   // a real Wake-on-LAN wake DMS saw with its own eyes
            $table->string('last_wake_outcome', 24)->nullable(); // woke | did_not_wake
            $table->timestamps();
        });

        Schema::table('power_schedules', function (Blueprint $table) {
            $table->boolean('keep_relay')->default(true);
        });
        Schema::table('devices', function (Blueprint $table) {
            $table->boolean('wake_relay')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('wake_relay');
        });
        Schema::table('power_schedules', function (Blueprint $table) {
            $table->dropColumn('keep_relay');
        });
        Schema::dropIfExists('power_readiness');
    }
};

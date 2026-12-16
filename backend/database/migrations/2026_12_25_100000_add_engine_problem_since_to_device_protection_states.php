<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When an engine problem of a DMS Native Protection PC (engine not answering, next clean disk not ready) was first reported. Right after
 * every restart both are briefly true until the engine has prepared the next disk, so the dashboard counts them only once they have
 * lasted a few minutes (App\Support\Protection\NativeEngineHealth::GRACE_MINUTES). Null when the last report had no such problem.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('device_protection_states', function (Blueprint $table) {
            $table->timestamp('engine_problem_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('device_protection_states', function (Blueprint $table) {
            $table->dropColumn('engine_problem_since');
        });
    }
};

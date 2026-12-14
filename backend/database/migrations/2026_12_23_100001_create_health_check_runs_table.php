<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The health check (self-test after an upgrade, daily, or on demand): the checks of one run and how it ended. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('health_check_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('trigger', 16)->default('manual');    // manual | upgrade | daily
            $table->string('status', 16)->default('running');    // running | passed | warning | failed
            $table->string('version', 200)->nullable();          // what was deployed when the run started
            $table->uuid('test_device_id')->nullable();
            $table->uuid('diagnosis_id')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('started_at')->nullable()->index();
            $table->timestamp('finished_at')->nullable();
            $table->json('results')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_check_runs');
    }
};

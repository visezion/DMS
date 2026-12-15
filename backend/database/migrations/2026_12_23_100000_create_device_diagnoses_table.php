<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "Diagnose this PC": one row per request, with the cleaned report of the PC and the findings worked out from it (last 10 per PC are kept). */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('device_diagnoses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->uuid('job_id')->nullable()->index();
            $table->uuid('job_run_id')->nullable();
            $table->string('status', 16)->default('requested'); // requested | received | failed | timed_out
            $table->string('trigger', 16)->default('manual');   // manual | health_check
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('note', 500)->nullable();            // why the PC part is missing
            $table->json('report')->nullable();
            $table->json('findings')->nullable();
            $table->string('worst', 16)->nullable();            // critical | warning | info | ok
            $table->timestamps();

            $table->index(['device_id', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_diagnoses');
    }
};

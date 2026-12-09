<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Printing: per-device reconcile state (desired / queued / applied hash, status, refusal, backoff). */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('print_device_syncs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->unique();
            $table->boolean('dirty')->default(true);
            $table->string('desired_hash', 64)->nullable();
            $table->string('queued_hash', 64)->nullable();
            $table->string('applied_hash', 64)->nullable();
            $table->string('status', 16)->default('idle'); // idle | queued | applied | partial | failed | refused
            $table->text('refusal')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->uuid('last_job_id')->nullable();
            $table->timestamp('last_result_at')->nullable();
            $table->timestamps();

            $table->index(['dirty', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_device_syncs');
    }
};

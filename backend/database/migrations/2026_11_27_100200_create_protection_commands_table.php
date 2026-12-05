<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('protection_commands', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('batch_id')->nullable()->index();
            $table->foreignUuid('device_id')->constrained('devices')->cascadeOnDelete();
            // Wake-on-LAN: the online device that sends the magic packet for `device_id`.
            $table->foreignUuid('relay_device_id')->nullable()->constrained('devices')->nullOnDelete();

            $table->string('action', 48);
            $table->string('job_type', 64);
            $table->json('params')->nullable();
            $table->text('reason')->nullable();
            $table->string('origin', 16)->default('human');
            $table->unsignedBigInteger('requested_by')->nullable()->index();

            $table->string('idempotency_key', 128)->nullable();
            $table->string('request_hash', 64)->nullable();

            $table->string('status', 24)->default('queued');
            $table->timestamp('expires_at')->nullable();
            $table->uuid('approval_request_id')->nullable()->index();
            $table->uuid('job_id')->nullable()->index();
            $table->uuid('job_run_id')->nullable()->index();

            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('acked_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('result_status', 24)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->json('result_summary')->nullable();
            $table->json('target_scope')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'idempotency_key'], 'prot_cmd_device_idem_uq');
            $table->index(['device_id', 'action', 'status'], 'prot_cmd_device_action_status_idx');
            $table->index(['status', 'expires_at'], 'prot_cmd_status_expiry_idx');
            $table->index(['created_at'], 'prot_cmd_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('protection_commands');
    }
};

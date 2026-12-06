<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('protection_engine_releases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('version', 64);
            $table->string('channel', 32)->default('stable');
            $table->string('platform', 32)->default('windows-x64');
            $table->string('file_name', 255);
            $table->string('artifact_path', 500);           // relative to storage/app
            $table->unsignedBigInteger('size_bytes');
            $table->string('sha256', 64);
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('draft'); // draft | active | retired
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'channel'], 'prot_release_status_channel_idx');
            $table->unique(['tenant_id', 'version', 'channel', 'platform'], 'prot_release_version_uq');
        });

        Schema::create('protection_recovery_operations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->string('device_hostname', 255)->nullable();
            $table->string('purpose', 32);
            // Only a hash and the last three digits of the challenge are kept, never the full challenge.
            $table->string('challenge_hash', 64);
            $table->string('challenge_last3', 3);
            $table->unsignedBigInteger('requested_by')->nullable()->index();
            $table->text('reason');
            // issued | pending_approval | approved | rejected | expired
            $table->string('status', 24)->default('issued');
            $table->uuid('approval_request_id')->nullable()->index();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'issued_at'], 'prot_recovery_device_issued_idx');
            $table->index(['status', 'created_at'], 'prot_recovery_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('protection_recovery_operations');
        Schema::dropIfExists('protection_engine_releases');
    }
};

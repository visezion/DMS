<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imaging deployments (re-image a PC with a library version, or capture a reference PC) and the enrollment-token fields that let a
 * re-imaged PC come back as the same device (rebind) or a USB-kit PC enrol into a group (multi-use kit token).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('image_deployments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('kind', 16)->default('deploy'); // deploy | capture
            $table->uuid('device_id')->index();
            $table->uuid('golden_image_version_id')->nullable()->index(); // deploy: what is applied
            $table->uuid('golden_image_id')->nullable(); // capture: the image the captured version joins
            $table->uuid('boot_environment_id')->nullable();
            $table->uuid('driver_pack_id')->nullable();
            $table->string('status', 16)->default('queued')->index();
            $table->boolean('pilot')->default(false);
            $table->string('reason', 500);
            $table->string('computer_name', 15)->nullable();
            $table->boolean('domain_join')->default(false);
            $table->json('options')->nullable(); // reinstall_engine, keep_paths
            $table->timestamp('scheduled_at')->nullable();
            $table->uuid('stage_job_id')->nullable();
            $table->uuid('deploy_job_id')->nullable();
            $table->uuid('rebind_token_id')->nullable();
            $table->uuid('capture_file_id')->nullable();
            $table->uuid('captured_version_id')->nullable();
            $table->timestamp('personalize_fetched_at')->nullable();
            $table->json('result')->nullable(); // what the WinPE runner reported (steps, attempt, capture hash)
            $table->string('error', 1000)->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('staged_at')->nullable();
            $table->timestamp('armed_at')->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::table('enrollment_tokens', function (Blueprint $table) {
            $table->string('purpose', 16)->default('enroll'); // enroll | rebind | kit
            $table->uuid('device_id')->nullable(); // rebind: the device the PC comes back as
            $table->uuid('deployment_id')->nullable();
            $table->string('hardware_uuid', 64)->nullable(); // rebind: the SMBIOS UUID the PC must report
            $table->uuid('group_id')->nullable(); // kit: the group new PCs join
            $table->unsignedInteger('max_uses')->default(1);
            $table->unsignedInteger('use_count')->default(0);
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('enrollment_tokens', function (Blueprint $table) {
            $table->dropColumn(['purpose', 'device_id', 'deployment_id', 'hardware_uuid', 'group_id', 'max_uses', 'use_count', 'revoked_at']);
        });
        Schema::dropIfExists('image_deployments');
    }
};

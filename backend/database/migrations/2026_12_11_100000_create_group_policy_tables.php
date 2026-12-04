<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Group Policy (Samba AD). Portable column types only, no DB-level foreign keys, all tenant-scoped. Nothing here holds a
 * password: the GPO admin password is a connector secret and never reaches these tables.
 *
 *  gpo_changes              every change DMS made to a GPO or a container, written as "pending" before samba-tool runs.
 *  gpo_settings             the registry settings of a GPO as DMS last read or wrote them (editor and conflict checks).
 *  gpo_device_reports       the latest Group Policy report of a PC (gpresult, collected by the agent).
 *  gpo_device_report_gpos   one row per GPO in that report, so "which PCs applied this GPO" is an indexed query.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('gpo_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('connector_instance_id')->index();
            $table->string('target_type', 16); // gpo | container
            $table->string('gpo_guid', 38)->nullable();
            $table->string('container_dn', 1000)->nullable();
            $table->string('gpo_name', 255)->nullable();
            $table->string('action', 32);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('status', 16)->default('pending'); // pending | succeeded | failed
            $table->string('error', 2000)->nullable();
            $table->json('command')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('backup_path', 500)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'gpo_guid', 'created_at']);
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::create('gpo_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('connector_instance_id');
            $table->string('gpo_guid', 38);
            $table->json('entries');
            $table->string('entries_sha256', 64);
            $table->unsignedBigInteger('version_number')->default(0);
            $table->string('source', 16); // show | written
            $table->timestamp('read_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'connector_instance_id', 'gpo_guid']);
        });

        Schema::create('gpo_device_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->unique();
            $table->uuid('job_id')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->json('computer')->nullable();
            $table->json('user')->nullable();
            $table->string('user_account', 255)->nullable();
            $table->string('user_skipped_reason', 32)->nullable();
            $table->timestamp('last_refresh_at')->nullable();
            $table->unsignedInteger('error_count')->default(0);
            $table->json('refresh')->nullable();
            $table->json('protection')->nullable();
            $table->timestamps();
        });

        Schema::create('gpo_device_report_gpos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->string('gpo_guid', 38)->nullable();
            $table->string('gpo_name', 255);
            $table->string('scope', 16); // computer | user
            $table->string('state', 16); // applied | denied
            $table->string('reason', 32)->nullable();
            $table->string('link_som', 500)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'gpo_guid', 'scope', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gpo_device_report_gpos');
        Schema::dropIfExists('gpo_device_reports');
        Schema::dropIfExists('gpo_settings');
        Schema::dropIfExists('gpo_changes');
    }
};

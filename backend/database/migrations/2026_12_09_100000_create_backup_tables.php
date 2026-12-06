<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backup and disaster recovery (docs/strategy/BACKUP_AND_DR.md). Portable column types only (SQLite, MySQL, PostgreSQL).
 *
 *  backup_runs               PLATFORM-level (listed in TenancyRegistry): one row per server backup; the server is one thing, not an organisation's data.
 *  config_versions           tenant-scoped immutable snapshots of policies / lockdown / agent policies / integration configs (secrets excluded).
 *  endpoint_backup_policies  tenant-scoped: which folders of which devices go to which restic repository.
 *  device_backup_keys        tenant-scoped: the per-device public key the server seals repository credentials to.
 *  endpoint_backup_runs      tenant-scoped: results of backup_run / snapshot list / restore jobs.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('status', 16)->default('running')->index(); // running | success | failed
            $table->string('trigger', 16)->default('manual'); // schedule | manual | cli
            $table->string('file_name', 190)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->string('encryption', 24)->nullable(); // dmsb | age
            $table->string('key_id', 32)->nullable();
            $table->string('db_kind', 24)->nullable();
            $table->json('manifest')->nullable();
            $table->json('destinations')->nullable();
            $table->text('error')->nullable();
            $table->string('verify_status', 16)->nullable(); // ok | failed
            $table->string('verify_level', 16)->nullable(); // structure | full
            $table->text('verify_detail')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('drill_status', 16)->nullable(); // ok | failed
            $table->json('drill_report')->nullable();
            $table->timestamp('drill_at')->nullable();
            $table->boolean('pruned')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'finished_at']);
        });

        Schema::create('config_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('entity_type', 32);
            $table->string('entity_id', 80);
            $table->string('label', 190)->nullable();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->string('snapshot_sha256', 64);
            $table->string('source', 16)->default('change'); // change | rollback | baseline
            $table->uuid('rolled_back_from')->nullable();
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->unique(['entity_type', 'entity_id', 'version']);
            $table->index(['tenant_id', 'entity_type', 'entity_id']);
        });

        Schema::create('endpoint_backup_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 190);
            $table->boolean('enabled')->default(true);
            $table->string('target_type', 16)->default('group'); // group | device
            $table->uuid('target_id');
            $table->json('paths');
            $table->json('excludes')->nullable();
            $table->unsignedInteger('interval_hours')->default(24);
            $table->unsignedInteger('keep_last')->default(14);
            $table->string('repository', 500);
            $table->text('credentials')->nullable(); // encrypted:array (APP_KEY): the repository password and storage keys
            $table->string('restic_path', 500);
            $table->string('restic_sha256', 64);
            $table->string('restore_root', 300)->default('C:\DMS-Restore');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('device_backup_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->unique();
            $table->string('key_id', 32);
            $table->text('public_key_b64');
            $table->timestamps();
        });

        Schema::create('endpoint_backup_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('policy_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->uuid('job_id')->nullable()->index();
            $table->string('action', 16); // init | run | snapshots | restore
            $table->string('status', 16)->default('queued'); // queued | success | failed
            $table->json('result')->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['endpoint_backup_runs', 'device_backup_keys', 'endpoint_backup_policies', 'config_versions', 'backup_runs'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

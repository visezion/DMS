<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automation: versioned workflow definitions, their runs and one row per executed step.
 * Portable on SQLite, MySQL and PostgreSQL (uuid/string/json/integer/timestamp only; no enums, no partial indexes).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('automation_workflows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 160);
            $table->string('description', 1000)->nullable();
            $table->string('status', 16)->default('draft')->index(); // draft | published | archived
            $table->unsignedInteger('version')->default(1);
            $table->json('definition');
            $table->string('trigger_type', 16)->default('manual')->index(); // manual | schedule | event
            $table->string('trigger_event', 64)->nullable()->index();
            $table->string('origin', 16)->default('human'); // human | template | ai
            $table->string('template_key', 64)->nullable();
            $table->boolean('pre_approved')->default(false);
            $table->unsignedBigInteger('pre_approved_by')->nullable();
            $table->timestamp('pre_approved_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('last_scheduled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('automation_workflow_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('workflow_id')->index();
            $table->unsignedInteger('version');
            $table->json('definition');
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['workflow_id', 'version']);
        });

        Schema::create('automation_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('workflow_id')->index();
            $table->unsignedInteger('workflow_version')->default(1);
            $table->string('status', 24)->default('pending')->index(); // pending|running|waiting|awaiting_approval|succeeded|failed|cancelled|rejected|timed_out
            $table->boolean('dry_run')->default(false);
            $table->string('trigger_type', 16)->default('manual');
            $table->string('trigger_key', 190); // idempotency: the same trigger never starts a workflow twice
            $table->json('definition'); // snapshot, so a later edit never changes a run in flight
            $table->json('context')->nullable(); // trigger payload, device_ids, variables, step outputs
            $table->unsignedInteger('cursor')->default(0);
            $table->unsignedInteger('attempt')->default(0);
            $table->timestamp('wait_until')->nullable()->index();
            $table->timestamp('step_started_at')->nullable();
            $table->string('approval_request_id', 64)->nullable();
            $table->boolean('approved')->default(false); // an approval step passed in this run
            $table->unsignedInteger('device_count')->default(0);
            $table->unsignedInteger('error_count')->default(0);
            $table->boolean('cancel_requested')->default(false);
            $table->unsignedBigInteger('started_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['workflow_id', 'trigger_key']);
        });

        Schema::create('automation_run_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('run_id')->index();
            $table->unsignedInteger('seq');
            $table->string('step_id', 64);
            $table->string('action', 64);
            $table->string('status', 16)->index(); // running|waiting|succeeded|failed|skipped
            $table->unsignedInteger('attempt')->default(1);
            $table->boolean('simulated')->default(false);
            $table->json('output')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->index(['run_id', 'seq']);
        });
    }

    public function down(): void
    {
        foreach (['automation_run_steps', 'automation_runs', 'automation_workflow_versions', 'automation_workflows'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent hardening server contracts:
 * - device_security_events: bounded security events reported by agents (agent_security.events) and raised by the server
 *   (missed check-ins, non-pinned trust). Pruned by dms:agent-security:prune.
 * - agent_policies: per group/device agent policy definitions (run_command, download origins, package signatures, inventory
 *   schedule) with an approval step for enabling run_command. agent_policy_revisions is the strictly increasing counter used
 *   as the policy `version` the agent compares (never goes backwards).
 * Portable column types only (SQLite, MySQL, PostgreSQL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_security_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->string('kind', 64);
            $table->string('severity', 16)->default('info');
            $table->string('source', 16)->default('agent');
            $table->string('detail', 500)->nullable();
            $table->string('fingerprint', 64);
            $table->timestamp('occurred_at')->nullable()->index();
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'fingerprint']);
            $table->index(['device_id', 'kind', 'occurred_at']);
            $table->index(['severity', 'occurred_at']);
        });

        Schema::create('agent_policy_revisions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('agent_policy_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('agent_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('scope_type', 16); // group | device
            $table->uuid('scope_id');
            $table->json('settings');
            $table->string('status', 16)->default('pending'); // pending | active | rejected | superseded
            $table->boolean('requires_approval')->default(false);
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->unsignedBigInteger('last_revision')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['scope_type', 'scope_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_policies');
        Schema::dropIfExists('agent_policy_revisions');
        Schema::dropIfExists('device_security_events');
    }
};

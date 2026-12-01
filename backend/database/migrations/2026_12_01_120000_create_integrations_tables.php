<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Integrations framework (docs/strategy/INTEGRATIONS_FRAMEWORK.md).
 *
 * connector_instances  one configured connector; config is plain JSON, secrets are an encrypted blob (APP_KEY).
 *                      tenant_id NULL + scope 'platform' today (single tenant); the columns exist so per-tenant instances need no migration.
 * integration_routes   which event type goes to which connector instance (admin-chosen).
 * integration_outbox   outbound effects, written in the same transaction as the domain event, delivered by a worker.
 * Disabling a connector never deletes any of these rows.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('connector_instances')) {
            Schema::create('connector_instances', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id')->nullable()->index();
                $table->string('scope', 20)->default('platform');
                $table->string('connector', 64)->index();
                $table->string('name', 120);
                $table->longText('config')->nullable();
                $table->longText('secrets')->nullable();
                $table->boolean('enabled')->default(false);
                $table->string('state', 20)->default('unconfigured');
                $table->text('last_error')->nullable();
                $table->unsignedInteger('consecutive_failures')->default(0);
                $table->timestamp('last_checked_at')->nullable();
                $table->timestamp('last_ok_at')->nullable();
                $table->timestamp('next_check_at')->nullable();
                $table->timestamp('circuit_open_until')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('integration_routes')) {
            Schema::create('integration_routes', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id')->nullable()->index();
                $table->string('event_type', 64);
                $table->uuid('connector_instance_id');
                $table->timestamps();
                $table->unique(['event_type', 'connector_instance_id']);
                $table->foreign('connector_instance_id')->references('id')->on('connector_instances')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('integration_outbox')) {
            Schema::create('integration_outbox', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id')->nullable()->index();
                $table->uuid('connector_instance_id')->index();
                $table->string('event_type', 64);
                $table->string('event_key', 120);
                $table->string('severity', 16)->default('info');
                $table->longText('payload');
                $table->string('status', 16)->default('pending')->index(); // pending|delivered|dead
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('next_attempt_at')->nullable()->index();
                $table->timestamp('delivered_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();
                $table->unique(['connector_instance_id', 'event_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_outbox');
        Schema::dropIfExists('integration_routes');
        Schema::dropIfExists('connector_instances');
    }
};

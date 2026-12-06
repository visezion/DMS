<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('device_protection_states', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->foreignUuid('device_id')->unique()->constrained('devices')->cascadeOnDelete();

            $table->string('schema_version', 64)->nullable();
            $table->string('source', 32)->nullable();

            $table->boolean('engine_installed')->nullable();
            $table->boolean('engine_reachable')->nullable();
            $table->string('engine_version', 64)->nullable()->index();
            $table->unsignedInteger('engine_api_version')->nullable();
            $table->string('engine_install_id', 64)->nullable();
            $table->string('engine_operating_mode', 32)->nullable();

            $table->string('active_provider', 32)->nullable()->index();
            $table->json('providers')->nullable();
            $table->boolean('protection_capable')->default(false)->index();

            $table->string('requested_mode', 32)->nullable()->index();
            $table->string('effective_state', 32)->default('unknown')->index();
            // Last reported display status (contract 1.5 rules 2-10). "offline" is computed at query time.
            $table->string('display_status', 32)->default('unknown')->index();
            $table->boolean('restart_required')->default(false)->index();
            $table->json('pending')->nullable();
            $table->integer('thaw_restarts_remaining')->nullable();

            $table->json('maintenance')->nullable();
            $table->string('maintenance_id', 64)->nullable()->index();
            $table->string('maintenance_phase', 32)->nullable();

            $table->json('volumes')->nullable();
            $table->json('overlay')->nullable();
            $table->string('overlay_status', 16)->nullable()->index();
            $table->double('overlay_used_mb')->nullable();
            $table->double('overlay_max_mb')->nullable();
            $table->json('exclusions')->nullable();
            $table->json('persistent_spaces')->nullable();
            $table->json('compatibility')->nullable();
            $table->json('errors')->nullable();
            $table->boolean('has_critical_error')->default(false);

            $table->unsignedBigInteger('state_revision')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->timestamp('reported_at')->nullable()->index();
            $table->string('last_report_channel', 16)->nullable();

            // Recovery key material: encrypted with Laravel Crypt, never returned by any API.
            $table->string('recovery_key_id', 128)->nullable();
            $table->text('recovery_secret_encrypted')->nullable();
            $table->timestamp('recovery_key_received_at')->nullable();

            // Server-side desired configuration reference (last workstation_protection policy applied).
            $table->json('desired_config')->nullable();

            $table->timestamps();
        });

        Schema::create('protection_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->foreignUuid('device_id')->constrained('devices')->cascadeOnDelete();
            $table->uuid('engine_event_id')->nullable();
            $table->string('type', 64);
            $table->string('severity', 16)->default('info');
            $table->string('source', 16)->default('server');
            $table->string('message', 500)->nullable();
            $table->json('details')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'engine_event_id'], 'prot_events_device_engine_uq');
            $table->index(['device_id', 'occurred_at'], 'prot_events_device_time_idx');
            $table->index(['type', 'occurred_at'], 'prot_events_type_time_idx');
            $table->index(['severity', 'occurred_at'], 'prot_events_sev_time_idx');
            $table->index('occurred_at', 'prot_events_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('protection_events');
        Schema::dropIfExists('device_protection_states');
    }
};

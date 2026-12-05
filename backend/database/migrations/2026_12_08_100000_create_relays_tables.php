<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Branch relays (docs/strategy/AGENT_GATEWAY.md section 7): the relay registry, one-time enrolment tokens, and the durable
 * request-nonce store shared by direct and relayed device requests. Portable column types only (SQLite, MySQL, PostgreSQL).
 *
 * relays / relay_enrolment_tokens are tenant-scoped (an organisation owns its relays). request_nonces is a keyed
 * store (scope = device id or "relay:<id>"), not an Eloquent model; the scope already names the tenant's own principal.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('relays', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->index();
            $table->string('relay_id', 128)->unique();
            $table->string('name', 190);
            $table->string('site', 190)->nullable();
            $table->string('url', 500)->nullable();
            $table->text('notes')->nullable();
            // pending (no key yet) | active | disabled (temporary) | revoked (permanent)
            $table->string('status', 16)->default('pending')->index();
            $table->text('public_key_base64')->nullable();
            $table->string('client_cert_serial', 128)->nullable();
            $table->string('client_cert_fingerprint', 128)->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 255)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_ip', 64)->nullable();
            $table->string('version', 64)->nullable();
            $table->string('mode', 32)->nullable();
            $table->unsignedBigInteger('uptime_seconds')->nullable();
            $table->boolean('upstream_online')->nullable();
            $table->unsignedInteger('queue_pending')->nullable();
            $table->unsignedBigInteger('queue_pending_bytes')->nullable();
            $table->unsignedInteger('queue_rejected')->nullable();
            $table->unsignedInteger('queue_dropped')->nullable();
            $table->unsignedBigInteger('oldest_pending_received_at')->nullable();
            $table->unsignedBigInteger('cache_bytes')->nullable();
            $table->unsignedBigInteger('cache_max_bytes')->nullable();
            $table->unsignedInteger('envelope_count')->nullable();
            $table->json('last_status')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'site']);
        });

        Schema::create('relay_enrolment_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->index();
            $table->uuid('relay_uuid')->index();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('request_nonces', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 80);
            $table->string('nonce_hash', 64);
            $table->timestamp('expires_at')->index();
            $table->timestamp('created_at')->nullable();
            $table->unique(['scope', 'nonce_hash']);
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->timestamp('last_seen_via_relay_at')->nullable();
            $table->string('relayed_via', 128)->nullable();
            $table->unsignedBigInteger('relayed_delay_seconds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['last_seen_via_relay_at', 'relayed_via', 'relayed_delay_seconds']);
        });
        Schema::dropIfExists('request_nonces');
        Schema::dropIfExists('relay_enrolment_tokens');
        Schema::dropIfExists('relays');
    }
};

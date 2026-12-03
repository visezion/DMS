<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Windows sign-in (docs/strategy/IDENTITY_LOGON_CONTRACT.md). The DMS Authentication Service is built into DMS and runs on the
 * DMS server host; it talks to the backend over loopback with a local service token. Portable column types only, no DB-level
 * foreign keys, all tenant-scoped. Nothing here can hold a password: the service stores only the HASH of its token, events
 * carry no secrets.
 *
 *  identity_logon_services   the built-in service instance of an organisation: token hash, last seen, version, health posts.
 *  identity_logon_events     one row per sign-in attempt reported by the service (username is personal data: retention applies).
 *  identity_logon_packages   the uploaded Windows package (credential provider + service) that identity_logon_install delivers.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('identity_logon_services', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('status', 16)->default('disabled')->index(); // enabled | disabled
            $table->string('token_hash', 64)->nullable()->unique();
            $table->timestamp('token_rotated_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('version', 64)->nullable();
            $table->json('health')->nullable();
            $table->timestamp('health_at')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('identity_logon_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('service_id')->index();
            $table->string('request_id', 64);
            $table->timestamp('at');
            $table->string('username', 190);
            $table->string('computer', 190)->nullable();
            $table->uuid('device_id')->nullable()->index();
            $table->string('op', 24);
            $table->string('result', 32);
            $table->string('reason', 255)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->json('timings')->nullable();
            $table->timestamps();
            $table->unique(['service_id', 'request_id']);
            $table->index(['tenant_id', 'at']);
            $table->index(['tenant_id', 'result', 'at']);
            $table->index(['tenant_id', 'username']);
            $table->index(['tenant_id', 'computer']);
        });

        Schema::create('identity_logon_packages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('version', 64);
            $table->string('file_name', 190);
            $table->string('artifact_path', 500);
            $table->string('sha256', 64);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->text('signature')->nullable();
            $table->string('status', 16)->default('active')->index(); // active | retired
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_logon_packages');
        Schema::dropIfExists('identity_logon_events');
        Schema::dropIfExists('identity_logon_services');
    }
};

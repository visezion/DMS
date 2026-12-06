<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventory of every certificate the internal PKI issued (root, issuing CA, server, device).
 * Only PUBLIC certificates are stored here; private keys live in encrypted files (App\Services\Pki\PkiKeyStore).
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('pki_certificates')) {
            return;
        }

        Schema::create('pki_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 20)->index(); // root | intermediate | server | device
            $table->string('serial', 64)->index(); // lower-case hex
            $table->string('subject', 255);
            $table->json('sans')->nullable();
            $table->string('fingerprint_sha256', 64)->index();
            $table->string('device_id', 64)->nullable()->index();
            $table->string('status', 20)->default('active')->index(); // active | superseded | revoked
            $table->timestamp('not_before')->nullable();
            $table->timestamp('not_after')->nullable()->index();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 255)->nullable();
            $table->string('key_file', 255)->nullable(); // file name inside the PKI key directory (never a path from user input)
            $table->longText('certificate_pem');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pki_certificates');
    }
};

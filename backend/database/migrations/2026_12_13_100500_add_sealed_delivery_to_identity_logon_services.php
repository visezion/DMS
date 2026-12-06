<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sealed secret delivery to the DMS Authentication Service: its registered public key (and the previous one during a grace window),
 * the previous token during a grace window, revocation, and the "allow legacy unsealed delivery" switch.
 * Existing installs keep working (legacy ON for rows that exist now); new installs start with it OFF.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('identity_logon_services', function (Blueprint $table) {
            $table->text('public_key')->nullable();                 // base64 SubjectPublicKeyInfo DER (P-256); public, not a secret
            $table->string('key_id', 64)->nullable()->index();      // SHA-256 of the DER, lower-case hex
            $table->timestamp('key_registered_at')->nullable();
            $table->timestamp('key_confirmed_at')->nullable();      // an administrator compared the fingerprint
            $table->unsignedBigInteger('key_confirmed_by')->nullable();
            $table->text('prev_public_key')->nullable();
            $table->string('prev_key_id', 64)->nullable();
            $table->timestamp('prev_key_until')->nullable();
            $table->timestamp('key_rotation_until')->nullable();    // while in the future the service may register a new key
            $table->string('prev_token_hash', 64)->nullable()->index();
            $table->timestamp('prev_token_until')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->boolean('allow_legacy_unsealed')->default(false);
            $table->timestamp('legacy_last_served_at')->nullable();
            $table->timestamp('sealed_last_served_at')->nullable();
        });

        DB::table('identity_logon_services')->update(['allow_legacy_unsealed' => true]);
    }

    public function down(): void
    {
        Schema::table('identity_logon_services', function (Blueprint $table) {
            $table->dropIndex(['key_id']);
            $table->dropIndex(['prev_token_hash']);
            $table->dropColumn(['public_key', 'key_id', 'key_registered_at', 'key_confirmed_at', 'key_confirmed_by', 'prev_public_key', 'prev_key_id', 'prev_key_until', 'key_rotation_until', 'prev_token_hash', 'prev_token_until', 'revoked_at', 'allow_legacy_unsealed', 'legacy_last_served_at', 'sealed_last_served_at']);
        });
    }
};

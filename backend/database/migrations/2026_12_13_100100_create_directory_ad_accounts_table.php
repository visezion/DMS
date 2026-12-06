<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The link between a person from OpenLDAP (directory_users) and their Samba AD account in the managed OU, kept by the account
 * lifecycle (AdAccountLifecycleService). Matched by objectGUID once found, so a renamed or moved account stays the same person.
 * directory_user_id is null for an orphan: a DMS-aligned AD account that no person from OpenLDAP matches any more.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('directory_ad_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('directory_user_id')->nullable()->index();
            $table->uuid('connector_instance_id')->index();
            $table->string('object_guid', 36);
            $table->string('sid', 190)->nullable();
            $table->string('dn', 1000);
            $table->string('sam_account_name', 64)->index();
            $table->string('state', 16)->default('enabled')->index();
            $table->timestamp('disabled_by_dms_at')->nullable();
            $table->string('disabled_reason', 32)->nullable();
            $table->string('moved_from_dn', 1000)->nullable();
            $table->timestamp('orphan_since')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_changed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['connector_instance_id', 'object_guid'], 'dir_ad_account_guid_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('directory_ad_accounts');
    }
};

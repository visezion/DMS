<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DMS policies for people and OUs.
 *  - user_policy_assignments: a policy version assigned to a directory group or a person. Its per-user (HKCU) registry rules follow
 *    those people to every managed PC they sign in to (UserPolicyDelivery).
 *  - device_signed_in_accounts: the domain accounts the agent last reported as signed in on a PC (names only).
 *  - device_user_policy_deliveries: which per-person policy versions were sent to a PC, for which accounts.
 *  - device_groups.system_kind: 'ou_target' for the dynamic group DMS keeps for a policy assigned to an OU.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_policy_assignments')) {
            Schema::create('user_policy_assignments', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('tenant_id')->nullable()->index();
                $table->uuid('policy_version_id')->index();
                $table->string('target_type', 20); // directory_group | directory_user
                $table->uuid('target_id');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['policy_version_id', 'target_type', 'target_id'], 'user_policy_assignment_unique');
                $table->index(['target_type', 'target_id']);
            });
        }
        if (! Schema::hasTable('device_signed_in_accounts')) {
            Schema::create('device_signed_in_accounts', function (Blueprint $table) {
                $table->uuid('device_id')->primary();
                $table->json('accounts');
                $table->timestamp('reported_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('device_user_policy_deliveries')) {
            Schema::create('device_user_policy_deliveries', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('device_id')->index();
                $table->uuid('policy_version_id')->index();
                $table->json('accounts');
                $table->uuid('job_id')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamps();
                $table->unique(['device_id', 'policy_version_id'], 'device_user_policy_unique');
            });
        }
        if (! Schema::hasColumn('device_groups', 'system_kind')) {
            Schema::table('device_groups', function (Blueprint $table) {
                $table->string('system_kind', 20)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('device_user_policy_deliveries');
        Schema::dropIfExists('device_signed_in_accounts');
        Schema::dropIfExists('user_policy_assignments');
        if (Schema::hasColumn('device_groups', 'system_kind')) {
            Schema::table('device_groups', function (Blueprint $table) {
                $table->dropColumn('system_kind');
            });
        }
    }
};

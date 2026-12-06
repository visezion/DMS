<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Privileged policy execution: the classification and content hash of each policy version, who edited it last, and the
 * two-person approval record. Approvals reuse the existing approval_requests table (request_type policy_privileged_exec).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('policy_versions', function (Blueprint $table): void {
            if (! Schema::hasColumn('policy_versions', 'execution_class')) {
                $table->string('execution_class', 16)->nullable()->index();
                $table->string('content_sha256', 64)->nullable();
                $table->timestamp('classified_at')->nullable();
                $table->unsignedBigInteger('last_edited_by')->nullable();
            }
        });

        Schema::table('approval_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('approval_requests', 'content_sha256')) {
                $table->string('content_sha256', 64)->nullable();
                $table->timestamp('first_dispatched_at')->nullable();
                $table->boolean('grandfathered')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('policy_versions', function (Blueprint $table): void {
            $table->dropColumn(['execution_class', 'content_sha256', 'classified_at', 'last_edited_by']);
        });
        Schema::table('approval_requests', function (Blueprint $table): void {
            $table->dropColumn(['content_sha256', 'first_dispatched_at', 'grandfathered']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sealed agent for golden images: a profile holds the multi-use, group-scoped image enrolment token that a sealed agent in an image
 * uses on every PC made from it. Image versions record whether the agent inside is sealed (allowed) or enrolled (refused).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('agent_seal_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 120);
            $table->uuid('group_id');
            $table->uuid('enrollment_token_id')->nullable();
            $table->text('token_encrypted');
            $table->unsignedInteger('max_uses')->default(500);
            $table->boolean('domain_join')->default(false);
            $table->boolean('reuse_records')->default(true);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        if (! Schema::hasColumn('golden_image_versions', 'agent_sealed')) {
            Schema::table('golden_image_versions', function (Blueprint $table) {
                $table->boolean('agent_sealed')->nullable()->after('contains_agent');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('golden_image_versions', 'agent_sealed')) {
            Schema::table('golden_image_versions', function (Blueprint $table) {
                $table->dropColumn('agent_sealed');
            });
        }
        Schema::dropIfExists('agent_seal_profiles');
    }
};

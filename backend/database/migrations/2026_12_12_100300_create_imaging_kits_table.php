<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** USB imaging kits: put an approved image on new or broken PCs from a USB stick; the PCs enrol into a group and join the domain. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('imaging_kits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 120);
            $table->uuid('golden_image_version_id');
            $table->uuid('group_id');
            $table->uuid('enrollment_token_id')->nullable();
            $table->string('name_pattern', 40); // LAB2-{serial} | LAB2-{n:3} | LAB2-{mac}
            $table->unsignedInteger('next_number')->default(1);
            $table->boolean('unattended_wipe')->default(false);
            $table->boolean('domain_join')->default(true);
            $table->unsignedInteger('max_uses')->default(50);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imaging_kits');
    }
};

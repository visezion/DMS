<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which image each group (lab) should run, and optionally when DMS replaces PCs that run something else. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('image_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('group_id')->index();
            $table->uuid('golden_image_id');
            $table->uuid('pinned_version_id')->nullable(); // null: the latest approved version that passed its pilot
            $table->boolean('auto_replace')->default(false);
            $table->unsignedTinyInteger('replace_weekday')->nullable(); // 0 = Sunday ... 6; null = every day
            $table->string('replace_time', 5)->nullable(); // HH:MM in the organisation's time zone
            $table->unsignedSmallInteger('wave_size')->default(10);
            $table->timestamp('last_run_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_assignments');
    }
};

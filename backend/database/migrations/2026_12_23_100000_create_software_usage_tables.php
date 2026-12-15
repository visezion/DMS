<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Software usage (licence metering). software_usage_daily: one row per PC, day and program path (cumulative totals the agent
 * re-sends, replaced on every report; no user names). licensed_programs: the programs the organization pays for and wants to watch.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('software_usage_daily', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id');
            $table->date('day');
            $table->string('exe', 200);
            $table->string('path', 400);
            $table->char('path_key', 64); // sha256 of the lower-cased path
            $table->string('product', 200)->nullable();
            $table->string('publisher', 200)->nullable();
            $table->unsignedSmallInteger('minutes')->default(0);
            $table->unsignedInteger('launches')->default(0);
            $table->timestamp('updated_at')->nullable();

            $table->unique(['device_id', 'day', 'path_key'], 'software_usage_daily_unique');
            $table->index(['tenant_id', 'day']);
            $table->index(['device_id', 'day']);
        });

        Schema::create('licensed_programs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 120);
            $table->json('match_exe'); // one or more exe file names, compared case-insensitively
            $table->string('match_path_contains', 200)->nullable();
            $table->string('match_name_contains', 200)->nullable(); // text of the installed-software display name (software inventory)
            $table->unsignedInteger('seats_owned')->nullable();
            $table->decimal('cost_per_seat', 12, 2)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('licensed_programs');
        Schema::dropIfExists('software_usage_daily');
    }
};

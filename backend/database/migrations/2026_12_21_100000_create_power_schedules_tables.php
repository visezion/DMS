<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Power schedules: wake lab PCs before the first class and shut them down after the last one, on chosen weekdays. A schedule has
 * targets (device groups and single PCs) and a history of runs (one wake or shutdown at one scheduled instant, with the outcome per PC).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('power_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 120);
            $table->boolean('enabled')->default(false);
            $table->json('days'); // ISO weekdays 1 (Monday) .. 7 (Sunday)
            $table->string('wake_at', 5)->nullable();     // HH:MM local time of the schedule's timezone
            $table->string('shutdown_at', 5)->nullable(); // HH:MM
            $table->string('timezone', 64)->default('UTC');
            $table->boolean('skip_if_signed_in')->default(true);
            $table->unsignedTinyInteger('warn_minutes')->default(10);
            $table->json('exclude_dates')->nullable(); // holidays, Y-m-d in the schedule's timezone
            $table->timestamp('armed_at')->nullable(); // actions due before this instant are never caught up (set on create, enable and edit)
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('power_schedule_targets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('schedule_id')->index();
            $table->string('target_type', 16); // device | group
            $table->uuid('target_id');
            $table->timestamps();

            $table->unique(['schedule_id', 'target_type', 'target_id'], 'power_schedule_targets_unique');
            $table->index(['target_type', 'target_id']);
        });

        Schema::create('power_schedule_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('schedule_id')->index();
            $table->string('action', 12); // wake | shutdown
            $table->string('trigger', 12)->default('schedule'); // schedule | manual
            $table->timestamp('scheduled_for'); // the UTC instant the action was due
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('skipped_signed_in')->default(0);
            $table->unsignedInteger('skipped_busy')->default(0);
            $table->unsignedInteger('offline')->default(0);
            $table->unsignedInteger('already_on')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->json('details')->nullable(); // per PC: hostname, outcome, reason, command_id, confirmed_at, back_online_at
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['schedule_id', 'action', 'scheduled_for'], 'power_schedule_runs_once');
            $table->index('scheduled_for');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('power_schedule_runs');
        Schema::dropIfExists('power_schedule_targets');
        Schema::dropIfExists('power_schedules');
    }
};

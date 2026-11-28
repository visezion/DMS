<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('maintenance_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 160);
            $table->text('description')->nullable();

            $table->string('target_type', 16); // device | group | all
            $table->uuid('target_id')->nullable();

            $table->string('recurrence_type', 16); // once | daily | weekly | monthly
            $table->unsignedSmallInteger('recurrence_interval')->default(1);
            $table->json('weekdays')->nullable();           // ISO weekdays 1 (Mon) .. 7 (Sun)
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->date('start_date');                     // local date of first possible run (or the single run date)
            $table->date('end_date')->nullable();           // inclusive local date, recurring schedules only
            $table->string('local_start_time', 5);          // HH:MM, wall clock in `timezone`
            $table->string('timezone', 64);                 // IANA zone
            $table->unsignedInteger('duration_minutes');

            $table->json('tasks');
            $table->boolean('require_no_users')->default(false);
            $table->boolean('lock_users')->default(false);
            $table->string('on_failure', 24)->default('refreeze');
            $table->unsignedSmallInteger('restart_delay_seconds')->default(120);
            $table->json('notify')->nullable();
            $table->unsignedInteger('max_concurrency')->default(10);

            $table->boolean('enabled')->default(true)->index();
            $table->timestamp('next_run_at')->nullable()->index();
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_run_status', 24)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index(['enabled', 'next_run_at'], 'maint_sched_due_idx');
        });

        Schema::create('maintenance_executions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('schedule_id')->nullable()->index();
            $table->foreignUuid('device_id')->constrained('devices')->cascadeOnDelete();
            $table->uuid('maintenance_id')->index();       // maintenance uuid carried in the job payload
            $table->uuid('protection_command_id')->nullable()->index();
            $table->uuid('job_id')->nullable()->index();
            $table->uuid('job_run_id')->nullable()->index();

            $table->timestamp('window_start')->nullable();
            $table->timestamp('window_end')->nullable();
            $table->string('phase', 32)->nullable();
            // scheduled | dispatched | running | completed | failed | cancelled | timed_out | skipped
            $table->string('status', 24)->default('scheduled');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('outcome', 64)->nullable();
            $table->json('details')->nullable();
            $table->timestamps();

            $table->index(['schedule_id', 'window_start'], 'maint_exec_schedule_window_idx');
            $table->index(['status', 'window_end'], 'maint_exec_status_end_idx');
            $table->index(['device_id', 'status'], 'maint_exec_device_status_idx');
        });

        Schema::create('protection_blackout_periods', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 160);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('target_type', 16)->default('all'); // all | device | group
            $table->uuid('target_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['starts_at', 'ends_at'], 'prot_blackout_range_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('protection_blackout_periods');
        Schema::dropIfExists('maintenance_executions');
        Schema::dropIfExists('maintenance_schedules');
    }
};

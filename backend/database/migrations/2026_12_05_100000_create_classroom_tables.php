<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Classroom and lab management (docs/strategy/CLASSROOM.md): rooms and their PCs, lab profiles, the timetable (sessions and their
 * occurrences, "runs"), what the agents reported (live state, who signed in) and the PCs a run was applied to.
 * Portable column types only (SQLite, MySQL, PostgreSQL).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('classroom_rooms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 190);
            $table->string('building', 190)->nullable();
            $table->string('site', 190)->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->uuid('device_group_id')->nullable()->index();
            $table->text('notes')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('classroom_room_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('room_id')->index();
            $table->uuid('device_id')->unique();
            $table->string('seat', 40)->nullable();
            $table->timestamps();
        });

        Schema::create('classroom_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 190);
            $table->text('description')->nullable();
            $table->string('app_mode', 8)->default('off');
            $table->json('allowed_apps')->nullable();
            $table->json('blocked_apps')->nullable();
            $table->string('web_mode', 8)->default('off');
            $table->json('web_domains')->nullable();
            $table->boolean('usb_block')->default(false);
            $table->boolean('exam_mode')->default(false);
            $table->boolean('block_messaging')->default(false);
            $table->string('end_cleanup', 10)->default('logoff');
            $table->unsignedSmallInteger('enforce_interval_seconds')->default(5);
            $table->timestamps();
        });

        Schema::create('classroom_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('title', 190);
            $table->string('course_code', 60)->nullable();
            $table->uuid('room_id')->index();
            $table->uuid('profile_id')->nullable()->index();
            $table->uuid('lecturer_id')->nullable()->index();
            $table->uuid('student_group_id')->nullable()->index();
            $table->timestamp('first_starts_at');
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('recurrence', 8)->default('none');
            $table->date('recurrence_until')->nullable();
            $table->string('status', 12)->default('active');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('classroom_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('session_id')->index();
            $table->uuid('room_id')->index();
            $table->uuid('profile_id')->nullable();
            $table->uuid('lecturer_id')->nullable()->index();
            $table->string('title', 190);
            $table->timestamp('starts_at')->index();
            $table->timestamp('ends_at')->index();
            $table->string('state', 12)->default('scheduled')->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->boolean('exam_mode')->default(false);
            $table->string('end_note', 255)->nullable();
            $table->timestamps();
            $table->unique(['session_id', 'starts_at']);
        });

        Schema::create('classroom_run_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('run_id')->index();
            $table->uuid('device_id')->index();
            $table->string('apply_state', 12)->default('pending');
            $table->string('revert_state', 12)->default('pending');
            $table->string('apply_job_id', 64)->nullable();
            $table->string('revert_job_id', 64)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['run_id', 'device_id']);
        });

        Schema::create('classroom_device_state', function (Blueprint $table) {
            $table->uuid('device_id')->primary();
            $table->uuid('room_id')->nullable()->index();
            $table->json('users')->nullable();
            $table->boolean('locked')->default(false);
            $table->boolean('profile_active')->default(false);
            $table->unsignedInteger('killed_count')->default(0);
            $table->boolean('helper_installed')->default(false);
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();
        });

        Schema::create('classroom_attendance', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('room_id')->index();
            $table->uuid('device_id')->index();
            $table->uuid('run_id')->nullable()->index();
            $table->string('username', 190);
            $table->timestamp('first_seen_at')->index();
            $table->timestamp('last_seen_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['classroom_attendance', 'classroom_device_state', 'classroom_run_devices', 'classroom_runs', 'classroom_sessions', 'classroom_profiles', 'classroom_room_devices', 'classroom_rooms'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

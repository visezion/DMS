<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the Overview page and the housekeeping jobs. job_runs grows with every job on every PC and is counted by
 * status (and by status per day for the trend chart) on each Overview load; audit_logs is counted per day and pruned by
 * created_at. Without these both are full table scans on a site with a year of history.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasIndex('job_runs', 'job_runs_status_updated_at_index')) {
            Schema::table('job_runs', function (Blueprint $table) {
                $table->index(['status', 'updated_at'], 'job_runs_status_updated_at_index');
            });
        }
        if (! Schema::hasIndex('audit_logs', 'audit_logs_created_at_index')) {
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->index('created_at', 'audit_logs_created_at_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('job_runs', 'job_runs_status_updated_at_index')) {
            Schema::table('job_runs', function (Blueprint $table) {
                $table->dropIndex('job_runs_status_updated_at_index');
            });
        }
        if (Schema::hasIndex('audit_logs', 'audit_logs_created_at_index')) {
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->dropIndex('audit_logs_created_at_index');
            });
        }
    }
};

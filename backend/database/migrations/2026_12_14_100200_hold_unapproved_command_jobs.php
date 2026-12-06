<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Command jobs (run_command) now need a second person's approval before delivery (App\Services\Jobs\PrivilegedJobApproval).
 * Jobs that were still queued at the upgrade have none, so they are marked as held: the job page then offers Ask for approval,
 * and housekeeping expires them if nobody decides. Runs a device already started are not touched.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('jobs')->where('job_type', 'run_command')->where('status', 'queued')
            ->whereNotExists(fn ($q) => $q->from('job_runs')->whereColumn('job_runs.job_id', 'jobs.id')->whereIn('job_runs.status', ['acked', 'running']))
            ->update(['status' => 'awaiting_approval', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('jobs')->where('job_type', 'run_command')->where('status', 'awaiting_approval')->update(['status' => 'queued', 'updated_at' => now()]);
    }
};

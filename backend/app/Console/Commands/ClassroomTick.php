<?php

namespace App\Console\Commands;

use App\Services\Classroom\ClassroomScheduler;
use Illuminate\Console\Command;

/** One step of classroom management: timetable to runs, start and end classes (lab profiles), ask running classes who is signed in. Scheduled every minute. */
class ClassroomTick extends Command
{
    protected $signature = 'dms:classroom:tick';
    protected $description = 'Start and end scheduled classes, apply and revert lab profiles';

    public function handle(ClassroomScheduler $scheduler): int
    {
        $s = $scheduler->tick();
        $this->info("Runs created: {$s['materialized']}; ended: {$s['ended']}; started: {$s['started']}; reports queued: {$s['reports']}; sign-in records pruned: {$s['pruned']}");

        return self::SUCCESS;
    }
}

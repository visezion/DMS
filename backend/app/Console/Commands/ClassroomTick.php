<?php

namespace App\Console\Commands;

use App\Services\Classroom\ClassroomScheduler;
use Illuminate\Console\Command;

/** One step of room management: bookings to runs, start and end sessions (room profiles), ask running sessions who is signed in. Scheduled every minute. */
class ClassroomTick extends Command
{
    protected $signature = 'dms:classroom:tick';
    protected $description = 'Start and end scheduled sessions, apply and revert room profiles';

    public function handle(ClassroomScheduler $scheduler): int
    {
        $s = $scheduler->tick();
        $this->info("Runs created: {$s['materialized']}; ended: {$s['ended']}; started: {$s['started']}; reports queued: {$s['reports']}; sign-in records pruned: {$s['pruned']}");

        return self::SUCCESS;
    }
}

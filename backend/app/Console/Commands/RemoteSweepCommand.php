<?php

namespace App\Console\Commands;

use App\Services\Remote\RemoteSessionService;
use Illuminate\Console\Command;

/** Ends remote sessions whose time is over (and removes the temporary access the remote tool created for them). Scheduled every 2 minutes. */
class RemoteSweepCommand extends Command
{
    protected $signature = 'dms:remote:sweep';
    protected $description = 'End expired remote support sessions and retry pending clean-ups';

    public function handle(RemoteSessionService $sessions): int
    {
        $this->info('Sessions ended: '.$sessions->sweep());

        return self::SUCCESS;
    }
}

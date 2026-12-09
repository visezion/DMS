<?php

namespace App\Console\Commands;

use App\Services\Devices\DeviceDecommissionService;
use Illuminate\Console\Command;

/** Moves every running "Remove from DMS and the domain" run on: time-outs, and PCs that came back after a restart. */
class DeviceDecommissionRunCommand extends Command
{
    protected $signature = 'dms:devices:decommission-run';

    protected $description = 'Advance running "Remove from DMS and the domain" runs';

    public function handle(DeviceDecommissionService $service): int
    {
        $this->info('Checked '.$service->advanceAll().' running removal(s).');

        return self::SUCCESS;
    }
}

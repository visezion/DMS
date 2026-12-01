<?php

namespace App\Console\Commands;

use App\Models\ConnectorInstance;
use App\Services\Identity\LapsService;
use App\Services\Identity\Sync\LdapSyncService;
use App\Services\Identity\TempAdminService;
use Illuminate\Console\Command;
use Throwable;

class IdentityRunDueCommand extends Command
{
    protected $signature = 'dms:identity:run-due';
    protected $description = 'Queue due local-admin password rotations, expire temporary admin grants and run due directory syncs';

    public function handle(LapsService $laps, TempAdminService $access, LdapSyncService $sync): int
    {
        $this->line('rotations queued: '.$laps->queueDue());
        $this->line('grants expired: '.$access->sweepExpired());
        foreach (ConnectorInstance::query()->withoutGlobalScopes()->where('connector', 'ldap')->where('enabled', true)->get() as $instance) {
            try {
                if ($sync->due($instance)) {
                    $report = $sync->run($instance);
                    $this->line('sync '.$instance->name.': '.($report['aborted'] ?? 'ok'));
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return self::SUCCESS;
    }
}

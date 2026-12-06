<?php

namespace App\Console\Commands;

use App\Models\ConnectorInstance;
use App\Services\Identity\LapsService;
use App\Services\Identity\Lifecycle\AdAccountLifecycleService;
use App\Services\Identity\Sync\LdapSyncService;
use App\Services\Identity\TempAdminService;
use Illuminate\Console\Command;
use Throwable;

class IdentityRunDueCommand extends Command
{
    protected $signature = 'dms:identity:run-due';
    protected $description = 'Queue due local-admin password rotations, expire temporary admin grants and run due directory syncs, then keep the Samba AD accounts in line with OpenLDAP';

    public function handle(LapsService $laps, TempAdminService $access, LdapSyncService $sync, AdAccountLifecycleService $lifecycle): int
    {
        $this->line('rotations queued: '.$laps->queueDue());
        $this->line('grants expired: '.$access->sweepExpired());
        $synced = false;
        foreach (ConnectorInstance::query()->withoutGlobalScopes()->where('connector', 'ldap')->where('enabled', true)->get() as $instance) {
            try {
                if ($sync->due($instance)) {
                    $report = $sync->run($instance);
                    $synced = $synced || $report['aborted'] === null;
                    $this->line('sync '.$instance->name.': '.($report['aborted'] ?? 'ok'));
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Dynamic device groups by OU follow the fresh directory data (their policies reach new PCs of the OU).
        if ($synced) {
            try {
                $r = app(\App\Services\Groups\DynamicDeviceGroups::class)->syncAll();
                $this->line('dynamic groups: +'.$r['added'].' -'.$r['removed']);
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Right after a fresh sync (a leaver loses AD access at once), otherwise on its own interval.
        try {
            if ($lifecycle->due() || ($synced && $lifecycle->enabled())) {
                $report = $lifecycle->run();
                $this->line('AD accounts: '.($report['aborted'] ?? 'ok'));
            }
        } catch (Throwable $e) {
            report($e);
        }

        return self::SUCCESS;
    }
}

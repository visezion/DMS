<?php

namespace App\Console\Commands;

use App\Services\Identity\Logon\LogonEventService;
use Illuminate\Console\Command;

/** Deletes Windows sign-in events older than each organisation's retention setting (default 90 days); usernames are personal data. */
class IdentityLogonPruneCommand extends Command
{
    protected $signature = 'dms:identity:logon-prune {--days= : Keep this many days instead of the organisation retention setting}';

    protected $description = 'Delete Windows sign-in events beyond the retention period';

    public function handle(LogonEventService $events): int
    {
        $days = $this->option('days') !== null ? max(1, (int) $this->option('days')) : null;
        $this->info('Pruned '.$events->prune($days).' sign-in event(s).');

        return self::SUCCESS;
    }
}

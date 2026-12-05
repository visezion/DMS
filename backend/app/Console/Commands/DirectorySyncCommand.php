<?php

namespace App\Console\Commands;

use App\Models\ConnectorInstance;
use App\Services\Identity\Sync\LdapSyncService;
use Illuminate\Console\Command;

class DirectorySyncCommand extends Command
{
    protected $signature = 'dms:directory:sync {instance? : Connector instance id (default: every enabled LDAP source)} {--dry-run : Show what would change, change nothing} {--force : Override the safety brake}';
    protected $description = 'Synchronise the DMS directory from LDAP / Active Directory sources';

    public function handle(LdapSyncService $sync): int
    {
        $query = ConnectorInstance::query()->withoutGlobalScopes()->where('connector', 'ldap');
        $instances = $this->argument('instance') ? $query->where('id', $this->argument('instance'))->get() : $query->where('enabled', true)->get();
        if ($instances->isEmpty()) {
            $this->warn('No directory source found.');

            return self::FAILURE;
        }
        $failed = false;
        foreach ($instances as $instance) {
            $r = $sync->run($instance, (bool) $this->option('dry-run'), (bool) $this->option('force'));
            $this->line($instance->name.': '.($r['aborted'] ?? sprintf('users +%d ~%d -%d, groups +%d, computers +%d', $r['users']['create'], $r['users']['update'], $r['users']['deprovision'], $r['groups']['create'], $r['computers']['create'])));
            $failed = $failed || $r['aborted'] !== null;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

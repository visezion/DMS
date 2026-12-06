<?php

namespace App\Console\Commands;

use App\Models\DeviceGroup;
use App\Services\Groups\DynamicDeviceGroups;
use Illuminate\Console\Command;

class GroupsSyncDynamicCommand extends Command
{
    protected $signature = 'dms:groups:sync-dynamic {group? : One device group id (default: every dynamic group)} {--force : Override the safety brake}';
    protected $description = 'Make the members of dynamic device groups follow their rules (OU, host name, OS); joining and leaving queue the group policies and packages';

    public function handle(DynamicDeviceGroups $groups): int
    {
        if ($this->argument('group')) {
            $group = DeviceGroup::query()->withoutGlobalScopes()->findOrFail($this->argument('group'));
            $r = $groups->sync($group, (bool) $this->option('force'));
            $this->line($group->name.': '.($r['aborted'] ?? sprintf('+%d -%d', $r['added'], $r['removed'])));

            return $r['aborted'] === null ? self::SUCCESS : self::FAILURE;
        }
        $r = $groups->syncAll();
        $this->line(sprintf('%d dynamic group(s): +%d -%d, %d stopped by the safety brake', $r['groups'], $r['added'], $r['removed'], $r['stopped']));

        return self::SUCCESS;
    }
}

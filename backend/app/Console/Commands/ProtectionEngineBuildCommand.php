<?php

namespace App\Console\Commands;

use App\Services\Protection\EngineAutoSetup;
use Illuminate\Console\Command;

/**
 * Builds the protection engine on this server and registers it (EngineAutoSetup). The scheduler runs it every minute with
 * --if-needed: it then builds only when somebody pressed "Build now" or an organization has no release of the engine version
 * in the source yet (first start, or an upgrade brought a newer engine). Without --if-needed it builds now.
 */
class ProtectionEngineBuildCommand extends Command
{
    protected $signature = 'dms:protection:engine-build
        {--if-needed : Build only when asked for on the page or when an organization lacks the current engine version}
        {--force : Register the build for every organization that does not have this version, even when nothing asked for it}';

    protected $description = 'Build the protection engine from this server\'s source, register it and activate it when safe';

    public function handle(EngineAutoSetup $setup): int
    {
        if ($this->option('if-needed') && ! $setup->needed()) {
            return self::SUCCESS;
        }

        $this->line('Building the protection engine...');
        $result = $setup->run((bool) $this->option('force'));
        if ($result['status'] === 'busy') {
            $this->warn($result['message']);

            return self::SUCCESS;
        }
        if ($result['status'] === 'failed') {
            $this->error($result['message']);
            $log = $setup->state()['log'];
            if (is_string($log) && $log !== '') {
                $this->line($log);
            }

            return self::FAILURE;
        }
        $this->info($result['message']);

        return self::SUCCESS;
    }
}

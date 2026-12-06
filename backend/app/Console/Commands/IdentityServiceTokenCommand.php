<?php

namespace App\Console\Commands;

use App\Models\Identity\IdentityLogonService;
use App\Services\Identity\Logon\LogonServiceManager;
use App\Support\Tenancy;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Creates or rotates the local token of the built-in Windows sign-in service. The plain token is written to a restricted file on
 * this server (storage/app/identity/service.token) and is never printed; only its hash is stored in the database.
 */
class IdentityServiceTokenCommand extends Command
{
    protected $signature = 'dms:identity:service-token {--tenant= : Organisation id (multi-tenant installs; default: every active organisation)}';

    protected $description = 'Create or rotate the local token of the Windows sign-in service (written to a restricted file)';

    public function handle(LogonServiceManager $manager): int
    {
        $run = function () use ($manager): void {
            $service = $manager->current() ?? IdentityLogonService::query()->create(['status' => IdentityLogonService::DISABLED]);
            $manager->rotate($service, null);
            $this->info('New service token written to '.$manager->tokenPath().' (status: '.$service->status.'; the service only works while it is enabled in Windows sign-in settings).');
        };

        if (TenantContext::standalone()) {
            $run();
        } elseif ($this->option('tenant')) {
            Tenancy::runForTenant((string) $this->option('tenant'), $run);
        } else {
            Tenancy::eachTenant($run);
        }

        return self::SUCCESS;
    }
}

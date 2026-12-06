<?php

namespace App\Providers;

use App\Integrations\Connectors\Ldap\LdapAdapter;
use App\Integrations\Connectors\Ldap\PhpLdapAdapter;
use App\Integrations\Connectors\Oidc\HttpOidcTransport;
use App\Integrations\Connectors\Oidc\OidcTransport;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Identity\IdentityJobs;
use App\Services\Identity\LapsService;
use App\Services\Identity\Lifecycle\AdAccountDirectory;
use App\Services\Identity\Lifecycle\PhpLdapAdAccountDirectory;
use App\Services\Identity\Logon\LogonJobService;
use App\Services\Identity\TempAdminService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Wires identity & access: the network seams of the LDAP and OIDC connectors, the hook that stores agent results of the
 * identity jobs (escrowed passwords, temporary admin grants) without touching the check-in controller, and the schedule.
 */
class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(LdapAdapter::class, PhpLdapAdapter::class);
        $this->app->bind(OidcTransport::class, HttpOidcTransport::class);
        $this->app->bind(AdAccountDirectory::class, PhpLdapAdAccountDirectory::class);
    }

    public function boot(): void
    {
        // Built-in Windows sign-in service (loopback only): limited per token, so a runaway service cannot flood the backend.
        RateLimiter::for('identity-service-api', fn (Request $request) => Limit::perMinute(1200)->by('identity-service-api:'.hash('sha256', (string) $request->bearerToken())));

        JobRun::updated(function (JobRun $run): void {
            if (! in_array($run->status, ['success', 'failed'], true) || ! $run->wasChanged(['status', 'result_payload'])) {
                return;
            }
            try {
                $job = DmsJob::query()->withoutGlobalScopes()->find($run->job_id);
                if (! $job || ! IdentityJobs::isIdentityJobType($job->job_type)) {
                    return;
                }
                if (IdentityJobs::isLogonJobType($job->job_type)) {
                    app(LogonJobService::class)->ingestResult($run, $job);
                } elseif ($job->job_type === IdentityJobs::ROTATE) {
                    app(LapsService::class)->ingestRotationResult($run, $job);
                } else {
                    app(TempAdminService::class)->ingestResult($run, $job);
                }
            } catch (Throwable $e) {
                report($e); // a bookkeeping failure must never break the agent's result upload
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('dms:identity:run-due')->everyMinute()->withoutOverlapping(10);
            $schedule->command('dms:identity:logon-prune')->dailyAt('03:40');
        });
    }
}

<?php

namespace App\Providers;

use App\Integrations\Connectors\Remote\GuacHttp;
use App\Integrations\Connectors\Remote\HttpGuacHttp;
use App\Integrations\Connectors\Remote\MeshControl;
use App\Integrations\Connectors\Remote\WebSocketMeshControl;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Remote\RemoteSession;
use App\Services\Remote\RemoteRules;
use App\Services\Remote\RemoteSessionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Throwable;

/** Remote support wiring: default transports, the consent-answer hook on job results, and the expiry sweep. */
class RemoteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MeshControl::class, WebSocketMeshControl::class);
        $this->app->bind(GuacHttp::class, HttpGuacHttp::class);
    }

    public function boot(): void
    {
        JobRun::updated(function (JobRun $run): void {
            if (! in_array($run->status, ['success', 'failed'], true) || ! $run->wasChanged(['status', 'result_payload'])) {
                return;
            }
            try {
                $job = DmsJob::query()->withoutGlobalScopes()->find($run->job_id);
                if (! $job || ! RemoteRules::isRemoteJobType($job->job_type)) {
                    return;
                }
                $session = RemoteSession::query()->withoutGlobalScopes()->where('consent_job_id', $job->id)->first();
                if ($session) {
                    app(RemoteSessionService::class)->syncConsent($session);
                }
            } catch (Throwable $e) {
                report($e); // bookkeeping must never break the agent's result upload
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('dms:remote:sweep')->everyTwoMinutes()->withoutOverlapping(10);
        });
    }
}

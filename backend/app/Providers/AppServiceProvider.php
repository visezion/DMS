<?php

namespace App\Providers;

use App\Events\AutonomousTriggerDetected;
use App\Listeners\QueueAutonomousEvaluation;
use App\Models\ApprovalRequest;
use App\Models\CorrelatedIncident;
use App\Models\DeviceHealthScore;
use App\Models\DeviceRiskScore;
use App\Models\JobRun;
use App\Models\ProtectionCommand;
use App\Models\ThreatFinding;
use App\Observers\CorrelatedIncidentObserver;
use App\Observers\DeviceHealthScoreObserver;
use App\Observers\DeviceRiskScoreObserver;
use App\Observers\JobRunObserver;
use App\Observers\ProtectionRemediationLinkObserver;
use App\Observers\ThreatFindingObserver;
use App\Support\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ThreatFinding::observe(ThreatFindingObserver::class);
        CorrelatedIncident::observe(CorrelatedIncidentObserver::class);
        DeviceRiskScore::observe(DeviceRiskScoreObserver::class);
        DeviceHealthScore::observe(DeviceHealthScoreObserver::class);
        JobRun::observe(JobRunObserver::class);
        // AI protection commands (vetted remediation actions) report their progress back to the remediation action.
        ProtectionCommand::observe(ProtectionRemediationLinkObserver::class);
        ApprovalRequest::observe(ProtectionRemediationLinkObserver::class);

        // Workstation Protection: recovery codes and the console password are brute-force / abuse sensitive.
        RateLimiter::for('protection-recovery', fn (Request $request) => Limit::perMinute(10)->by('protection-recovery:'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('protection-secret', fn (Request $request) => Limit::perMinute(5)->by('protection-secret:'.($request->user()?->id ?? $request->ip())));

        Event::listen(
            AutonomousTriggerDetected::class,
            QueueAutonomousEvaluation::class
        );
    }
}

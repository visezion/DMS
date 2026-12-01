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
use App\Services\Settings\SettingsService;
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
        $this->app->singleton(SettingsService::class);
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

        // Abuse limits for unauthenticated / device-facing endpoints (per IP, or per device where it is identified).
        RateLimiter::for('admin-login', fn (Request $request) => Limit::perMinute(20)->by('admin-login:'.$request->ip()));
        RateLimiter::for('self-signup', fn (Request $request) => Limit::perHour(5)->by('self-signup:'.$request->ip()));
        RateLimiter::for('device-enroll', fn (Request $request) => Limit::perMinute(30)->by('device-enroll:'.$request->ip()));
        RateLimiter::for('device-api', fn (Request $request) => Limit::perMinute(240)->by('device-api:'.($request->header('X-DMS-Device-Id') ?: $request->ip())));

        $this->applyRuntimeSettings();

        Event::listen(
            AutonomousTriggerDetected::class,
            QueueAutonomousEvaluation::class
        );
    }

    /**
     * DB-backed settings (SettingsService) that used to be written into .env from the web UI.
     */
    private function applyRuntimeSettings(): void
    {
        try {
            $settings = $this->app->make(SettingsService::class);
            $appUrl = $settings->get('app.url');
            if (is_string($appUrl) && $appUrl !== '') {
                config(['app.url' => $appUrl]);
            }
            if ($settings->get('session.secure_cookie')) {
                config(['session.secure' => true]);
            }
            // The UI can only harden: debug can be forced off, never on.
            if ($settings->get('app.force_debug_off')) {
                config(['app.debug' => false]);
            }
        } catch (\Throwable) {
            // Database not available yet (fresh install, migrations): settings default to config values.
        }
    }
}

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
use App\Auth\TenantAwareUserProvider;
use App\Models\PersonalAccessToken;
use App\Services\Settings\SettingsService;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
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
        // Stored dates have no zone and are read in PHP's default zone (the organization's time zone once set, see boot()).
        // A date written in another zone (code often keeps instants in UTC) must be converted first, or it comes back shifted
        // by the zone offset: a class booked for 23:34 in Europe/Athens came back as 21:34 local. Eloquent attributes go through
        // Date::instance(), query values through the connection (App\Database\NormalizesDateBindings).
        \Illuminate\Support\Facades\Date::useCallable(static function ($date) {
            return $date instanceof \Carbon\CarbonInterface && $date->getTimezone()->getName() !== date_default_timezone_get()
                ? $date->setTimezone(date_default_timezone_get())
                : $date;
        });
        \Illuminate\Database\Connection::resolverFor('pgsql', fn ($connection, $database, $prefix, $config) => new \App\Database\PostgresConnection($connection, $database, $prefix, $config));
        \Illuminate\Database\Connection::resolverFor('sqlite', fn ($connection, $database, $prefix, $config) => new \App\Database\SQLiteConnection($connection, $database, $prefix, $config));

        $this->app->singleton(TenantContext::class);
        $this->app->singleton(SettingsService::class);
        $this->app->scoped(\App\Services\Printing\PrintPcReadiness::class);
        $this->app->bind(\App\Services\GroupPolicy\SambaTool\SambaToolRunner::class, \App\Services\GroupPolicy\SambaTool\ChannelSambaToolRunner::class);
        $this->app->bind(\App\Services\Printing\Server\PrintServerRunner::class, \App\Services\Printing\Server\SshPrintServerRunner::class);
        $this->app->bind(\App\Services\GroupPolicy\GpoLdapWriter::class, \App\Services\GroupPolicy\PhpLdapGpoWriter::class);
        $this->app->bind(\App\Services\GroupPolicy\Setup\SambaDirectoryAdmin::class, \App\Services\GroupPolicy\Setup\PhpLdapSambaDirectoryAdmin::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Field names in validation messages: readable names for dotted keys too (see FriendlyValidator).
        \Illuminate\Support\Facades\Validator::resolver(
            fn ($translator, array $data, array $rules, array $messages, array $attributes) => new \App\Support\FriendlyValidator($translator, $data, $rules, $messages, $attributes)
        );
        ThreatFinding::observe(ThreatFindingObserver::class);
        CorrelatedIncident::observe(CorrelatedIncidentObserver::class);
        DeviceRiskScore::observe(DeviceRiskScoreObserver::class);
        DeviceHealthScore::observe(DeviceHealthScoreObserver::class);
        JobRun::observe(JobRunObserver::class);
        // Only the code-signing trust sync may create codesign_trust jobs (see CodeSigningJobGuard).
        \App\Models\DmsJob::observe(\App\Observers\DmsJobCodeSigningObserver::class);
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
        $this->registerTenancy();

        Event::listen(
            AutonomousTriggerDetected::class,
            QueueAutonomousEvaluation::class
        );
    }

    /**
     * Tenancy plumbing: tenant-aware authentication, tenant-bound API tokens and tenant propagation through queues
     * (docs/strategy/TENANCY.md). The tenant of the dispatching context travels in the job payload and is restored
     * by the worker around each job; a job dispatched without a context runs without one (fail closed).
     */
    private function registerTenancy(): void
    {
        Auth::provider('tenant-eloquent', fn ($app, array $config) => new TenantAwareUserProvider($app['hash'], $config['model']));
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Payload hooks are static and merged recursively: register exactly once per boot (the test lifecycle flushes them).
        Queue::createPayloadUsing(function ($connection, $queue, $payload) {
            $context = app(TenantContext::class);

            return ['tenant_context' => [
                'tenant_id' => $context->explicitTenantId() ?? '',
                'platform' => $context->isPlatform() ? 1 : 0,
            ]];
        });

        Queue::before(function (JobProcessing $event): void {
            $context = app(TenantContext::class);
            $key = $this->jobKey($event->job);
            $context->rememberJobSnapshot($key);
            $saved = $event->job->payload()['tenant_context'] ?? [];
            $context->clear();
            if (! empty($saved['tenant_id'])) {
                $context->setTenantId((string) $saved['tenant_id']);
            } elseif (! empty($saved['platform'])) {
                $context->setPlatform(true);
            }
        });
        $restore = function ($event): void {
            app(TenantContext::class)->restoreJobSnapshot($this->jobKey($event->job));
        };
        Queue::after($restore);
        Queue::failing($restore);
        Queue::exceptionOccurred($restore);

        // Console: the scheduler / platform commands (dms:*, db:seed) run explicitly as platform, because they work
        // across organisations (their rows carry tenant_id). Any other artisan command starts with no context.
        $platformSnapshots = [];
        Event::listen(CommandStarting::class, function (CommandStarting $event) use (&$platformSnapshots): void {
            $name = (string) $event->command;
            if (str_starts_with($name, 'dms:') || $name === 'db:seed') {
                $context = app(TenantContext::class);
                $platformSnapshots[] = $context->snapshot();
                $context->setPlatform(true);
            }
        });
        Event::listen(CommandFinished::class, function (CommandFinished $event) use (&$platformSnapshots): void {
            $name = (string) $event->command;
            if ((str_starts_with($name, 'dms:') || $name === 'db:seed') && $platformSnapshots !== []) {
                app(TenantContext::class)->restore(array_pop($platformSnapshots));
            }
        });
    }

    private function jobKey(object $job): string
    {
        $uuid = method_exists($job, 'uuid') ? $job->uuid() : null;

        return (string) ($uuid ?: spl_object_id($job));
    }

    /**
     * DB-backed settings (SettingsService) that used to be written into .env from the web UI.
     */
    private function applyRuntimeSettings(): void
    {
        // APP_URL from .env, before the database setting replaces it: the server mode below needs it.
        $envUrl = (string) config('app.url', '');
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
            // The organization's time zone (setup wizard, Settings > Organization) is the application time zone:
            // times are shown in it and typed-in times (classes, maintenance windows) are read in it.
            $timezone = $settings->get('org.timezone');
            if (is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                config(['app.timezone' => $timezone]);
                date_default_timezone_set($timezone);
            }
        } catch (\Throwable) {
            // Database not available yet (fresh install, migrations): settings default to config values.
        }

        // The server mode (testing = HTTP only, production = HTTPS only) wins over the settings above.
        \App\Support\ServerMode::apply($envUrl);
    }
}

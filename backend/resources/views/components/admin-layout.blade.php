<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
@php
    $brandData = \App\Support\Branding::get();
    $brandName = $brandData['name'];
    $brandTagline = $brandData['tagline'];
    $brandLogo = $brandData['logo_url'];
    $brandFavicon = $brandData['favicon_url'];
    $endpointIntelligenceSetting = \App\Models\ControlPlaneSetting::query()->find('endpoint_intelligence.enabled');
    $endpointIntelligenceEnabled = is_array($endpointIntelligenceSetting?->value ?? null)
        ? (bool) ($endpointIntelligenceSetting->value['value'] ?? true)
        : true;
    $topbarUser = auth()->user();
    $topbarUserName = trim((string) ($topbarUser?->name ?? 'User')) ?: 'User';
    $topbarInitial = strtoupper(substr($topbarUserName, 0, 1));
    $topbarIsSuperAdmin = false;
    $topbarCanManageSaasTenants = false;
    $standaloneMode = (bool) config('dms.standalone_mode', true);
    if ($topbarUser) {
        $topbarIsSuperAdmin = \Illuminate\Support\Facades\DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $topbarUser->id)
            ->where('roles.slug', 'super-admin')
            ->exists();

        if ($topbarIsSuperAdmin && ! $standaloneMode) {
            if (empty($topbarUser->tenant_id)) {
                $topbarCanManageSaasTenants = true;
            } else {
                $hasPlatformSuperAdmin = \Illuminate\Support\Facades\DB::table('users')
                    ->join('role_user', 'role_user.user_id', '=', 'users.id')
                    ->join('roles', 'roles.id', '=', 'role_user.role_id')
                    ->whereNull('users.tenant_id')
                    ->where('roles.slug', 'super-admin')
                    ->exists();
                $topbarCanManageSaasTenants = ! $hasPlatformSuperAdmin;
            }
        }
    }
    $topbarPermissionSlugs = collect();
    if ($topbarUser) {
        $topbarPermissionSlugs = \Illuminate\Support\Facades\DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->join('permission_role', 'permission_role.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('role_user.user_id', $topbarUser->id)
            ->pluck('permissions.slug')
            ->map(fn ($slug) => (string) $slug)
            ->unique()
            ->values();
    }
    $topbarCan = function ($permissions) use ($topbarIsSuperAdmin, $topbarPermissionSlugs): bool {
        if ($topbarIsSuperAdmin) {
            return true;
        }

        foreach ((array) $permissions as $permission) {
            if ($topbarPermissionSlugs->contains((string) $permission)) {
                return true;
            }
        }

        return false;
    };
    $navCanManageDevices = $topbarCan(['devices.read', 'devices.write']);
    $navCanWriteDevices = $topbarCan('devices.write');
    $navCanManageGroups = $topbarCan(['groups.read', 'groups.write']);
    $navCanWriteGroups = $topbarCan('groups.write');
    $navCanManagePackages = $topbarCan(['packages.read', 'packages.write']);
    $navCanWritePackages = $topbarCan('packages.write');
    $navCanManagePolicies = $topbarCan(['policies.read', 'policies.write']);
    $navCanWritePolicies = $topbarCan('policies.write');
    $navCanManageJobs = $topbarCan(['jobs.read', 'jobs.write']);
    $navCanAccessAudit = $topbarCan('audit.read');
    $navCanUseAssistant = $topbarCan('assistant.use');
    $navCanReadHealth = $topbarCan('health.read');
    $navCanReadRisk = $topbarCan('risk.read');
    $navCanReadIncidents = $topbarCan('incidents.read');
    $navCanReadRemediation = $topbarCan('remediation.read');
    $navCanApproveRemediation = $topbarCan('remediation.approve');
    $navCanManageAutonomy = $topbarCan('autonomy.manage');
    $navCanReadAutonomous = $topbarCan('autonomous.read');
    $navCanManageAutonomous = $topbarCan('autonomous.manage');
    $navCanApproveAutonomous = $topbarCan('autonomous.approve');
    $navCanExecuteAutonomous = $topbarCan('autonomous.execute');
    $navShowEndpointIntelligence = $endpointIntelligenceEnabled && (
        $navCanReadHealth
        || $navCanReadRisk
        || $navCanReadIncidents
        || $navCanUseAssistant
        || $navCanReadRemediation
        || $navCanApproveRemediation
        || $navCanManageAutonomy
        || $navCanReadAutonomous
        || $navCanManageAutonomous
        || $navCanApproveAutonomous
        || $navCanExecuteAutonomous
    );
    $navCanViewProtection = $topbarCan('protection.view');
    $topbarUserAvatar = null;
    $profileSettingValue = [];
    if ($topbarUser) {
        $profileSetting = \App\Models\ControlPlaneSetting::query()->find('users.profile.'.$topbarUser->id);
        $profileSettingValue = is_array($profileSetting?->value ?? null) ? ($profileSetting->value['value'] ?? []) : [];
        if (is_array($profileSettingValue) && is_string($profileSettingValue['avatar_url'] ?? null)) {
            $topbarUserAvatar = trim((string) $profileSettingValue['avatar_url']) ?: null;
        }
    }
    $supportedLocales = \App\Support\LocaleManager::supported();
    $topbarCurrentLocale = \App\Support\LocaleManager::normalize((string) (session('locale') ?? ($profileSettingValue['locale'] ?? config('app.locale', 'en'))));
    $topbarCurrentLocaleLabel = $supportedLocales[$topbarCurrentLocale] ?? strtoupper($topbarCurrentLocale);
    if (is_string($topbarUserAvatar) && $topbarUserAvatar !== '') {
        if (preg_match('/^https?:\/\//i', $topbarUserAvatar) === 1) {
            $path = parse_url($topbarUserAvatar, PHP_URL_PATH);
            $topbarUserAvatar = is_string($path) ? $path : '';
        }
        $uploadsPos = strpos($topbarUserAvatar, '/uploads/avatars/');
        if ($uploadsPos !== false) {
            $topbarUserAvatar = substr($topbarUserAvatar, $uploadsPos);
        }
        $topbarUserAvatar = '/'.ltrim($topbarUserAvatar, '/');
        if (!str_starts_with($topbarUserAvatar, '/uploads/avatars/')) {
            $topbarUserAvatar = null;
        }
    }
    $topbarMetricsTtlSeconds = max(15, min(300, (int) config('dms.layout_metrics_ttl_seconds', 45)));
    // Tenant-scoped counters only exist inside a resolved tenant context (a platform user who has not selected an
    // organization sees none); the cache key follows the resolved context, never the session alone.
    $topbarTenantContext = app(\App\Support\TenantContext::class);
    $topbarTenancyReady = $topbarTenantContext->tenantId() !== null || $topbarTenantContext->isPlatform();
    $topbarMetricsTenantScope = (string) ($topbarTenantContext->tenantId() ?? ($topbarTenantContext->isPlatform() ? 'platform-all' : 'none'));
    $topbarMetricsCachePrefix = 'admin.layout.metrics.'.$topbarMetricsTenantScope.'.';

    $securitySettingKeys = [
        'security.production_lock_mode',
        'security.signature_bypass_enabled',
        'auth.require_mfa',
        'auth.max_login_attempts',
        'auth.lockout_minutes',
        'scripts.auto_allow_run_command_hashes',
        'scripts.allowed_sha256',
        'jobs.kill_switch',
        'jobs.max_retries',
        'jobs.base_backoff_seconds',
        'devices.delete_cleanup_before_uninstall',
        'packages.download_url_mode',
    ];
    $securitySettings = collect(\Illuminate\Support\Facades\Cache::remember(
        $topbarMetricsCachePrefix.'security-settings',
        now()->addSeconds($topbarMetricsTtlSeconds),
        function () use ($securitySettingKeys) {
            return \App\Models\ControlPlaneSetting::query()
                ->whereIn('key', $securitySettingKeys)
                ->get(['key', 'value'])
                ->mapWithKeys(function ($row) {
                    $val = is_array($row->value ?? null) ? ($row->value['value'] ?? null) : null;
                    return [$row->key => $val];
                })
                ->all();
        }
    ));
    $securityGet = function (string $key, mixed $default = null) use ($securitySettings) {
        return $securitySettings->has($key) ? $securitySettings->get($key) : $default;
    };

    $securitySignatureBypassEnabled = false;
    $securityDefaultRequireMfa = !app()->environment(['local', 'testing']);
    $securityAuthRequireMfa = (bool) $securityGet('auth.require_mfa', $securityDefaultRequireMfa);
    $securityAuthMaxAttempts = max(1, (int) $securityGet('auth.max_login_attempts', 5));
    $securityAuthLockoutMinutes = max(1, (int) $securityGet('auth.lockout_minutes', 15));
    $securityAutoAllow = (bool) $securityGet('scripts.auto_allow_run_command_hashes', false);
    $securityAllowedHashes = $securityGet('scripts.allowed_sha256', []);
    if (!is_array($securityAllowedHashes)) {
        $securityAllowedHashes = [];
    }
    $topbarKillSwitchEnabled = (bool) $securityGet('jobs.kill_switch', false);
    $topbarKillSwitchCardClass = $topbarKillSwitchEnabled
        ? 'kill-switch-card kill-switch-card-halted'
        : 'kill-switch-card kill-switch-card-live';
    $topbarKillSwitchIconClass = $topbarKillSwitchEnabled
        ? 'kill-switch-icon-shell kill-switch-icon-shell-halted'
        : 'kill-switch-icon-shell';
    $topbarKillSwitchIconTone = $topbarKillSwitchEnabled ? 'text-rose-700' : 'text-emerald-700';
    $topbarKillSwitchActionTone = $topbarKillSwitchEnabled ? 'text-rose-700' : 'text-emerald-700';
    $topbarKillSwitchActionChip = $topbarKillSwitchEnabled
        ? 'kill-switch-chip kill-switch-chip-restore'
        : 'kill-switch-chip kill-switch-chip-danger';
    $topbarKillSwitchCardStyle = $topbarKillSwitchEnabled
        ? 'border-color:#fb7185;background-color:#fff1f2;'
        : 'border-color:#86efac;background-color:#f0fdf4;';
    $topbarKillSwitchIconStyle = $topbarKillSwitchEnabled
        ? 'border-color:#fb7185;background-color:#ffe4e6;'
        : 'border-color:#86efac;background-color:#f0fdf4;';
    $topbarKillSwitchChipStyle = $topbarKillSwitchEnabled
        ? 'border-color:#be123c;background-color:#be123c;color:#ffffff;'
        : 'border-color:#16a34a;background-color:#f0fdf4;color:#166534;';
    $topbarKillSwitchStatus = $topbarKillSwitchEnabled ? 'Dispatch Halted' : 'Dispatch Live';
    $topbarKillSwitchCardStatus = $topbarKillSwitchEnabled ? 'Halted' : 'Active';
    $topbarKillSwitchActionLabel = $topbarKillSwitchEnabled ? 'Restore Dispatch' : 'Engage Kill Switch';
    $topbarKillSwitchSummary = $topbarKillSwitchEnabled
        ? 'Dispatch is paused.'
        : 'Halts new command dispatch.';
    $topbarKillSwitchModalTitle = $topbarKillSwitchEnabled ? 'Restore Command Dispatch' : 'Engage Emergency Kill Switch';
    $topbarKillSwitchModalDescription = $topbarKillSwitchEnabled
        ? 'Release the kill switch and allow new command dispatch to continue from the control plane.'
        : 'Immediately stop all new command dispatch from the control plane until an administrator explicitly restores it.';
    $topbarKillSwitchConfirmLabel = $topbarKillSwitchEnabled ? 'Restore Dispatch' : 'Engage Kill Switch';
    $topbarKillSwitchConfirmPhrase = $topbarKillSwitchEnabled ? 'RESTORE DISPATCH' : 'PAUSE DISPATCH';
    $topbarKillSwitchBarClass = $topbarKillSwitchEnabled ? 'bg-rose-600' : 'bg-rose-500';
    $topbarKillSwitchBarWidth = $topbarKillSwitchEnabled ? 100 : 42;
    $securityMaxRetries = (int) $securityGet('jobs.max_retries', 3);
    $securityBaseBackoff = (int) $securityGet('jobs.base_backoff_seconds', 30);
    $securityDeleteCleanup = (bool) $securityGet('devices.delete_cleanup_before_uninstall', false);
    $securityDownloadUrlMode = (string) $securityGet('packages.download_url_mode', 'public');

    $securityAppUrl = (string) config('app.url', '');
    $securityAppDebug = (bool) config('app.debug', false);
    $securitySessionSecure = (bool) config('session.secure', false);
    $securityAppEnv = strtolower((string) config('app.env', 'local'));
    $securityHttpsConfigured = str_starts_with(strtolower($securityAppUrl), 'https://');
    $securityStaleActiveRuns = (int) \Illuminate\Support\Facades\Cache::remember(
        $topbarMetricsCachePrefix.'stale-active-runs',
        now()->addSeconds($topbarMetricsTtlSeconds),
        fn () => ! $topbarTenancyReady ? 0 : \App\Models\JobRun::query()
            ->whereIn('status', ['pending', 'acked', 'running'])
            ->where('updated_at', '<', now()->subMinutes(30))
            ->count()
    );
    $securityRecentFailedRuns = (int) \Illuminate\Support\Facades\Cache::remember(
        $topbarMetricsCachePrefix.'recent-failed-runs',
        now()->addSeconds($topbarMetricsTtlSeconds),
        fn () => ! $topbarTenancyReady ? 0 : \App\Models\JobRun::query()
            ->whereIn('status', ['failed', 'non_compliant'])
            ->where('updated_at', '>=', now()->subHours(24))
            ->count()
    );

    // The same checks and score as the Security hardening page (two lists had drifted apart: 33% here, 38% there).
    $topbarSecurityScore = (int) \Illuminate\Support\Facades\Cache::remember(
        $topbarMetricsCachePrefix.'security-score',
        now()->addSeconds($topbarMetricsTtlSeconds),
        fn () => $topbarTenancyReady ? app(\App\Services\Security\HardeningControls::class)->score() : 100
    );
    $topbarSecurityTone = $topbarSecurityScore >= 85
        ? ['text' => 'text-emerald-700', 'bg' => 'bg-emerald-50 border-emerald-200', 'bar' => 'bg-emerald-500']
        : ($topbarSecurityScore >= 65
            ? ['text' => 'text-amber-700', 'bg' => 'bg-amber-50 border-amber-200', 'bar' => 'bg-amber-500']
            : ['text' => 'text-rose-700', 'bg' => 'bg-rose-50 border-rose-200', 'bar' => 'bg-rose-500']);

    $aiAccuracyWindowDays = 30;
    $aiAccuracyStats = \Illuminate\Support\Facades\Cache::remember(
        $topbarMetricsCachePrefix.'ai-accuracy-'.$aiAccuracyWindowDays.'d',
        now()->addSeconds($topbarMetricsTtlSeconds),
        function () use ($aiAccuracyWindowDays, $topbarTenancyReady) {
            if (! $topbarTenancyReady) {
                return ['reviewed' => 0, 'correct' => 0];
            }
            $reviewed = \App\Models\BehaviorPolicyFeedback::query()
                ->whereIn('decision', ['approved', 'edited', 'rejected', 'false_positive', 'false_negative'])
                ->where('created_at', '>=', now()->subDays($aiAccuracyWindowDays))
                ->count();
            $correct = \App\Models\BehaviorPolicyFeedback::query()
                ->whereIn('decision', ['approved', 'edited'])
                ->where('created_at', '>=', now()->subDays($aiAccuracyWindowDays))
                ->count();

            return ['reviewed' => (int) $reviewed, 'correct' => (int) $correct];
        }
    );
    $aiAccuracyReviewedTotal = (int) ($aiAccuracyStats['reviewed'] ?? 0);
    $aiAccuracyCorrectTotal = (int) ($aiAccuracyStats['correct'] ?? 0);
    $topbarAiAccuracy = $aiAccuracyReviewedTotal > 0
        ? max(0, min(100, (int) round(($aiAccuracyCorrectTotal / $aiAccuracyReviewedTotal) * 100)))
        : null;
    $topbarAiTone = $topbarAiAccuracy === null
        ? ['text' => 'text-slate-700', 'bg' => 'bg-slate-50 border-slate-200', 'bar' => 'bg-slate-400']
        : ($topbarAiAccuracy >= 85
            ? ['text' => 'text-emerald-700', 'bg' => 'bg-emerald-50 border-emerald-200', 'bar' => 'bg-emerald-500']
            : ($topbarAiAccuracy >= 65
                ? ['text' => 'text-amber-700', 'bg' => 'bg-amber-50 border-amber-200', 'bar' => 'bg-amber-500']
                : ['text' => 'text-amber-800', 'bg' => 'bg-amber-100 border-amber-300', 'bar' => 'bg-amber-500']));

    $processExistsByPattern = function (string $pattern): bool {
        if (DIRECTORY_SEPARATOR === '\\') {
            $escaped = str_replace("'", "''", $pattern);
            $cmd = 'wmic process where "Name=\'php.exe\' and CommandLine like \'%'.$escaped.'%\'" get ProcessId /value 2>NUL';
            $output = shell_exec($cmd);
            if (is_string($output) && preg_match('/ProcessId=\\d+/', $output) === 1) {
                return true;
            }

            $fallback = shell_exec('tasklist /FI "IMAGENAME eq php.exe" 2>NUL');
            return is_string($fallback) && stripos($fallback, 'php.exe') !== false;
        }

        $safe = escapeshellarg($pattern);
        $output = shell_exec('pgrep -af '.$safe.' 2>/dev/null');
        return is_string($output) && trim($output) !== '';
    };

    $runtimeHeartbeatIsFresh = function (string $name, int $maxAgeSeconds = 90): bool {
        $path = storage_path('runtime'.DIRECTORY_SEPARATOR.$name);
        if (!is_file($path)) {
            return false;
        }

        $raw = trim((string) @file_get_contents($path));
        if ($raw === '') {
            return false;
        }

        $timestamp = 0;
        if (is_numeric($raw)) {
            $timestamp = (int) $raw;
        } else {
            $parsed = strtotime($raw);
            $timestamp = $parsed !== false ? (int) $parsed : 0;
        }

        if ($timestamp <= 0) {
            return false;
        }

        return abs(time() - $timestamp) <= $maxAgeSeconds;
    };

    $runtimeStatus = \Illuminate\Support\Facades\Cache::remember(
        $topbarMetricsCachePrefix.'runtime-status',
        now()->addSeconds($topbarMetricsTtlSeconds),
        function () use ($runtimeHeartbeatIsFresh, $processExistsByPattern) {
            $queueRunning = $runtimeHeartbeatIsFresh('queue-heartbeat') || $processExistsByPattern('artisan queue:work');
            $schedulerRunning = $runtimeHeartbeatIsFresh('scheduler-heartbeat') || $processExistsByPattern('artisan schedule:work');

            $agentBackendWorkdir = trim((string) config('dms.agent_backend.workdir', ''));
            if ($agentBackendWorkdir === '') {
                $agentBackendWorkdir = base_path('agent-backend');
            }
            $agentBackendConfigured = is_dir($agentBackendWorkdir);
            $agentBackendHost = (string) config('dms.agent_backend.host', '127.0.0.1');
            $agentBackendPort = (int) config('dms.agent_backend.port', 8000);
            $agentBackendRunning = false;
            $agentBackendError = null;

            if ($agentBackendConfigured) {
                $agentErrno = 0;
                $agentErrstr = '';
                $agentConnection = @fsockopen($agentBackendHost, $agentBackendPort, $agentErrno, $agentErrstr, 1.2);
                $agentBackendRunning = is_resource($agentConnection);
                if ($agentBackendRunning) {
                    @fclose($agentConnection);
                }
                $agentBackendError = $agentBackendRunning
                    ? null
                    : (trim($agentErrstr) !== '' ? trim($agentErrstr) : ('connect errno '.$agentErrno));
            }

            $runtimeRunning = $queueRunning && $schedulerRunning;
            return [
                'aiRuntimeQueueRunning' => $queueRunning,
                'aiRuntimeSchedulerRunning' => $schedulerRunning,
                'aiRuntimeRunning' => $runtimeRunning,
                'agentBackendConfigured' => $agentBackendConfigured,
                'agentBackendHost' => $agentBackendHost,
                'agentBackendPort' => $agentBackendPort,
                'agentBackendRunning' => $agentBackendRunning,
                'agentBackendError' => $agentBackendError,
                'showRuntimePopup' => ! $runtimeRunning || ($agentBackendConfigured && ! $agentBackendRunning),
            ];
        }
    );
    $aiRuntimeQueueRunning = (bool) ($runtimeStatus['aiRuntimeQueueRunning'] ?? false);
    $aiRuntimeSchedulerRunning = (bool) ($runtimeStatus['aiRuntimeSchedulerRunning'] ?? false);
    $aiRuntimeRunning = (bool) ($runtimeStatus['aiRuntimeRunning'] ?? false);
    $agentBackendConfigured = (bool) ($runtimeStatus['agentBackendConfigured'] ?? false);
    $agentBackendHost = (string) ($runtimeStatus['agentBackendHost'] ?? '127.0.0.1');
    $agentBackendPort = (int) ($runtimeStatus['agentBackendPort'] ?? 8000);
    $agentBackendRunning = (bool) ($runtimeStatus['agentBackendRunning'] ?? false);
    $agentBackendError = is_string($runtimeStatus['agentBackendError'] ?? null) ? $runtimeStatus['agentBackendError'] : null;
    $showRuntimePopup = (bool) ($runtimeStatus['showRuntimePopup'] ?? false);
    // Navigation, breadcrumb trail and quick search all answer "may this user open it?" the same way (NavContext), which also
    // checks the target route's own permission middleware, so no link ends in a 403.
    $navContext = \App\Support\Navigation\NavContext::forRequest();
    $navFlags = $navContext->flags();
    // "Getting started" leaves the sidebar at 100% (cached check); on the page itself it stays so the menu shows where you are.
    if (auth()->user() && ! request()->routeIs('admin.getting-started*')) {
        $navFlags['setup_complete'] = app(\App\Services\Setup\GettingStartedGuide::class)->setupComplete(auth()->user(), $navContext);
    }
    $navGroups =\App\Support\Navigation\AdminNavigation::visible($navContext->canClosure(), $navFlags);
    $navCurrent = \App\Support\Navigation\AdminNavigation::current($navGroups);
    $breadcrumbs = \App\Support\Navigation\Breadcrumbs::trail($navGroups, request()->route()?->getName(), $heading ?? $title ?? null, route('admin.dashboard'));
    // A ticket page ends the trail with the ticket number, so the reader knows which ticket it is.
    if (request()->route()?->getName() === 'admin.helpdesk.show' && count($breadcrumbs) > 1) {
        $crumbTicket = \App\Models\Helpdesk\Ticket::query()->find((string) request()->route('ticketId'));
        if ($crumbTicket) {
            $crumbLast = count($breadcrumbs) - 1;
            $breadcrumbs[$crumbLast]['current'] = false;
            $breadcrumbs[$crumbLast]['url'] = route('admin.helpdesk.index');
            $breadcrumbs[] = ['label' => $crumbTicket->reference(), 'url' => null, 'current' => true, 'data' => true];
        }
    }
    $paletteEntries = \App\Support\Navigation\CommandPalette::entries($navContext);
    // The window title bar names the page like the breadcrumb does (translated, data marked translate="no").
    $muCrumb = $breadcrumbs === [] ? null : $breadcrumbs[array_key_last($breadcrumbs)];
    if ($muCrumb !== null && request()->routeIs('admin.dashboard')) {
        $muCrumb['label'] = 'Overview';
    }
    // Modern view: every menu group is its own app in the desktop (its own layout, menu place and color).
    $muAppGroup = collect($navGroups)->first(fn ($g) => empty($g['flat']) && ! empty($g['active']));
    $muApp = $muAppGroup ? (string) $muAppGroup['key'] : 'home';
    $muAppName = $muAppGroup ? (string) $muAppGroup['label'] : 'Home';
    $muAppIcon = $muAppGroup ? (string) $muAppGroup['icon'] : 'layout-dashboard';
@endphp
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    @php
        // Module pages pass "<page> - <module>"; when both halves are the same word ("Updates - Updates") show it once.
        $pageTitle = isset($title) && $title !== '' ? trim((string) $title) : null;
        if ($pageTitle !== null && preg_match('/^(.+?) - \1$/u', $pageTitle, $titleParts)) {
            $pageTitle = $titleParts[1];
        }
    @endphp
    <title{!! ! empty($titleIsData) ? ' translate="no"' : '' !!}>{{ \App\Support\Branding::title($pageTitle) }}</title>
    @include('partials.theme-init')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- No external fonts or icons: system font stack, inline Lucide icons. Tokens and components are inlined below. --}}
    @include('partials.design-system')
    @include('partials.navigation-extras')
    @include('partials.branding-head')
    @php
        // CSS cannot be translated by the page translator: the Show / Hide cue of disclosure sections gets its words here.
        $uiPhrase = fn (string $word): string => addcslashes(app(\App\Support\UiTextLocalizer::class)->translatePlain($word, app()->getLocale())['text'], '"\\<>&');
    @endphp
    <style>:root { --ui-details-show: "{!! $uiPhrase('Show') !!}"; --ui-details-hide: "{!! $uiPhrase('Hide') !!}"; }</style>
    @include('partials.modern-ui')
</head>
<body
    class="min-h-screen text-ink admin-layout-shell"
    data-mu-app="{{ $muApp }}"
>
<a href="#main-content" class="ds-skip">Skip to content</a>
<div class="mu-wall" aria-hidden="true"></div>
<div id="admin-shell" class="ds-shell">
    {{-- Modern view: the wallpaper again, clipped to the strip behind the floating top bar, so a scrolled window never shows
         there. Inside the shell so it stacks between the window and the top bar. --}}
    <div class="mu-wall-cap" aria-hidden="true"><div class="mu-wall"></div></div>
    <aside class="ds-sidebar" aria-label="Sidebar">
        <a href="{{ route('admin.dashboard') }}" class="ds-brand" style="text-decoration:none" data-mu-home-link data-classic-href="{{ route('admin.dashboard') }}">
            @if($brandLogo !== '')
                <img src="{{ $brandLogo }}" alt="{{ $brandName }}">
            @else
                <span class="ds-brand-mark"><x-icon name="shield-check" :size="20" /></span>
                <span class="ds-brand-name">{{ $brandName }}</span>
            @endif
        </a>
        @include('partials.admin-nav', ['navGroups' => $navGroups])
    </aside>
    @include('partials.modern-ui.group-menu', ['group' => $muAppGroup])

    <main class="ds-main" data-mu-app="{{ $muApp }}">
        <header class="ds-topbar">
            <div class="ds-topbar-left">
                <a href="{{ route('admin.dashboard') }}" class="mu-only mu-menubar-brand" title="Overview"><span class="mu-menubar-mark"><x-icon name="shield-check" :size="16" /></span><span translate="no">{{ $brandName }}</span></a>
                <button
                    type="button"
                    id="mobile-nav-open"
                    class="ds-icon-btn ds-only-mobile"
                    aria-label="Open menu"
                    aria-controls="mobile-nav-overlay"
                    aria-expanded="false"
                >
                    <x-icon name="menu" :size="20" />
                </button>
                <nav class="ds-crumb" aria-label="Breadcrumb" data-breadcrumb>
                    <ol>
                        @foreach($breadcrumbs as $crumb)
                            <li>
                                @if($crumb['url'] && ! $crumb['current'])
                                    <a href="{{ $crumb['url'] }}">{{ $crumb['label'] }}</a>
                                @elseif($crumb['current'])
                                    <strong aria-current="page"{!! (! empty($titleIsData) && ! empty($crumb['fallback'])) || ! empty($crumb['data']) ? ' translate="no"' : '' !!}>{{ $crumb['label'] }}</strong>
                                @else
                                    <span>{{ $crumb['label'] }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </nav>
            </div>
            <div class="ds-topbar-right">
                <span class="mu-only mu-clock" aria-hidden="true"><span class="mu-clock__dot"></span><time data-mu-clock translate="no"></time></span>
                <button type="button" class="ds-search-btn" data-cmdk-open aria-haspopup="dialog" aria-label="Search pages, settings, PCs and tickets" title="Quick search">
                    <x-icon name="search" :size="16" />
                    <span>Search</span>
                    <kbd data-cmdk-hint>Ctrl K</kbd>
                </button>
                <button type="button" class="ds-icon-btn ds-search-btn--icon" data-cmdk-open aria-haspopup="dialog" aria-label="Search pages, settings, PCs and tickets">
                    <x-icon name="search" :size="20" />
                </button>
                <a href="{{ route('admin.settings.all') }}" class="ds-icon-btn ds-hide-sm" aria-label="All settings" title="All settings" data-settings-hub-link>
                    <x-icon name="settings" :size="20" />
                </a>
                @if($topbarIsSuperAdmin)
                    <a href="{{ route('admin.security-hardening') }}" class="ds-chip-btn ds-hide-sm" data-tone="{{ $topbarSecurityScore >= 85 ? 'success' : ($topbarSecurityScore >= 65 ? 'warning' : 'danger') }}" title="Open Security hardening">
                        <x-icon name="shield-check" :size="16" />
                        <span>Security score {{ $topbarSecurityScore }}%</span>
                    </a>
                @endif
                <button
                    type="button"
                    class="ds-chip-btn"
                    data-tone="{{ $topbarKillSwitchEnabled ? 'danger' : 'success' }}"
                    title="{{ $topbarKillSwitchModalTitle }}"
                    aria-label="Kill switch: {{ $topbarKillSwitchStatus }}. {{ $topbarKillSwitchActionLabel }}"
                    data-kill-switch-trigger="1"
                    data-kill-switch-enabled="{{ $topbarKillSwitchEnabled ? '0' : '1' }}"
                    data-kill-switch-title="{{ $topbarKillSwitchModalTitle }}"
                    data-kill-switch-description="{{ $topbarKillSwitchModalDescription }}"
                    data-kill-switch-confirm="{{ $topbarKillSwitchConfirmLabel }}"
                    data-kill-switch-phrase="{{ $topbarKillSwitchConfirmPhrase }}"
                >
                    <x-icon name="power" :size="16" />
                    <span class="ds-hide-sm">{{ $topbarKillSwitchStatus }}</span>
                </button>
                <form method="POST" action="{{ route('admin.locale.update') }}" class="topbar-locale-form ds-hide-sm items-center">
                    @csrf
                    <label class="flex items-center gap-2">
                        <span class="sr-only">{{ __('ui.locale.label') }}</span>
                        <x-icon name="globe" :size="16" class="text-slate-500" />
                        <select name="locale" onchange="this.form.submit()" class="ds-select" aria-label="{{ __('ui.locale.label') }}">
                            @foreach($supportedLocales as $localeCode => $localeLabel)
                                <option value="{{ $localeCode }}" @selected($topbarCurrentLocale === $localeCode)>{{ $localeLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                </form>
                <button type="button" class="ds-chip-btn mu-toggle ds-hide-sm" data-ui-toggle aria-pressed="false" title="Switch between the classic and the modern view">
                    <x-icon name="sparkles" :size="16" />
                    <span class="mu-when-classic">Modern view</span><span class="mu-when-modern">Classic view</span>
                </button>
                <x-theme-select
                    id="admin-theme-select"
                    wrapper-class="ds-hide-sm items-center"
                    label-class=""
                    select-class="theme-select-topbar"
                />
                <div class="relative" id="topbar-profile-root">
                    <button type="button" id="topbar-profile-btn" class="ds-icon-btn" style="border-radius:999px;width:2.5rem;height:2.5rem" aria-label="Account menu" aria-haspopup="true">
                        @if($topbarUserAvatar)
                            <img src="{{ asset(ltrim($topbarUserAvatar, '/')) }}" alt="" class="ds-avatar" onerror="this.style.display='none'; this.nextElementSibling.style.display='inline-flex';">
                            <span class="ds-avatar" style="display:none">{{ $topbarInitial }}</span>
                        @else
                            <span class="ds-avatar">{{ $topbarInitial }}</span>
                        @endif
                    </button>
                    <div id="topbar-profile-menu" class="hidden ds-menu">
                        <div class="px-3 py-2" style="border-bottom:1px solid var(--ds-border)">
                            <p class="text-sm font-semibold truncate" translate="no" style="color:var(--ds-text)">{{ $topbarUserName }}</p>
                            <p class="text-xs truncate" style="color:var(--ds-muted)">{{ $topbarUser?->email }}</p>
                        </div>
                        {{-- Modern view only: the Glass slider (0 see-through .. 100 frosted), kept in this browser (dms.cc.frost, read by partials/theme-init). --}}
                        <div class="mu-only mu-glass-pref" data-mu-glass-pref>
                            <label class="mu-glass-pref__row"><span>Glass</span><input type="range" min="0" max="100" step="5" value="0" data-mu-frost /></label>
                            <small class="mu-glass-pref__ends"><span>See-through</span><span>Frosted</span></small>
                        </div>
                        {{-- Below 768px the top bar hides the language, theme and security score: they are reachable here instead. --}}
                        <div class="ds-only-sm space-y-2 px-3 py-2" style="border-bottom:1px solid var(--ds-border)" data-account-compact>
                            <form method="POST" action="{{ route('admin.locale.update') }}">
                                @csrf
                                <label class="flex items-center justify-between gap-3">
                                    <span class="ds-label">{{ __('ui.locale.label') }}</span>
                                    <select name="locale" onchange="this.form.submit()" class="ds-select min-w-[7rem]">
                                        @foreach($supportedLocales as $localeCode => $localeLabel)
                                            <option value="{{ $localeCode }}" @selected($topbarCurrentLocale === $localeCode)>{{ $localeLabel }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            </form>
                            <button type="button" class="ds-chip-btn mu-toggle" data-ui-toggle aria-pressed="false" title="Switch between the classic and the modern view">
                                <x-icon name="sparkles" :size="16" />
                                <span class="mu-when-classic">Modern view</span><span class="mu-when-modern">Classic view</span>
                            </button>
                            <x-theme-select
                                id="account-theme-select"
                                wrapper-class="flex items-center justify-between gap-3"
                                label-class="ds-label"
                                select-class="min-w-[7rem] text-xs"
                            />
                            @if($topbarIsSuperAdmin)
                                <a href="{{ route('admin.security-hardening') }}" class="ds-chip-btn" data-tone="{{ $topbarSecurityScore >= 85 ? 'success' : ($topbarSecurityScore >= 65 ? 'warning' : 'danger') }}" title="Open Security hardening">
                                    <x-icon name="shield-check" :size="16" />
                                    <span>Security score {{ $topbarSecurityScore }}%</span>
                                </a>
                            @endif
                        </div>
                        <div class="p-1">
                            <a href="{{ route('admin.profile') }}"><x-icon name="user" :size="16" />{{ __('ui.menu.profile') }}</a>
                            @if($topbarIsSuperAdmin)
                                <a href="{{ route('admin.settings') }}"><x-icon name="settings" :size="16" />{{ __('ui.menu.settings') }}</a>
                                <a href="{{ route('admin.access') }}"><x-icon name="key-round" :size="16" />{{ __('ui.menu.access_control') }}</a>
                                <a href="{{ route('admin.security-hardening') }}"><x-icon name="shield-check" :size="16" />{{ __('ui.menu.security_hardening') }}</a>
                            @endif
                            <a href="{{ route('admin.docs') }}"><x-icon name="book-open" :size="16" />{{ __('ui.menu.documentation') }}</a>
                            <a href="{{ route('admin.notes') }}"><x-icon name="notebook-pen" :size="16" />{{ __('ui.menu.admin_notes') }}</a>
                            <form method="POST" action="{{ route('admin.logout') }}">
                                @csrf
                                <button type="submit" class="ds-menu-item" style="color:var(--ds-danger-fg)"><x-icon name="log-out" :size="16" />{{ __('ui.menu.logout') }}</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </header>

        <div id="mobile-nav-overlay" class="fixed inset-0 z-40 hidden lg:hidden">
            <button type="button" class="absolute inset-0 bg-slate-900/45" data-mobile-nav-close aria-label="Close menu"></button>
            <aside id="mobile-nav-drawer" class="ds-drawer absolute inset-y-0 left-0 flex h-full w-[86vw] max-w-sm flex-col shadow-2xl" aria-label="Navigation menu">
                <div class="flex items-center justify-between gap-3 px-4 py-3" style="border-bottom:1px solid var(--ds-border)">
                    <div class="min-w-0">
                        <p class="ds-section-title">Navigation</p>
                        <p class="truncate text-base font-semibold" style="color:var(--ds-text)">{{ $brandName }}</p>
                    </div>
                    <button type="button" class="ds-icon-btn" data-mobile-nav-close aria-label="Close menu">
                        <x-icon name="x" :size="20" />
                    </button>
                </div>
                <div id="mobile-nav-scroll" class="flex-1 overflow-y-auto">
                    @include('partials.admin-nav', ['navGroups' => $navGroups])
                </div>
                <div class="px-4 py-4 space-y-3" style="border-top:1px solid var(--ds-border)">
                    <form method="POST" action="{{ route('admin.locale.update') }}">
                        @csrf
                        <label class="flex items-center justify-between gap-3">
                            <span class="ds-label">{{ __('ui.locale.label') }}</span>
                            <select name="locale" onchange="this.form.submit()" class="ds-select min-w-[7rem]">
                                @foreach($supportedLocales as $localeCode => $localeLabel)
                                    <option value="{{ $localeCode }}" @selected($topbarCurrentLocale === $localeCode)>{{ $localeLabel }}</option>
                                @endforeach
                            </select>
                        </label>
                    </form>
                    <button type="button" class="ds-chip-btn mu-toggle" data-ui-toggle aria-pressed="false" title="Switch between the classic and the modern view">
                        <x-icon name="sparkles" :size="16" />
                        <span class="mu-when-classic">Modern view</span><span class="mu-when-modern">Classic view</span>
                    </button>
                    <x-theme-select
                        id="mobile-theme-select"
                        wrapper-class="flex items-center justify-between gap-3"
                        label-class="ds-label"
                        select-class="min-w-[7rem] text-xs"
                    />
                    <a href="{{ route('admin.profile') }}" class="ds-btn ds-btn--secondary" style="width:100%;justify-content:space-between">
                        <span>{{ __('ui.menu.open_profile') }}</span>
                        <span class="text-xs" translate="no" style="color:var(--ds-muted)">{{ $topbarUserName }}</span>
                    </a>
                </div>
            </aside>
        </div>

        <div class="mu-only mu-titlebar">
            <span class="mu-titlebar__title"><span class="mu-appicon"><x-icon :name="$muAppIcon" :size="14" /></span><strong class="mu-titlebar__appname">{{ $muAppName }}</strong><span{!! $muCrumb && ((! empty($titleIsData) && ! empty($muCrumb['fallback'])) || ! empty($muCrumb['data'])) ? ' translate="no"' : '' !!}>{{ $muCrumb['label'] ?? $pageTitle ?? $brandName }}</span></span>
            <span class="mu-titlebar__tools">
                <button type="button" data-mu-zoom="-1" title="Smaller text" aria-label="Smaller text"><span translate="no" aria-hidden="true">A&minus;</span></button>
                <button type="button" data-mu-zoom="1" title="Larger text" aria-label="Larger text"><span translate="no" aria-hidden="true">A+</span></button>
                <button type="button" data-mu-wide aria-pressed="false" title="Full width window" aria-label="Full width window"><x-icon name="app-window" :size="15" /></button>
            </span>
        </div>
        <div class="ds-page" id="main-content" tabindex="-1">
            {{-- Not a modal and not floating: a banner in the page flow under the header, so it never covers a field or a button. Closing it keeps it closed for the browser session. --}}
            <div id="runtime-alert-popup" role="status" class="@if(! $showRuntimePopup) hidden @endif mb-4 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h4 class="text-sm font-semibold text-amber-900">Required services are not running</h4>
                        <div id="runtime-alert-agent-card" class="@if(! $agentBackendConfigured || $agentBackendRunning) hidden @endif mt-1">
                            <p class="text-sm text-slate-800">Agent backend server is not running</p>
                            <p class="mt-1 text-xs text-slate-600">DMS cannot reach it. Policy/install actions that depend on it may fail.</p>
                            <details class="mt-2 text-xs text-slate-600">
                                <summary class="cursor-pointer">Technical details</summary>
                                <p id="global-agent-backend-meta" class="mt-1 break-words text-[11px] text-slate-500"><span>Address</span>: <code translate="no" id="global-agent-backend-addr" class="font-mono">{{ $agentBackendHost }}:{{ $agentBackendPort }}</code><span id="global-agent-backend-error-wrap" class="@unless($agentBackendError) hidden @endunless"> · <span>Error reported by the system</span>: <code translate="no" id="global-agent-backend-error" class="font-mono">{{ $agentBackendError }}</code></span></p>
                                <p class="mt-2 text-xs text-slate-600">The server restarts it by itself. If this stays, check it on the server: <span translate="no" class="font-mono">sudo dmsctl logs agent-backend</span></p>
                                <p class="mt-2 text-[11px] text-slate-600">This check refreshes automatically every 10 seconds. Closing this notice hides it in this browser tab until the service has recovered and stops again.</p>
                            </details>
                            @if(! request()->routeIs('admin.agent') && $navContext->allows(['route' => 'admin.agent']))
                            <div class="mt-2 flex flex-wrap gap-2">
                                <a href="{{ route('admin.agent') }}" class="rounded border border-slate-300 bg-white px-3 py-1.5 text-xs text-slate-700">Open agent delivery</a>
                            </div>
                            @endif
                        </div>
                    </div>
                    <button type="button" id="runtime-alert-close" class="shrink-0 rounded-md border border-amber-300 bg-white px-2.5 py-1 text-xs font-medium text-amber-800">Close</button>
                </div>
            </div>

            {{-- Not repeated when the page shows the same message itself (several pages did, so it appeared twice). --}}
            {{-- A message the page also shows under its field (data-field-error) still appears in this summary. --}}
            @php $slotHtml = (string) $slot; $slotSummaryHtml = preg_replace('/<(p|span)\b[^>]*data-field-error[^>]*>.*?<\/\1>/s', '', $slotHtml) ?? $slotHtml; @endphp
            @if(session('status') && ! str_contains($slotHtml, e((string) session('status'))))
                <x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>
            @endif
            @php $missingErrors = array_values(array_filter(array_unique($errors->all()), fn ($m) => ! str_contains($slotSummaryHtml, e((string) $m)))); @endphp
            @if($missingErrors !== [])
                <x-ui.alert tone="warning">@foreach($missingErrors as $errorMessage)<span class="block">{{ $errorMessage }}</span>@endforeach</x-ui.alert>
            @endif

            @php $gettingStartedReturn = session(\App\Http\Controllers\Web\GettingStartedController::RETURN_KEY); @endphp
            @if (is_array($gettingStartedReturn) && ! request()->routeIs('admin.getting-started') && isset($gettingStartedReturn['path']) && trim((string) parse_url(request()->url(), PHP_URL_PATH), '/') === $gettingStartedReturn['path'])
                <div class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-sky-200 bg-sky-50 px-4 py-2 text-sm text-sky-950" data-getting-started-return="{{ $gettingStartedReturn['key'] ?? '' }}">
                    <p><span class="font-semibold">Getting started:</span> <span>{{ $gettingStartedReturn['title'] ?? '' }}</span></p>
                    <div class="flex items-center gap-2">
                        <a href="{{ route('admin.getting-started') }}" class="ds-btn ds-btn--secondary ds-btn--sm"><x-icon name="list-checks" :size="16" /><span>Back to Getting started</span></a>
                        <form method="POST" action="{{ route('admin.getting-started.leave') }}">@csrf<button type="submit" class="ds-btn ds-btn--ghost ds-btn--sm">Close</button></form>
                    </div>
                </div>
            @endif

            {{ $slot }}
        </div>
    </main>
    </div>
<div id="kill-switch-modal" class="modal-backdrop hidden fixed inset-0 z-[115] px-4">
    <div class="flex min-h-full items-center justify-center">
        <div class="w-full max-w-lg rounded-2xl border border-rose-200 bg-white">
            <div class="border-b border-slate-200 px-5 py-4">
                <h3 id="kill-switch-modal-title" class="text-base font-semibold text-slate-900">Engage Emergency Kill Switch</h3>
                <p class="mt-1 text-xs text-slate-600">This action requires admin password confirmation.</p>
            </div>
            <form id="kill-switch-modal-form" method="POST" action="{{ route('admin.ops.kill-switch') }}">
                @csrf
                <div class="space-y-3 px-5 py-4">
                    <div class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2">
                        <p class="text-[11px] uppercase tracking-wide text-slate-500">Current Dispatch State</p>
                        <p id="kill-switch-modal-state" class="mt-1 text-sm font-semibold text-slate-900">Live</p>
                    </div>
                    <div id="kill-switch-modal-warning" class="brand-modal-note rounded-lg px-3 py-2 text-xs">
                        Pause all new command dispatch from the control plane until you explicitly resume it.
                    </div>
                    <div class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-600">
                        <p class="font-semibold text-slate-700">Impact</p>
                        <ul id="kill-switch-impact-engage" class="mt-1 list-disc space-y-1 pl-4">
                            <li>New command dispatch is blocked immediately.</li>
                            <li>Existing in-flight runs are not retroactively canceled.</li>
                            <li>Dispatch can only be restored by explicit admin action.</li>
                        </ul>
                        {{-- Restoring showed the engage list ("dispatch is blocked immediately"). --}}
                        <ul id="kill-switch-impact-restore" class="mt-1 hidden list-disc space-y-1 pl-4">
                            <li>Queued commands are handed to the devices again at their next check-in.</li>
                            <li>Jobs that expired or were canceled in the meantime do not come back.</li>
                        </ul>
                    </div>
                    <input type="hidden" name="enabled" id="kill-switch-enabled" value="">
                    <div>
                        <label for="kill-switch-phrase" class="mb-1 block text-xs font-medium text-slate-600">Type confirmation phrase:</label>
                        <input id="kill-switch-phrase" name="confirmation_phrase" type="text" class="brand-modal-input w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 uppercase tracking-wide" autocomplete="off" />
                        <p class="mt-1 text-[11px] text-slate-500">Required phrase: <span id="kill-switch-phrase-target" class="font-mono font-semibold text-slate-700">PAUSE DISPATCH</span></p>
                    </div>
                    <div>
                        <label for="kill-switch-password" class="mb-1 block text-xs font-medium text-slate-600">Enter your admin password to confirm:</label>
                        <input id="kill-switch-password" name="admin_password" type="password" class="brand-modal-input w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900" autocomplete="current-password" />
                    </div>
                    <p id="kill-switch-modal-error" class="brand-modal-note hidden rounded-lg px-3 py-2 text-xs">Password is required.</p>
                </div>
                <div class="flex items-center justify-end gap-2 border-t border-slate-200 px-5 py-4">
                    <button id="kill-switch-cancel" type="button" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs text-slate-700">Cancel</button>
                    <button id="kill-switch-confirm" type="submit" class="brand-modal-action rounded-lg px-3 py-2 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60" disabled>Pause Dispatch</button>
                </div>
            </form>
        </div>
    </div>
</div>
<div id="confirm-modal" class="modal-backdrop fixed inset-0 z-[100] hidden items-center justify-center p-4">
    <div class="w-full max-w-md rounded-2xl border border-slate-200 bg-white shadow-2xl">
        <div class="border-b border-slate-200 px-5 py-4">
            <h3 class="text-lg font-semibold text-slate-900">Please confirm</h3>
        </div>
        <div class="px-5 py-4">
            <p id="confirm-modal-message" class="text-sm text-slate-700"></p>
        </div>
        <div class="flex items-center justify-end gap-2 border-t border-slate-200 px-5 py-4">
            <button id="confirm-modal-cancel" type="button" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm text-slate-700">Cancel</button>
            <button id="confirm-modal-ok" type="button" class="rounded-lg bg-rose-600 px-4 py-2 text-sm text-white">Confirm</button>
        </div>
    </div>
</div>
<script>
    (function () {
        window.syncAdminModalState = function () {
            const modalIds = ['kill-switch-modal', 'confirm-modal'];
            const hasOpenModal = modalIds.some(function (id) {
                const el = document.getElementById(id);
                return !!el && !el.classList.contains('hidden');
            });

            document.body.classList.toggle('ui-modal-open', hasOpenModal);
        };

        window.syncAdminModalState();
    })();
</script>
<script>
    (function () {
        const popup = document.getElementById('runtime-alert-popup');
        const closeBtn = document.getElementById('runtime-alert-close');
        const agentCard = document.getElementById('runtime-alert-agent-card');
        const agentMeta = document.getElementById('global-agent-backend-meta');
        const agentStatusLine = document.getElementById('agent-backend-status-line');
        const agentEndpointLine = document.getElementById('agent-backend-endpoint-line');
        const backendStatusUrl = @json(route('admin.agent.backend.status'));

        // Closing the notice keeps it closed for this browser session (it covered the buttons on every page load); it comes back
        // only after the service was running again and stopped.
        const dismissKey = 'dms.runtimeAlertDismissed';
        let popupDismissed = false;
        try { popupDismissed = window.sessionStorage.getItem(dismissKey) === '1'; } catch (e) { popupDismissed = false; }

        function syncPopupVisibility() {
            if (!popup) return;
            const hasAlert = !!(agentCard && !agentCard.classList.contains('hidden'));
            popup.classList.toggle('hidden', !hasAlert || popupDismissed);
            if (!hasAlert) {
                popupDismissed = false;
                try { window.sessionStorage.removeItem(dismissKey); } catch (e) { /* storage unavailable */ }
            }
            window.syncAdminModalState?.();
        }

        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                popupDismissed = true;
                try { window.sessionStorage.setItem(dismissKey, '1'); } catch (e) { /* storage unavailable */ }
                popup?.classList.add('hidden');
                window.syncAdminModalState?.();
            });
        }

        // The agent page renders one translated badge per state; the poll only switches which one is visible.
        function showBackendState(state) {
            agentStatusLine?.querySelectorAll('[data-backend-state]').forEach(function (el) {
                el.classList.toggle('hidden', el.dataset.backendState !== state);
            });
        }

        async function pollAgentStatus() {
            try {
                const res = await fetch(backendStatusUrl, {
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    }
                });
                if (res.status === 401 || res.status === 419) {
                    return;
                }
                if (!res.ok) return;
                const data = await res.json();
                const configured = data.configured !== false;
                if (!configured) {
                    if (agentEndpointLine) agentEndpointLine.textContent = `${data.host}:${data.port}`;
                    showBackendState('not_configured');
                    if (agentCard) {
                        agentCard.classList.add('hidden');
                    }
                    syncPopupVisibility();
                    return;
                }

                const running = !!data.running;
                const metaAddr = document.getElementById('global-agent-backend-addr');
                const metaErr = document.getElementById('global-agent-backend-error');
                if (metaAddr) metaAddr.textContent = `${data.host}:${data.port}`;
                if (metaErr) metaErr.textContent = data.error || '';
                document.getElementById('global-agent-backend-error-wrap')?.classList.toggle('hidden', !data.error);
                if (agentEndpointLine) agentEndpointLine.textContent = `${data.host}:${data.port}`;
                showBackendState(running ? 'running' : 'not_running');

                if (agentCard) {
                    agentCard.classList.toggle('hidden', running);
                }

                syncPopupVisibility();
            } catch (e) {
                // Ignore transient polling failures.
            }
        }

        syncPopupVisibility();
        pollAgentStatus();
        const pollTimer = setInterval(pollAgentStatus, 10000);
        // A submitted form replaces the page. Polls sent while a long request runs (the agent build takes minutes) queued up on
        // a one-worker server and used up the result message before the page could show it.
        window.addEventListener('submit', function (e) {
            if (!e.defaultPrevented) clearInterval(pollTimer);
        });
    })();
</script>
<script>
    (function () {
        const openBtn = document.getElementById('mobile-nav-open');
        const overlay = document.getElementById('mobile-nav-overlay');
        if (!openBtn || !overlay) return;

        const closeBtns = Array.from(overlay.querySelectorAll('[data-mobile-nav-close]'));
        const navLinks = Array.from(overlay.querySelectorAll('nav a'));
        const scrollPanel = document.getElementById('mobile-nav-scroll');
        const desktopMq = window.matchMedia('(min-width: 1024px)');

        function setMobileNav(open) {
            overlay.classList.toggle('hidden', !open);
            document.body.style.overflow = open ? 'hidden' : '';
            openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (open && scrollPanel) {
                scrollPanel.scrollTop = 0;
            }
        }

        openBtn.addEventListener('click', function () {
            setMobileNav(true);
        });

        closeBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                setMobileNav(false);
            });
        });

        navLinks.forEach(function (link) {
            link.addEventListener('click', function () {
                setMobileNav(false);
            });
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                setMobileNav(false);
            }
        });

        if (typeof desktopMq.addEventListener === 'function') {
            desktopMq.addEventListener('change', function (event) {
                if (event.matches) {
                    setMobileNav(false);
                }
            });
        } else if (typeof desktopMq.addListener === 'function') {
            desktopMq.addListener(function (event) {
                if (event.matches) {
                    setMobileNav(false);
                }
            });
        }
    })();
</script>
<script>
    (function () {
        const root = document.getElementById('topbar-profile-root');
        const btn = document.getElementById('topbar-profile-btn');
        const menu = document.getElementById('topbar-profile-menu');
        if (!root || !btn || !menu) return;

        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            menu.classList.toggle('hidden');
        });

        document.addEventListener('click', function (e) {
            if (!root.contains(e.target)) {
                menu.classList.add('hidden');
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                menu.classList.add('hidden');
            }
        });
    })();
</script>
<script>
    (function () {
        const triggers = Array.from(document.querySelectorAll('[data-kill-switch-trigger]'));
        const modal = document.getElementById('kill-switch-modal');
        const titleNode = document.getElementById('kill-switch-modal-title');
        const stateNode = document.getElementById('kill-switch-modal-state');
        const warningNode = document.getElementById('kill-switch-modal-warning');
        const enabledField = document.getElementById('kill-switch-enabled');
        const phraseTarget = document.getElementById('kill-switch-phrase-target');
        const phraseInput = document.getElementById('kill-switch-phrase');
        const passwordInput = document.getElementById('kill-switch-password');
        const errorNode = document.getElementById('kill-switch-modal-error');
        const cancelBtn = document.getElementById('kill-switch-cancel');
        const confirmBtn = document.getElementById('kill-switch-confirm');
        const form = document.getElementById('kill-switch-modal-form');
        const initialEnabled = @json(old('enabled'));
        const initialError = @json($errors->first('kill_switch'));

        if (!modal || !titleNode || !stateNode || !warningNode || !enabledField || !phraseTarget || !phraseInput || !passwordInput || !errorNode || !cancelBtn || !confirmBtn || !form || triggers.length === 0) {
            return;
        }

        let expectedPhrase = 'PAUSE DISPATCH';

        function normalizePhrase(value) {
            return String(value || '').trim().toUpperCase();
        }

        function syncSubmitAvailability() {
            const validPhrase = normalizePhrase(phraseInput.value) === normalizePhrase(expectedPhrase);
            const hasPassword = passwordInput.value.trim() !== '';
            confirmBtn.disabled = !(validPhrase && hasPassword);
        }

        function closeModal() {
            modal.classList.add('hidden');
            enabledField.value = '';
            phraseInput.value = '';
            passwordInput.value = '';
            errorNode.textContent = 'Password is required.';
            errorNode.classList.add('hidden');
            confirmBtn.disabled = true;
            window.syncAdminModalState?.();
        }

        function openModal(options) {
            const enableSwitch = !!options.enableSwitch;
            expectedPhrase = options.requiredPhrase || (enableSwitch ? 'PAUSE DISPATCH' : 'RESTORE DISPATCH');
            titleNode.textContent = options.title || (enableSwitch ? 'Engage Emergency Kill Switch' : 'Restore Command Dispatch');
            stateNode.textContent = enableSwitch ? 'Live (new dispatch allowed)' : 'Halted (new dispatch blocked)';
            warningNode.textContent = options.description || (enableSwitch
                ? 'Immediately stop all new command dispatch from the control plane until an administrator explicitly restores it.'
                : 'Release the kill switch and allow new command dispatch to continue from the control plane.');
            warningNode.className = enableSwitch
                ? 'brand-modal-note rounded-lg px-3 py-2 text-xs'
                : 'brand-modal-note-safe rounded-lg px-3 py-2 text-xs';
            document.getElementById('kill-switch-impact-engage')?.classList.toggle('hidden', !enableSwitch);
            document.getElementById('kill-switch-impact-restore')?.classList.toggle('hidden', enableSwitch);
            phraseTarget.textContent = expectedPhrase;
            phraseInput.placeholder = expectedPhrase;
            enabledField.value = enableSwitch ? '1' : '0';
            confirmBtn.textContent = options.confirmLabel || (enableSwitch ? 'Engage Kill Switch' : 'Restore Dispatch');
            confirmBtn.className = enableSwitch
                ? 'brand-modal-action rounded-lg px-3 py-2 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60'
                : 'brand-modal-action-safe rounded-lg px-3 py-2 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-60';
            phraseInput.value = '';
            errorNode.classList.add('hidden');
            modal.classList.remove('hidden');
            confirmBtn.disabled = true;
            phraseInput.focus();
            window.syncAdminModalState?.();
        }

        triggers.forEach(function (trigger) {
            trigger.addEventListener('click', function () {
                openModal({
                    enableSwitch: trigger.dataset.killSwitchEnabled === '1',
                    title: trigger.dataset.killSwitchTitle || '',
                    description: trigger.dataset.killSwitchDescription || '',
                    confirmLabel: trigger.dataset.killSwitchConfirm || '',
                    requiredPhrase: trigger.dataset.killSwitchPhrase || '',
                });
            });
        });

        cancelBtn.addEventListener('click', closeModal);
        modal.addEventListener('click', function (event) {
            if (event.target === modal) {
                closeModal();
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.classList.contains('hidden')) {
                closeModal();
            }
        });
        phraseInput.addEventListener('input', syncSubmitAvailability);
        passwordInput.addEventListener('input', syncSubmitAvailability);
        form.addEventListener('submit', function (event) {
            const hasPassword = passwordInput.value.trim() !== '';
            const phraseMatches = normalizePhrase(phraseInput.value) === normalizePhrase(expectedPhrase);
            if (hasPassword && phraseMatches) {
                return;
            }
            event.preventDefault();
            if (!phraseMatches) {
                errorNode.textContent = `Type "${expectedPhrase}" to confirm this action.`;
            } else {
                errorNode.textContent = 'Password is required.';
            }
            errorNode.classList.remove('hidden');
            if (!phraseMatches) {
                phraseInput.focus();
            } else {
                passwordInput.focus();
            }
            syncSubmitAvailability();
        });

        if (initialError) {
            openModal({
                enableSwitch: String(initialEnabled) === '1',
                title: String(initialEnabled) === '1' ? 'Engage Emergency Kill Switch' : 'Restore Command Dispatch',
                description: String(initialEnabled) === '1'
                    ? 'Immediately stop all new command dispatch from the control plane until an administrator explicitly restores it.'
                    : 'Release the kill switch and allow new command dispatch to continue from the control plane.',
                confirmLabel: String(initialEnabled) === '1' ? 'Engage Kill Switch' : 'Restore Dispatch',
                requiredPhrase: String(initialEnabled) === '1' ? 'PAUSE DISPATCH' : 'RESTORE DISPATCH',
            });
            errorNode.textContent = initialError;
            errorNode.classList.remove('hidden');
            syncSubmitAvailability();
        }
    })();
</script>
<script>
    (function () {
        const modal = document.getElementById('confirm-modal');
        const msg = document.getElementById('confirm-modal-message');
        const okBtn = document.getElementById('confirm-modal-ok');
        const cancelBtn = document.getElementById('confirm-modal-cancel');
        if (!modal || !msg || !okBtn || !cancelBtn) return;

        let pendingForm = null;

        function extractConfirmMessage(form) {
            if (form.dataset.confirmMessage && form.dataset.confirmMessage.trim() !== '') {
                // The window below asks instead of the browser; an inline confirm() kept for no-script use would ask twice.
                if (/confirm\(/.test(form.getAttribute('onsubmit') || '')) form.removeAttribute('onsubmit');
                return form.dataset.confirmMessage;
            }
            const inline = form.getAttribute('onsubmit') || '';
            const match = inline.match(/confirm\((['"])([\s\S]*?)\1\)/);
            if (!match || !match[2]) {
                return '';
            }
            const text = match[2];
            form.dataset.confirmMessage = text;
            form.removeAttribute('onsubmit');
            return text;
        }

        function closeModal() {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            pendingForm = null;
            window.syncAdminModalState?.();
        }

        function openModal(message, form) {
            msg.textContent = message || 'Are you sure?';
            pendingForm = form;
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            okBtn.focus();
            window.syncAdminModalState?.();
        }

        cancelBtn.addEventListener('click', closeModal);
        modal.addEventListener('click', function (e) {
            if (e.target === modal) {
                closeModal();
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !modal.classList.contains('hidden')) {
                closeModal();
            }
        });
        okBtn.addEventListener('click', function () {
            if (!pendingForm) return;
            pendingForm.dataset.confirmBypass = '1';
            const form = pendingForm;
            closeModal();
            form.submit();
        });

        document.addEventListener('submit', function (e) {
            const form = e.target;
            if (!(form instanceof HTMLFormElement)) {
                return;
            }
            if (form.dataset.confirmBypass === '1') {
                form.dataset.confirmBypass = '0';
                return;
            }

            const message = extractConfirmMessage(form);
            if (!message) {
                return;
            }

            e.preventDefault();
            openModal(message, form);
        }, true);
    })();
</script>
<script>
    (function () {
        // Remember which sidebar groups the user opened (the group holding the current page is always open).
        var key = 'dms-nav-open';
        var open = [];
        try { open = JSON.parse(window.localStorage.getItem(key) || '[]'); if (!Array.isArray(open)) open = []; } catch (e) { open = []; }
        document.querySelectorAll('details[data-nav-group]').forEach(function (d) {
            if (open.indexOf(d.dataset.navGroup) !== -1) { d.open = true; }
            d.addEventListener('toggle', function () {
                var name = d.dataset.navGroup;
                var next = open.filter(function (n) { return n !== name; });
                if (d.open) { next.push(name); }
                open = next;
                // keep the desktop and mobile copies in step
                document.querySelectorAll('details[data-nav-group="' + name + '"]').forEach(function (o) { if (o.open !== d.open) { o.open = d.open; } });
                try { window.localStorage.setItem(key, JSON.stringify(open)); } catch (e) { /* storage unavailable: fine */ }
            });
        });
    })();
</script>
<script>
    (function () {
        // Classic view / Modern view (partials/theme-init applies it; partials/modern-ui draws it). The page itself is the same.
        var home = @json(route('admin.dashboard'));
        function paint() {
            var modern = document.documentElement.dataset.ui === 'modern';
            document.querySelectorAll('[data-ui-toggle]').forEach(function (b) { b.setAttribute('aria-pressed', modern ? 'true' : 'false'); });
            document.querySelectorAll('[data-mu-home-link]').forEach(function (a) { a.href = modern ? home : a.dataset.classicHref; });
        }
        document.addEventListener('click', function (e) {
            var button = e.target.closest ? e.target.closest('[data-ui-toggle]') : null;
            if (!button || typeof window.dmsApplyUi !== 'function') return;
            e.preventDefault();
            var next = document.documentElement.dataset.ui === 'modern' ? 'classic' : 'modern';
            try { window.localStorage.setItem('dms-ui', next); } catch (err) { /* storage unavailable: this page only */ }
            var run = function () { window.dmsApplyUi(next); paint(); document.dispatchEvent(new CustomEvent('dms:ui-changed', { detail: { ui: next } })); };
            var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            if (document.startViewTransition && !calm) { document.startViewTransition(run); } else { run(); }
        });
        paint();
        // Modern view Glass slider in the account menu: 0 see-through .. 100 frosted, kept in this browser (partials/theme-init applies it).
        document.querySelectorAll('[data-mu-frost]').forEach(function (input) {
            var saved = 0;
            try { saved = parseInt(window.localStorage.getItem('dms.cc.frost') || '0', 10); } catch (err) { /* storage unavailable */ }
            input.value = String(saved >= 0 && saved <= 100 ? saved : 0);
            input.addEventListener('input', function () {
                document.documentElement.style.setProperty('--mu-frost', String(input.value / 100));
                try { window.localStorage.setItem('dms.cc.frost', input.value); } catch (err) { /* this page only */ }
            });
        });
        // Modern view window controls: text size (85% to 125%) and full width, kept in this browser.
        document.addEventListener('click', function (e) {
            var zoom = e.target.closest ? e.target.closest('[data-mu-zoom]') : null;
            var wide = e.target.closest ? e.target.closest('[data-mu-wide]') : null;
            if (!zoom && !wide) return;
            var root = document.documentElement;
            if (zoom) {
                var now = parseFloat(getComputedStyle(root).getPropertyValue('--mu-zoom')) || 1;
                var next = Math.min(1.25, Math.max(0.85, Math.round((now + 0.05 * parseInt(zoom.dataset.muZoom, 10)) * 100) / 100));
                root.style.setProperty('--mu-zoom', String(next));
                try { window.localStorage.setItem('dms.mu.zoom', String(next)); } catch (err) { /* this page only */ }
            } else {
                var on = root.dataset.muWide !== '1';
                if (on) root.dataset.muWide = '1'; else delete root.dataset.muWide;
                try { window.localStorage.setItem('dms.mu.wide', on ? '1' : '0'); } catch (err) { /* this page only */ }
                wide.setAttribute('aria-pressed', on ? 'true' : 'false');
            }
        });
        document.querySelectorAll('[data-mu-wide]').forEach(function (b) { b.setAttribute('aria-pressed', document.documentElement.dataset.muWide === '1' ? 'true' : 'false'); });
        // Modern view: every page is an app in its window. The page's own section menu (its link tabs) moves into a sidebar
        // inside the window, like an app's sidebar. Only links are moved (never in-page tab panels), the elements themselves
        // move so their behavior is unchanged, and the classic view puts them back where they were.
        var appMoved = null;
        function appSidebar() {
            var root = document.documentElement;
            var wantApp = root.dataset.ui === 'modern' && window.matchMedia('(min-width: 1180px)').matches;
            var pageEl = document.getElementById('main-content');
            if (!pageEl) return;
            if (!wantApp) {
                if (appMoved) {
                    appMoved.parent.insertBefore(appMoved.node, appMoved.next);
                    var body = document.querySelector('.mu-appbody');
                    if (body) { body.parentNode.insertBefore(pageEl, body); body.remove(); }
                    appMoved = null;
                }
                return;
            }
            if (appMoved) return;
            var bar = null;
            pageEl.querySelectorAll('.ds-tabs').forEach(function (candidate) {
                if (bar || candidate.getAttribute('role') === 'tablist') return;
                if (candidate.closest('.ds-card, .ds-hero, [role="dialog"], dialog, .fixed, details')) return;
                var links = candidate.querySelectorAll('a[href]');
                if (links.length < 2 || candidate.querySelectorAll('button').length) return;
                for (var i = 0; i < links.length; i++) { if ((links[i].getAttribute('href') || '').charAt(0) === '#') return; }
                bar = candidate;
            });
            if (!bar) return;
            var node = bar.parentNode && bar.parentNode.classList.contains('ds-module-menu') ? bar.parentNode : bar;
            // A section menu that only repeats the app's menu card (modern-ui/group-menu) is hidden instead of moved.
            var card = document.querySelector('.mu-groupmenu');
            if (card) {
                var inCard = {};
                card.querySelectorAll('a[href]').forEach(function (a) { inCard[a.pathname] = true; });
                var repeats = Array.prototype.every.call(bar.querySelectorAll('a[href]'), function (a) { return inCard[a.pathname] === true; });
                if (repeats) { node.classList.add('mu-same-as-card'); return; }
                // A page whose own Modern layout already links every page of the section menu (its own segmented
                // tabs or menu) needs no second copy, neither in the card nor beside the page.
                var ownLinks = {};
                pageEl.querySelectorAll('.mu-only a[href]').forEach(function (a) { if (!bar.contains(a)) ownLinks[a.pathname] = true; });
                var ownMenu = Array.prototype.every.call(bar.querySelectorAll('a[href]'), function (a) { return ownLinks[a.pathname] === true || inCard[a.pathname] === true; });
                if (ownMenu) { node.classList.add('mu-same-as-card'); return; }
                // Software and updates: the card is the only menu. Pages of the section menu that the card does not list yet
                // (for example Policy catalog) are added to the card, so the page has one menu, not two.
                if (document.body.getAttribute('data-mu-app') === 'software') {
                    var list = card.querySelector('.mu-groupmenu__list');
                    if (list) {
                        bar.querySelectorAll('a[href]').forEach(function (a) {
                            if (inCard[a.pathname]) return;
                            inCard[a.pathname] = true;
                            var li = document.createElement('li');
                            li.style.setProperty('--i', String(list.children.length));
                            var item = document.createElement('a');
                            var active = a.classList.contains('is-active') || a.getAttribute('aria-current') === 'page';
                            if (active) {
                                // This page itself is the more exact match: it takes over from a broader row the card
                                // marked, so exactly one row is selected (two would both get the shared transition
                                // name, and the browser drops the page animation with "duplicate view-transition-name").
                                list.querySelectorAll('a.mu-groupmenu__item.is-active').forEach(function (o) { o.classList.remove('is-active'); o.removeAttribute('aria-current'); });
                            }
                            item.className = 'mu-groupmenu__item' + (active ? ' is-active' : '');
                            item.href = a.href;
                            if (active) item.setAttribute('aria-current', 'page');
                            var icon = a.querySelector('svg');
                            if (icon) {
                                item.appendChild(icon.cloneNode(true));
                            } else {
                                // A section tab without its own icon still needs one: in the "icons only" menu mode
                                // the label is hidden, and an icon-less row would be blank.
                                var svgNs = 'http://www.w3.org/2000/svg';
                                var fallback = document.createElementNS(svgNs, 'svg');
                                fallback.setAttribute('viewBox', '0 0 24 24');
                                fallback.setAttribute('width', '17');
                                fallback.setAttribute('height', '17');
                                fallback.setAttribute('fill', 'none');
                                fallback.setAttribute('stroke', 'currentColor');
                                fallback.setAttribute('stroke-width', '2');
                                fallback.setAttribute('aria-hidden', 'true');
                                fallback.setAttribute('focusable', 'false');
                                fallback.setAttribute('class', 'ds-icon');
                                [['8', ''], ['3', 'currentColor']].forEach(function (ring) {
                                    var circle = document.createElementNS(svgNs, 'circle');
                                    circle.setAttribute('cx', '12');
                                    circle.setAttribute('cy', '12');
                                    circle.setAttribute('r', ring[0]);
                                    if (ring[1]) circle.setAttribute('fill', ring[1]);
                                    fallback.appendChild(circle);
                                });
                                item.appendChild(fallback);
                            }
                            item.title = (a.textContent || '').replace(/\s+/g, ' ').trim();
                            var label = document.createElement('span');
                            label.className = 'mu-groupmenu__label';
                            label.textContent = (a.textContent || '').replace(/\s+/g, ' ').trim();
                            item.appendChild(label);
                            li.appendChild(item);
                            list.appendChild(li);
                        });
                        node.classList.add('mu-same-as-card');
                        return;
                    }
                }
            }
            appMoved = { node: node, parent: node.parentNode, next: node.nextSibling };
            var appBody = document.createElement('div');
            appBody.className = 'mu-appbody';
            var side = document.createElement('aside');
            side.className = 'mu-appnav';
            var crumbs = document.querySelectorAll('[data-breadcrumb] li');
            var section = crumbs.length > 2 ? crumbs[1] : null;
            if (section) {
                var head = document.createElement('p');
                head.className = 'mu-appnav__title';
                head.textContent = section.textContent.trim();
                side.appendChild(head);
            }
            pageEl.parentNode.insertBefore(appBody, pageEl);
            appBody.appendChild(side);
            appBody.appendChild(pageEl);
            side.appendChild(node);
            // A view-transition name must be unique on the page: when a menu marks more than one item active, only the first animates.
            side.querySelectorAll('.ds-tab.is-active').forEach(function (tab, i) { if (i > 0) { tab.style.viewTransitionName = 'none'; } });
        }
        appSidebar();
        document.addEventListener('dms:ui-changed', appSidebar);
        // Browsers without speculation rules: fetch a menu page when the pointer rests on its link (the same safe set as
        // partials/theme-init: dock, app sidebar, tabs and breadcrumb links to dashboard pages; never downloads or exports).
        var prefetched = {};
        document.addEventListener('pointerover', function (e) {
            if (document.documentElement.dataset.ui !== 'modern' || document.getElementById('mu-prefetch')) return;
            var link = e.target.closest ? e.target.closest('.ds-sidebar a[href], .mu-appnav a[href], .ds-tabs a[href], .ds-crumb a[href]') : null;
            if (!link || link.target || link.hasAttribute('download') || link.origin !== location.origin) return;
            var path = link.pathname;
            if (prefetched[path] || path === location.pathname || path.indexOf('/admin/') !== 0 || /download|export|logout|getting-started\/go|\/sso\/|\.[a-z0-9]+$/i.test(path)) return;
            clearTimeout(link.muPrefetchTimer);
            link.muPrefetchTimer = setTimeout(function () {
                prefetched[path] = true;
                var hint = document.createElement('link');
                hint.rel = 'prefetch';
                hint.href = link.href;
                document.head.appendChild(hint);
            }, 90);
        });
        document.addEventListener('pointerout', function (e) {
            var link = e.target.closest ? e.target.closest('a[href]') : null;
            if (link && link.muPrefetchTimer) clearTimeout(link.muPrefetchTimer);
        });
        window.addEventListener('resize', function () { clearTimeout(appSidebar.t); appSidebar.t = setTimeout(appSidebar, 150); });
        // Modern view clock in the top bar (the Command Center's), in the page language.
        var clock = document.querySelector('[data-mu-clock]');
        if (clock) {
            var fmt = null;
            try { fmt = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { weekday: 'short', hour: '2-digit', minute: '2-digit' }); } catch (err) { fmt = null; }
            var tick = function () { if (document.documentElement.dataset.ui === 'modern' && fmt) clock.textContent = fmt.format(new Date()); };
            tick();
            setInterval(tick, 15000);
            document.addEventListener('dms:ui-changed', tick);
        }
    })();
</script>
@php($deniedRoutes = \App\Support\Navigation\DeniedRoutes::forContext($navContext))
@if ($deniedRoutes !== [])
{{-- Limited roles: buttons, links and forms that lead to an address this user may not use are hidden or disabled, so the page
     never offers an action that only ends in "Access denied". The server refuses those requests anyway (App\Support\Navigation\DeniedRoutes). --}}
<span hidden data-perm-readonly-note>{{ \App\Support\Admin\UiText::t('Your role cannot change this.') }}</span>
<script data-perm-guard>
    (function () {
        var rows = @json($deniedRoutes).map(function (r) { return [r[0].split('|'), new RegExp(r[1]), r[2]]; });
        var base = @json(rtrim((string) parse_url(url('/'), PHP_URL_PATH), '/'));
        var noteEl = document.querySelector('[data-perm-readonly-note]');
        var note = noteEl ? noteEl.textContent : '';
        var FIELD = 'input:not([type=hidden]):not([type=submit]):not([type=button]):not([type=image]):not([type=reset]), select, textarea';
        function denied(method, href) {
            var u;
            try { u = new URL(href, location.href); } catch (e) { return false; }
            if (u.origin !== location.origin) return false;
            var path = u.pathname;
            if (base && path.indexOf(base + '/') === 0) path = path.slice(base.length);
            for (var i = 0; i < rows.length; i++) {
                if (rows[i][0].indexOf(method) !== -1 && rows[i][1].test(path)) return rows[i][2] === 1;
            }
            return false;
        }
        function hide(el) { el.hidden = true; el.style.setProperty('display', 'none', 'important'); el.setAttribute('data-perm-hidden', ''); }
        function guardForm(f) {
            var action = f.getAttribute('action');
            if (!action) return;
            var override = f.querySelector('input[name="_method"]');
            var method = ((override && override.value) || f.getAttribute('method') || 'GET').toUpperCase();
            if (!denied(method, action)) return;
            f.setAttribute('data-perm-readonly', '');
            if (note) f.title = note;
            Array.prototype.forEach.call(f.querySelectorAll('input, select, textarea, button'), function (el) {
                var type = (el.getAttribute('type') || '').toLowerCase();
                var submits = (el.tagName === 'BUTTON' && (type === '' || type === 'submit')) || (el.tagName === 'INPUT' && (type === 'submit' || type === 'image'));
                el.disabled = true;
                if (submits) hide(el);
            });
            if (f.id) {
                Array.prototype.forEach.call(document.querySelectorAll('[form="' + f.id.replace(/"/g, '') + '"]'), function (el) { el.disabled = true; hide(el); });
            }
            // A form that was only an action button leaves nothing to read: it goes.
            if (!f.querySelector(FIELD) && (f.innerText || '').trim() === '') hide(f);
        }
        // Everything in the element is a form this user cannot send (a "create" card), apart from a heading or a short note.
        function onlyRefusedForms(el) {
            if (el.matches('form[data-perm-readonly]')) return true;
            if (!el.querySelector('form[data-perm-readonly]') || el.querySelector('form:not([data-perm-readonly])')) return false;
            // A section marked data-perm-form-section exists only for its form (a "create" card with presets and help).
            if (el.hasAttribute('data-perm-form-section')) return true;
            var rest = el.cloneNode(true);
            Array.prototype.forEach.call(rest.querySelectorAll('form'), function (f) { f.remove(); });
            return (rest.textContent || '').trim().length < 200;
        }
        function guardJump(a, href) {
            var target = href.length > 1 ? document.getElementById(decodeURIComponent(href.slice(1))) : null;
            if (!target || !onlyRefusedForms(target)) return;
            hide(a);
            if (!target.matches('form')) hide(target);
        }
        function guardLink(a) {
            var href = a.getAttribute('href');
            if (href && href.charAt(0) === '#') { guardJump(a, href); return; }
            if (!href || /^(mailto|tel|javascript):/i.test(href) || a.hasAttribute('download')) return;
            if (!denied('GET', href)) return;
            var parent = a.parentElement;
            var inText = parent && Array.prototype.some.call(parent.childNodes, function (n) { return n !== a && n.nodeType === 3 && n.textContent.trim() !== ''; });
            var parts = Array.prototype.filter.call(a.querySelectorAll('*'), function (el) { return !el.closest('svg') && el.tagName !== 'svg' && el.children.length === 0 && el.textContent.trim() !== ''; }).length;
            if (inText || parts > 1) {
                // Running text or a tile that shows information: keep what it says, drop the link.
                var span = document.createElement('span');
                span.className = inText ? '' : a.className;
                while (a.firstChild) span.appendChild(a.firstChild);
                span.setAttribute('data-perm-unlinked', '');
                a.replaceWith(span);
            } else {
                hide(a);
            }
        }
        function apply(root) {
            if (!root || root.nodeType !== 1) return;
            var forms = root.tagName === 'FORM' ? [root] : Array.prototype.slice.call(root.querySelectorAll('form'));
            forms.forEach(guardForm);
            Array.prototype.forEach.call(root.querySelectorAll('[data-perm-form-section]'), function (el) { if (onlyRefusedForms(el)) hide(el); });
            var links = root.tagName === 'A' ? [root] : Array.prototype.slice.call(root.querySelectorAll('a[href]'));
            links.forEach(guardLink);
        }
        apply(document.body);
        new MutationObserver(function (changes) {
            changes.forEach(function (c) { Array.prototype.forEach.call(c.addedNodes, apply); });
        }).observe(document.body, { childList: true, subtree: true });
    })();
</script>
@endif
    @include('partials.command-palette', ['paletteEntries' => $paletteEntries])
</body>
</html>

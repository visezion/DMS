<?php

namespace App\Services\Security;

use App\Models\JobRun;
use App\Support\Admin\ReadsControlPlaneSettings;
use App\Support\ServerMode;

/**
 * The security hardening checks and their score. The Security hardening page and the score in the header both use this:
 * they were computed from two lists that drifted apart (33% in the header, 38% on the page; GUI test, 2026-12-08).
 */
final class HardeningControls
{
    use ReadsControlPlaneSettings;

    /** Weight of a check by priority; info checks do not count. */
    public const PRIORITY_WEIGHTS = ['critical' => 25, 'high' => 15, 'medium' => 9, 'low' => 5];

    /** @return list<array<string,mixed>> */
    public function controls(): array
    {
        $signatureBypassEnabled = false /* signature bypass was removed from the server */;

        // The default the sign-in enforces (AdminAuthController): required outside local and testing.
        $authRequireMfa = $this->settingBool('auth.require_mfa', ! app()->environment(['local', 'testing']));
        $authMaxAttempts = max(1, $this->settingInt('auth.max_login_attempts', 5));
        $authLockoutMinutes = max(1, $this->settingInt('auth.lockout_minutes', 15));
        $autoAllow = $this->settingBool('scripts.auto_allow_run_command_hashes', false);
        $allowedHashes = $this->settingArray('scripts.allowed_sha256', []);
        $maxRetries = $this->settingInt('jobs.max_retries', 3);
        $baseBackoff = $this->settingInt('jobs.base_backoff_seconds', 30);
        $deleteCleanup = $this->settingBool('devices.delete_cleanup_before_uninstall', false);
        $downloadUrlMode = $this->settingString('packages.download_url_mode', 'signed');
        $killSwitch = $this->settingBool('jobs.kill_switch', false);

        $appUrl = (string) config('app.url', '');
        $appDebug = (bool) config('app.debug', false);
        $sessionSecure = (bool) config('session.secure', false);
        $appEnv = strtolower((string) config('app.env', 'local'));
        $httpsConfigured = str_starts_with(strtolower($appUrl), 'https://');
        $serverMode = ServerMode::current();

        $staleActiveRuns = JobRun::query()
            ->whereIn('status', ['pending', 'acked', 'running'])
            ->where('updated_at', '<', now()->subMinutes(30))
            ->count();
        $recentFailedRuns = JobRun::query()
            ->whereIn('status', ['failed', 'non_compliant'])
            ->where('updated_at', '>=', now()->subHours(24))
            ->count();

        $trustRoot = app(\App\Services\Trust\TrustRootService::class)->status();
        $trustRootGood = $trustRoot['state'] === 'ready' && $trustRoot['unpinned_devices'] === 0;

        $controls = [
            [
                'title' => 'Disable signature bypass',
                'status' => $signatureBypassEnabled ? 'warning' : 'good',
                'priority' => 'critical',
                'description' => $signatureBypassEnabled ? 'Signature verification bypass is ON.' : 'Signature verification bypass is OFF.',
                'action_label' => 'Open Settings',
                'action_route' => route('admin.settings'),
            ],
            [
                'title' => 'Enforce admin MFA',
                'status' => $authRequireMfa ? 'good' : 'warning',
                'priority' => 'critical',
                'description' => $authRequireMfa ? 'All admin logins require MFA challenge.' : 'Require MFA for all admin logins.',
                'action_label' => 'Open Settings',
                'action_route' => route('admin.access'),
            ],
            [
                'title' => 'Harden login lockout policy',
                'status' => ($authMaxAttempts <= 8 && $authLockoutMinutes >= 10) ? 'good' : 'warning',
                'priority' => 'high',
                'description' => "Current auth policy: max_login_attempts={$authMaxAttempts}, lockout_minutes={$authLockoutMinutes}.",
                'action_label' => 'Open Settings',
                'action_route' => route('admin.settings'),
            ],
            [
                'title' => 'Use strict run_command hashing',
                'status' => (! $autoAllow && count($allowedHashes) > 0) ? 'good' : 'warning',
                'priority' => 'critical',
                'description' => (! $autoAllow && count($allowedHashes) > 0)
                    ? 'Auto-allow is disabled and allowlist has entries.'
                    : 'Set auto_allow_run_command_hashes=false and keep a valid SHA256 allowlist.',
                'action_label' => 'Open Settings',
                'action_route' => route('admin.settings'),
            ],
            [
                'title' => 'Keep retry/backoff in safe range',
                'status' => ($maxRetries >= 1 && $maxRetries <= 5 && $baseBackoff >= 15 && $baseBackoff <= 300) ? 'good' : 'warning',
                'priority' => 'medium',
                'description' => "Current: max_retries={$maxRetries}, base_backoff_seconds={$baseBackoff}. Recommended: retries 1-5 and backoff 15-300 seconds.",
                'action_label' => 'Open Settings',
                'action_route' => route('admin.settings'),
            ],
            [
                'title' => 'Clean managed payload before device delete',
                'status' => $deleteCleanup ? 'good' : 'warning',
                'priority' => 'high',
                'description' => $deleteCleanup ? 'Enabled: policy/package cleanup before uninstall/delete flow.' : 'Enable cleanup before uninstall/delete flow.',
                'action_label' => 'Open Settings',
                'action_route' => route('admin.settings'),
            ],
            [
                'title' => 'Prefer signed package URLs',
                'status' => $downloadUrlMode === 'signed' ? 'good' : 'warning',
                'priority' => 'medium',
                'description' => $downloadUrlMode === 'signed' ? 'Package download mode is signed.' : "Package download mode is {$downloadUrlMode}.",
                'action_label' => 'Open Settings',
                'action_route' => route('admin.settings'),
            ],
            [
                'title' => 'Enforce HTTPS app URL',
                'status' => $httpsConfigured ? 'good' : 'warning',
                'priority' => 'high',
                'description' => $httpsConfigured ? 'APP_URL is configured with HTTPS.' : 'APP_URL is not HTTPS. Use TLS for admin/API/package links.',
                'action_label' => 'How to change it',
                'action_route' => route('admin.docs').'#server-settings',
            ],
            [
                'title' => 'Disable debug mode',
                'status' => $appDebug ? 'warning' : 'good',
                'priority' => 'high',
                'description' => $appDebug ? 'APP_DEBUG=true exposes diagnostics in errors.' : 'APP_DEBUG is disabled.',
                'action_label' => 'How to change it',
                'action_route' => route('admin.docs').'#server-settings',
            ],
            [
                'title' => 'Use secure session cookies',
                'status' => $sessionSecure ? 'good' : 'warning',
                'priority' => 'high',
                'description' => $sessionSecure ? 'session.secure=true.' : 'Set SESSION_SECURE_COOKIE=true for HTTPS.',
                'action_label' => 'How to change it',
                'action_route' => route('admin.docs').'#server-settings',
            ],
            [
                'title' => 'Run the server in production mode',
                'status' => $serverMode === ServerMode::PRODUCTION ? 'good' : 'warning',
                'priority' => 'high',
                'description' => match ($serverMode) {
                    ServerMode::PRODUCTION => 'Production mode: HTTPS only, plain HTTP is redirected to HTTPS.',
                    ServerMode::TESTING => 'Testing mode: plain HTTP only, for a test server. Switch to production in the server menu: sudo dms-setup, Configure Integrations, Server mode.',
                    default => 'No server mode chosen. Choose it in the server menu: sudo dms-setup, Configure Integrations, Server mode.',
                },
                'action_label' => 'How to change it',
                'action_route' => route('admin.docs').'#server-mode',
            ],
            [
                'title' => 'Agent trust root',
                'status' => $trustRootGood ? 'good' : 'warning',
                'priority' => $trustRoot['state'] === 'ready' ? 'high' : 'critical',
                'description' => match (true) {
                    $trustRoot['state'] === 'missing' => 'No agent trust root exists: agents cannot verify commands and every job fails with E_SIG_UNKNOWN_KID. Create it.',
                    $trustRoot['state'] === 'unreadable' => 'The agent trust root private key cannot be read (APP_KEY changed or key file missing). Restore it from a backup.',
                    $trustRoot['unpinned_devices'] > 0 => 'Some devices do not trust the agent trust root (their jobs fail with E_SIG_UNKNOWN_KID). Reinstall their agent with a new installer.',
                    default => 'The agent trust root exists and all reporting devices trust it.',
                },
                'action_label' => $trustRootGood ? 'Open Certificates' : 'Fix it',
                'action_route' => route('admin.settings.certificates.index').'#trust-root',
            ],
            [
                'title' => 'Monitor stale active job runs',
                'status' => $staleActiveRuns === 0 ? 'good' : 'warning',
                'priority' => 'medium',
                'description' => $staleActiveRuns === 0 ? 'No stale pending/acked/running job runs (>30 min).' : "Stale active runs detected: {$staleActiveRuns}.",
                'action_label' => 'Open Jobs',
                'action_route' => route('admin.jobs'),
            ],
            [
                'title' => 'Watch failure pressure (24h)',
                'status' => $recentFailedRuns <= 10 ? 'good' : 'warning',
                'priority' => 'medium',
                'description' => "Recent failed/non_compliant job runs (24h): {$recentFailedRuns}.",
                'action_label' => 'Open Jobs',
                'action_route' => route('admin.jobs'),
            ],
            [
                'title' => 'Kill switch readiness',
                'status' => 'info',
                'priority' => 'low',
                'description' => $killSwitch ? 'Kill switch currently ON (dispatch paused).' : 'Kill switch currently OFF (normal). Keep for emergency containment.',
                'action_label' => 'Open Settings',
                'action_route' => route('admin.settings'),
            ],
            [
                'title' => 'Environment posture',
                'status' => $appEnv === 'production' ? 'good' : 'warning',
                'priority' => 'high',
                'description' => $appEnv === 'production' ? 'APP_ENV is production.' : 'APP_ENV is "'.$appEnv.'". Use the production profile for a hardened setup.',
                'action_label' => 'How to change it',
                'action_route' => route('admin.docs').'#server-settings',
            ],
        ];


        return $controls;
    }

    /** 100 minus the weighted share of checks in warning. */
    public function score(?array $controls = null): int
    {
        $controls ??= $this->controls();
        $weight = fn (array $c): float => (float) (self::PRIORITY_WEIGHTS[(string) ($c['priority'] ?? 'medium')] ?? 9);
        $total = (float) collect($controls)->sum(fn (array $c) => ($c['status'] ?? 'info') === 'info' ? 0 : $weight($c));
        $current = (float) collect($controls)->sum(fn (array $c) => ($c['status'] ?? '') === 'warning' ? $weight($c) : 0);

        return $total > 0 ? max(0, min(100, (int) round(100 - (($current / $total) * 100)))) : 100;
    }
}

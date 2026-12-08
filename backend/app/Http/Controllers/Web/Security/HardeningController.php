<?php

namespace App\Http\Controllers\Web\Security;

use App\Http\Controllers\Controller;
use App\Models\JobRun;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

class HardeningController extends Controller
{
    use AuthorizesAdminAccess, ReadsControlPlaneSettings;

    public function securityCommandCenter(): View
    {
        $this->ensureSuperAdminAccess();

        $signatureBypassEnabled = false /* signature bypass was removed from the server */;

        $authRequireMfa = $this->settingBool('auth.require_mfa', false);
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

        $staleActiveRuns = JobRun::query()
            ->whereIn('status', ['pending', 'acked', 'running'])
            ->where('updated_at', '<', now()->subMinutes(30))
            ->count();
        $recentFailedRuns = JobRun::query()
            ->whereIn('status', ['failed', 'non_compliant'])
            ->where('updated_at', '>=', now()->subHours(24))
            ->count();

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
                'description' => $appEnv === 'production' ? 'APP_ENV is production.' : "APP_ENV is {$appEnv}. Use production profile for hardened deployment.",
                'action_label' => 'How to change it',
                'action_route' => route('admin.docs').'#server-settings',
            ],
        ];

        $good = collect($controls)->where('status', 'good')->count();
        $warning = collect($controls)->where('status', 'warning')->count();
        $info = collect($controls)->where('status', 'info')->count();
        $priorityWeights = ['critical' => 25, 'high' => 15, 'medium' => 9, 'low' => 5];
        $totalRiskWeight = (float) collect($controls)->sum(function (array $control) use ($priorityWeights) {
            if (($control['status'] ?? 'info') === 'info') {
                return 0;
            }
            return $priorityWeights[(string) ($control['priority'] ?? 'medium')] ?? 9;
        });
        $currentRiskWeight = (float) collect($controls)->sum(function (array $control) use ($priorityWeights) {
            if (($control['status'] ?? '') !== 'warning') {
                return 0;
            }
            return $priorityWeights[(string) ($control['priority'] ?? 'medium')] ?? 9;
        });
        $warningPressure = $totalRiskWeight > 0
            ? (float) round(($currentRiskWeight / $totalRiskWeight) * 100, 1)
            : 0.0;
        $score = $totalRiskWeight > 0
            ? max(0, min(100, (int) round(100 - (($currentRiskWeight / $totalRiskWeight) * 100))))
            : 100;

        return view('admin.security-command-center', [
            'controls' => $controls,
            'summary' => [
                'good' => $good,
                'warning' => $warning,
                'info' => $info,
                'score' => $score,
                'checked_at' => now()->format('Y-m-d H:i:s'),
                'warning_pressure' => $warningPressure,
            ],
        ]);
    }
}

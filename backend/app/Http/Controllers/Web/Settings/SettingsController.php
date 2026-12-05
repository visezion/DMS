<?php

namespace App\Http\Controllers\Web\Settings;

use App\Http\Controllers\Controller;
use App\Models\ControlPlaneSetting;
use App\Services\AuditLogger;
use App\Services\Policies\PolicyCatalogService;
use App\Services\Settings\SettingsService;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

class SettingsController extends Controller
{
    use AuthorizesAdminAccess, ReadsControlPlaneSettings;

    public function settings(): View
    {
        $this->ensureSuperAdminAccess();

        $policyCatalog = app(PolicyCatalogService::class)->policyCatalog();
        $policyCategories = app(PolicyCatalogService::class)->policyCategories();
        $customCatalog = $this->settingArray('policies.catalog_custom', []);

        return view('admin.settings', [
            'policyCatalog' => $policyCatalog,
            'customCatalog' => $customCatalog,
            'policyCategories' => $policyCategories,
            'rulePresetJson' => collect($policyCatalog)->mapWithKeys(fn ($item) => [$item['rule_type'] => $item['rule_json']])->all(),
            'ops' => [
                'kill_switch' => $this->settingBool('jobs.kill_switch', false),
                'max_retries' => $this->settingInt('jobs.max_retries', 3),
                'base_backoff_seconds' => $this->settingInt('jobs.base_backoff_seconds', 30),
                'allowed_script_hashes' => $this->settingArray('scripts.allowed_sha256', []),
                'auto_allow_run_command_hashes' => $this->settingBool('scripts.auto_allow_run_command_hashes', false),
                'delete_cleanup_before_uninstall' => $this->settingBool('devices.delete_cleanup_before_uninstall', false),
            ],
            'signatureBypassEnabled' => false /* signature bypass was removed from the server */,
            'endpointIntelligenceEnabled' => $this->settingBool('endpoint_intelligence.enabled', true),
            'authPolicy' => [
                'require_mfa' => $this->settingBool('auth.require_mfa', false),
                'max_login_attempts' => max(1, $this->settingInt('auth.max_login_attempts', 5)),
                'lockout_minutes' => max(1, $this->settingInt('auth.lockout_minutes', 15)),
            ],
            'httpsPolicy' => [
                'app_url' => (string) config('app.url', ''),
                'session_secure_cookie' => (bool) config('session.secure', false),
            ],
            'environmentPolicy' => [
                'app_env' => (string) config('app.env', 'local'),
                'app_debug' => (bool) config('app.debug', false),
                'session_secure_cookie' => (bool) config('session.secure', false),
            ],
        ]);
    }

    public function updateEndpointIntelligence(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $enabled = (bool) $request->boolean('endpoint_intelligence_enabled');

        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => 'endpoint_intelligence.enabled'],
            ['value' => ['value' => $enabled], 'updated_by' => $request->user()?->id]
        );

        $auditLogger->log(
            'settings.endpoint_intelligence.update.web',
            'control_plane_settings',
            'endpoint_intelligence.enabled',
            null,
            ['enabled' => $enabled],
            $request->user()?->id
        );

        return back()->with('status', 'Endpoint Intelligence '.($enabled ? 'enabled' : 'disabled').'.');
    }

    public function updateAuthPolicy(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $data = $request->validate([
            'require_mfa' => ['nullable', 'boolean'],
            'max_login_attempts' => ['required', 'integer', 'min:1', 'max:20'],
            'lockout_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
        ]);

        $settings = [
            'auth.require_mfa' => (bool) ($data['require_mfa'] ?? false),
            'auth.max_login_attempts' => (int) $data['max_login_attempts'],
            'auth.lockout_minutes' => (int) $data['lockout_minutes'],
        ];

        foreach ($settings as $key => $value) {
            ControlPlaneSetting::query()->updateOrCreate(
                ['key' => $key],
                ['value' => ['value' => $value], 'updated_by' => $request->user()?->id]
            );
        }

        $auditLogger->log(
            'settings.auth_policy.update.web',
            'control_plane_settings',
            'auth_policy',
            null,
            $settings,
            $request->user()?->id
        );

        return back()->with('status', 'Login lockout policy updated.');
    }

    public function updateHttpsAppUrl(Request $request, AuditLogger $auditLogger, SettingsService $settings): RedirectResponse
    {
        $this->ensurePlatformAdminAccess();

        $data = $request->validate([
            'app_url' => ['required', 'url', 'max:255'],
            'enforce_secure_cookie' => ['nullable', 'boolean'],
        ]);

        $appUrl = trim((string) $data['app_url']);
        if (! str_starts_with(strtolower($appUrl), 'https://')) {
            return back()->withErrors([
                'https_app_url' => 'APP_URL must start with https:// to enforce HTTPS.',
            ])->withInput();
        }

        $secureCookie = (bool) ($data['enforce_secure_cookie'] ?? false);
        $before = [
            'app_url' => $settings->get('app.url'),
            'session_secure_cookie' => (bool) $settings->get('session.secure_cookie'),
        ];
        // Stored in the database (platform_settings); the web UI never edits .env files.
        $settings->set('app.url', $appUrl, $request->user()?->id);
        $settings->set('session.secure_cookie', $secureCookie, $request->user()?->id);

        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => 'security.enforce_https_app_url'],
            ['value' => ['value' => true], 'updated_by' => $request->user()?->id]
        );

        $auditLogger->log(
            'settings.https_app_url.update.web',
            'platform_settings',
            'app.url',
            $before,
            ['app_url' => $appUrl, 'session_secure_cookie' => $secureCookie],
            $request->user()?->id
        );

        return back()->with('status', 'HTTPS app URL policy updated (stored in platform settings; .env is not modified).');
    }

    public function updateEnvironmentPosture(Request $request, AuditLogger $auditLogger, SettingsService $settings): RedirectResponse
    {
        $this->ensurePlatformAdminAccess();

        $data = $request->validate([
            'app_env' => ['nullable', 'string', 'max:32', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'disable_debug_mode' => ['nullable', 'boolean'],
            'secure_session_cookies' => ['nullable', 'boolean'],
        ]);

        // The environment name (APP_ENV) is not changeable at runtime; only hardening switches are, and they are
        // one-way in the safe direction: debug can be forced off here, never on.
        $disableDebugMode = (bool) ($data['disable_debug_mode'] ?? false);
        $secureSessionCookies = (bool) ($data['secure_session_cookies'] ?? false);
        $before = [
            'force_debug_off' => (bool) $settings->get('app.force_debug_off'),
            'session_secure_cookie' => (bool) $settings->get('session.secure_cookie'),
        ];

        $settings->set('app.force_debug_off', $disableDebugMode, $request->user()?->id);
        $settings->set('session.secure_cookie', $secureSessionCookies, $request->user()?->id);

        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => 'security.environment_posture'],
            ['value' => ['value' => [
                'app_env' => (string) config('app.env'),
                'disable_debug_mode' => $disableDebugMode,
                'secure_session_cookies' => $secureSessionCookies,
            ]], 'updated_by' => $request->user()?->id]
        );

        $auditLogger->log(
            'settings.environment_posture.update.web',
            'platform_settings',
            'security.environment_posture',
            $before,
            ['force_debug_off' => $disableDebugMode, 'session_secure_cookie' => $secureSessionCookies],
            $request->user()?->id
        );

        return back()->with('status', 'Environment posture updated (stored in platform settings; .env is not modified).');
    }
}

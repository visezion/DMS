<?php

namespace App\Http\Controllers\Web\Security;

use App\Http\Controllers\Controller;
use App\Models\ControlPlaneSetting;
use App\Models\KeyMaterial;
use App\Services\AuditLogger;
use App\Services\CommandEnvelopeSigner;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class OpsController extends Controller
{
    use AuthorizesAdminAccess, ReadsControlPlaneSettings;

    public function updateOps(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'kill_switch' => ['nullable', 'boolean'],
            'max_retries' => ['nullable', 'integer', 'min:0', 'max:10'],
            'base_backoff_seconds' => ['nullable', 'integer', 'min:5', 'max:1800'],
            'allowed_script_hashes' => ['nullable', 'string', 'max:5000'],
            'auto_allow_run_command_hashes' => ['nullable', 'boolean'],
            'delete_cleanup_before_uninstall' => ['nullable', 'boolean'],
            'package_download_url_mode' => ['nullable', 'in:public,signed'],
        ]);

        $hashLines = collect(preg_split('/\r\n|\r|\n/', (string) ($data['allowed_script_hashes'] ?? '')))
            ->map(fn ($line) => strtolower(trim($line)))
            ->filter(fn ($line) => $line !== '');
        // Lines that are no SHA-256 were dropped silently before: nothing is saved and the lines are named instead.
        $badHashes = $hashLines->reject(fn ($line) => preg_match('/^[a-f0-9]{64}$/', $line) === 1);
        if ($badHashes->isNotEmpty()) {
            return back()->withInput()->withErrors(['allowed_script_hashes' => 'Each line must be a SHA-256 (64 characters 0-9 and a-f). Not saved, check: '.$badHashes->map(fn ($l) => mb_substr($l, 0, 20))->implode(', ')]);
        }

        $settings = [
            'jobs.max_retries' => (int) ($data['max_retries'] ?? 3),
            'jobs.base_backoff_seconds' => (int) ($data['base_backoff_seconds'] ?? 30),
            'scripts.allowed_sha256' => $hashLines->unique()->values()->all(),
            'scripts.auto_allow_run_command_hashes' => (bool) ($data['auto_allow_run_command_hashes'] ?? false),
            'devices.delete_cleanup_before_uninstall' => (bool) ($data['delete_cleanup_before_uninstall'] ?? false),
            'packages.download_url_mode' => (string) ($data['package_download_url_mode'] ?? 'signed'),
        ];
        if (array_key_exists('kill_switch', $data)) {
            $settings['jobs.kill_switch'] = (bool) $data['kill_switch'];
        }

        foreach ($settings as $key => $value) {
            ControlPlaneSetting::query()->updateOrCreate(
                ['key' => $key],
                ['value' => ['value' => $value], 'updated_by' => $request->user()?->id]
            );
        }

        $this->forgetHeaderCache();
        $auditLogger->log('ops.settings.update.web', 'control_plane_settings', 'global', null, $settings, $request->user()?->id);

        return back()->with('status', 'Operational settings updated.');
    }

    public function toggleKillSwitch(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'confirmation_phrase' => ['required', 'string', 'max:120'],
            'admin_password' => ['required', 'string', 'max:255'],
        ]);

        $enabled = (bool) $data['enabled'];
        $expectedPhrase = $enabled ? 'PAUSE DISPATCH' : 'RESTORE DISPATCH';
        $providedPhrase = strtoupper(trim((string) ($data['confirmation_phrase'] ?? '')));
        if ($providedPhrase !== $expectedPhrase) {
            return back()->withErrors([
                'kill_switch' => 'Confirmation phrase mismatch. Type "'.$expectedPhrase.'" to continue.',
            ])->withInput($request->except('admin_password'));
        }

        $user = $request->user();
        if (! $user || ! Hash::check((string) $data['admin_password'], (string) $user->password)) {
            return back()->withErrors([
                'kill_switch' => 'Admin password is incorrect.',
            ])->withInput($request->except('admin_password'));
        }

        $previous = $this->settingBool('jobs.kill_switch', false);

        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => 'jobs.kill_switch'],
            ['value' => ['value' => $enabled], 'updated_by' => $user->id]
        );
        $this->forgetHeaderCache();

        $auditLogger->log(
            'ops.kill_switch.toggle.web',
            'control_plane_settings',
            'jobs.kill_switch',
            ['value' => $previous],
            ['value' => $enabled],
            $user->id
        );

        if ($previous === $enabled) {
            return back()->with('status', $enabled
                ? 'Command dispatch remains paused. Kill switch is already enabled.'
                : 'Command dispatch remains active. Kill switch is already disabled.');
        }

        return back()->with('status', $enabled
            ? 'Command dispatch paused. Kill switch is now enabled.'
            : 'Command dispatch resumed. Kill switch is now disabled.');
    }

    public function rotateSigningKey(Request $request, CommandEnvelopeSigner $signer, AuditLogger $auditLogger): RedirectResponse
    {
        // Platform-level action (route middleware: platform.admin). Step-up: the operator re-enters their password.
        $this->ensurePlatformAdminAccess();
        $data = $request->validate(['confirm_password' => ['required', 'string', 'max:255']]);
        if (! Hash::check((string) $data['confirm_password'], (string) $request->user()->password)) {
            $auditLogger->log('keys.rotate.denied.web', 'key_material', 'command_signing', null, ['reason' => 'password_confirmation_failed'], $request->user()?->id);

            return back()->withErrors(['rotate_key' => 'Password confirmation failed.']);
        }

        $previous = KeyMaterial::query()->where('purpose', 'command_signing')->where('status', 'active')->value('kid');
        $auditLogger->log('keys.rotate.requested.web', 'key_material', 'command_signing', ['active_kid' => $previous], null, $request->user()?->id);
        $newKey = $signer->rotate();
        $auditLogger->log('keys.rotate.web', 'key_material', $newKey->id, ['active_kid' => $previous], ['kid' => $newKey->kid], $request->user()?->id);

        return back()->with('status', 'Command signing key rotated: '.$newKey->kid);
    }

    /**
     * The header caches these settings for a short while: after the kill switch was restored it still said "Dispatch Halted"
     * for up to half a minute (GUI test). Same keys as components/admin-layout.blade.php.
     */
    private function forgetHeaderCache(): void
    {
        $context = app(\App\Support\TenantContext::class);
        $scopes = array_unique(array_filter([(string) ($context->tenantId() ?? ''), 'platform-all', 'none']));
        foreach ($scopes as $scope) {
            foreach (['security-settings', 'security-score'] as $key) {
                \Illuminate\Support\Facades\Cache::forget('admin.layout.metrics.'.$scope.'.'.$key);
            }
        }
    }
}

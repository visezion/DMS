<?php

namespace App\Http\Controllers\Web\Profile;

use App\Http\Controllers\Controller;
use App\Models\ControlPlaneSetting;
use App\Services\AuditLogger;
use App\Services\TotpService;
use App\Services\Uploads\SecureUploadStore;
use App\Support\Admin\ReadsControlPlaneSettings;
use App\Support\LocaleManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class ProfileController extends Controller
{
    use ReadsControlPlaneSettings;

    public function profile(Request $request): View
    {
        $user = $request->user();
        $mfaPolicyRequired = $this->settingBool('auth.require_mfa', false);
        $pref = $this->settingArray('users.profile.'.$user->id, []);
        if (is_array($pref)) {
            $pref['avatar_url'] = $this->normalizeAvatarPath($pref['avatar_url'] ?? null);
        }
        $mfaSecretPlain = null;
        $mfaProvisioningUri = null;
        $mfaSecretCorrupted = false;
        // The secret (key, link, QR code) is shown only while it is being set up: once MFA is on, showing it would let anyone
        // with this browser session copy the second factor.
        if (! $user->mfa_enabled && is_string($user->mfa_secret) && trim($user->mfa_secret) !== '') {
            try {
                $mfaSecretPlain = Crypt::decryptString($user->mfa_secret);
                $mfaProvisioningUri = app(TotpService::class)->provisioningUri((string) $user->email, $mfaSecretPlain, 'DMS');
            } catch (\Throwable) {
                $mfaSecretPlain = null;
                $mfaProvisioningUri = null;
                $mfaSecretCorrupted = true;
            }
        }

        $profilePref = array_merge([
            'timezone' => config('app.timezone', 'UTC'),
            'locale' => 'en',
            'bio' => '',
            'avatar_url' => null,
        ], is_array($pref) ? $pref : []);
        $profilePref['locale'] = LocaleManager::normalize((string) ($profilePref['locale'] ?? 'en'));

        return view('admin.profile', [
            'user' => $user,
            'profilePref' => $profilePref,
            'mfaSecretPlain' => $mfaSecretPlain,
            'mfaProvisioningUri' => $mfaProvisioningUri,
            'mfaPolicyRequired' => $mfaPolicyRequired,
            'mfaSecretCorrupted' => $mfaSecretCorrupted,
        ]);
    }

    public function updateProfile(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'password' => ['nullable', 'string', 'confirmed', Password::min(12)->letters()->numbers()],
            'current_password' => ['nullable', 'string', 'max:255'],
            'timezone' => ['nullable', 'string', 'max:64', 'timezone:all'],
            'locale' => ['nullable', 'string', 'max:16', Rule::in(array_keys(LocaleManager::supported()))],
            'bio' => ['nullable', 'string', 'max:600'],
            'avatar' => ['nullable', 'image', 'max:2048'],
            'remove_avatar' => ['nullable', 'boolean'],
        ]);

        if (! empty($data['password']) && ! Hash::check((string) ($data['current_password'] ?? ''), (string) $user->password)) {
            return back()->withErrors(['current_password' => 'The current password is not correct.'])->withInput($request->except(['password', 'password_confirmation', 'current_password']));
        }

        $before = [
            'name' => $user->name,
            'email' => $user->email,
        ];

        $user->name = $data['name'];
        $user->email = $data['email'];
        if (!empty($data['password'])) {
            $user->password = Hash::make((string) $data['password']);
        }
        $user->save();

        $prefKey = 'users.profile.'.$user->id;
        $pref = array_merge([
            'timezone' => config('app.timezone', 'UTC'),
            'locale' => 'en',
            'bio' => '',
            'avatar_url' => null,
        ], $this->settingArray($prefKey, []));
        $pref['avatar_url'] = $this->normalizeAvatarPath($pref['avatar_url'] ?? null);

        $pref['timezone'] = trim((string) ($data['timezone'] ?? $pref['timezone']));
        $pref['locale'] = LocaleManager::normalize((string) ($data['locale'] ?? $pref['locale']));
        $pref['bio'] = trim((string) ($data['bio'] ?? $pref['bio']));

        if ($request->boolean('remove_avatar')) {
            $pref['avatar_url'] = null;
        }

        if ($request->hasFile('avatar')) {
            $avatarFile = $request->file('avatar');
            if ($avatarFile) {
                $pref['avatar_url'] = app(SecureUploadStore::class)->storeImage($avatarFile, 'avatars', 'avatar-'.$user->id, 'avatar');
            }
        }

        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => $prefKey],
            ['value' => ['value' => $pref], 'updated_by' => $user->id]
        );
        $request->session()->put('locale', $pref['locale']);

        $auditLogger->log('profile.update.web', 'user', (string) $user->id, $before, [
            'name' => $user->name,
            'email' => $user->email,
            'pref' => $pref,
        ], $user->id);

        return back()->with('status', __('ui.profile.updated'));
    }

    public function updateLocale(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'locale' => ['required', 'string', 'max:16', Rule::in(array_keys(LocaleManager::supported()))],
        ]);

        $locale = LocaleManager::normalize((string) $data['locale']);
        $prefKey = 'users.profile.'.$user->id;
        $pref = array_merge([
            'timezone' => config('app.timezone', 'UTC'),
            'locale' => 'en',
            'bio' => '',
            'avatar_url' => null,
        ], $this->settingArray($prefKey, []));
        $before = [
            'locale' => LocaleManager::normalize((string) ($pref['locale'] ?? 'en')),
        ];
        $pref['locale'] = $locale;

        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => $prefKey],
            ['value' => ['value' => $pref], 'updated_by' => $user->id]
        );

        $request->session()->put('locale', $locale);

        $auditLogger->log('profile.locale.update.web', 'user', (string) $user->id, $before, [
            'locale' => $locale,
        ], $user->id);

        // In the language just chosen (the request still runs in the previous one).
        return back()->with('status', __('ui.locale.updated', [], $locale));
    }

    private function normalizeAvatarPath(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $candidate = trim($value);
        if ($candidate === '') {
            return null;
        }

        if (preg_match('/^https?:\/\//i', $candidate) === 1) {
            $path = parse_url($candidate, PHP_URL_PATH);
            $candidate = is_string($path) ? $path : '';
        }

        $uploadsPos = strpos($candidate, '/uploads/avatars/');
        if ($uploadsPos !== false) {
            $candidate = substr($candidate, $uploadsPos);
        }

        $candidate = '/'.ltrim($candidate, '/');

        return str_starts_with($candidate, '/uploads/avatars/')
            ? $candidate
            : null;
    }

    public function setupProfileMfa(Request $request, AuditLogger $auditLogger, TotpService $totpService): RedirectResponse
    {
        $user = $request->user();
        $mfaPolicyRequired = $this->settingBool('auth.require_mfa', false);
        if ($mfaPolicyRequired && (bool) $user->mfa_enabled) {
            return back()->withErrors([
                'profile_mfa' => 'MFA is required by admin policy. Secret rotation is blocked here to prevent account lockout. Ask a super-admin to temporarily relax policy before rotating.',
            ]);
        }

        $secret = $totpService->generateSecret();
        $before = ['mfa_enabled' => (bool) $user->mfa_enabled];

        $user->mfa_secret = Crypt::encryptString($secret);
        $user->mfa_enabled = false;
        $user->save();

        $auditLogger->log('profile.mfa.setup.web', 'user', (string) $user->id, $before, [
            'mfa_enabled' => false,
            'secret_rotated' => true,
        ], $user->id);

        return back()->with('status', 'MFA setup secret generated. Scan it in your authenticator app, then confirm with a code.');
    }

    public function enableProfileMfa(Request $request, AuditLogger $auditLogger, TotpService $totpService): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^\s*\d{6}\s*$/'],
        ]);

        $user = $request->user();
        if (! is_string($user->mfa_secret) || trim($user->mfa_secret) === '') {
            return back()->withErrors(['profile_mfa' => 'MFA secret not set. Generate setup secret first.']);
        }

        try {
            Crypt::decryptString($user->mfa_secret);
        } catch (\Throwable) {
            return back()->withErrors(['profile_mfa' => 'Stored MFA secret is invalid. Generate setup secret again.']);
        }

        if (! app(\App\Services\MfaService::class)->verifyTotp($user, (string) $data['code'])) {
            return back()->withErrors(['profile_mfa' => 'Invalid MFA code.']);
        }

        $before = ['mfa_enabled' => (bool) $user->mfa_enabled];
        $user->mfa_enabled = true;
        $user->save();

        $auditLogger->log('profile.mfa.enable.web', 'user', (string) $user->id, $before, [
            'mfa_enabled' => true,
        ], $user->id);

        // Single-use recovery codes: shown once, stored only as hashes.
        $recoveryCodes = app(\App\Services\MfaService::class)->generateRecoveryCodes($user);

        return back()
            ->with('status', 'MFA is now enabled for your account. Save your recovery codes now: they are shown only once.')
            ->with('mfa_recovery_codes', $recoveryCodes);
    }

    public function disableProfileMfa(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        if ($this->settingBool('auth.require_mfa', false)) {
            return back()->withErrors([
                'profile_mfa' => 'MFA is required by admin policy and cannot be disabled from this profile.',
            ]);
        }

        $data = $request->validate([
            'password' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        if (! $user->mfa_enabled) {
            return back()->with('status', 'MFA is already off for your account.');
        }
        if (! Hash::check((string) $data['password'], (string) $user->password)) {
            return back()->withErrors(['profile_mfa' => 'Password is incorrect.']);
        }

        $before = ['mfa_enabled' => (bool) $user->mfa_enabled];
        $user->mfa_enabled = false;
        $user->mfa_secret = null;
        $user->save();

        $auditLogger->log('profile.mfa.disable.web', 'user', (string) $user->id, $before, [
            'mfa_enabled' => false,
            'secret_removed' => true,
        ], $user->id);

        return back()->with('status', 'MFA has been disabled for your account.');
    }
}

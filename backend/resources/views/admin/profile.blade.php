<x-admin-layout title="{{ __('ui.profile.title') }}" heading="{{ __('ui.profile.title') }}">
    @php
        $supportedLocales = \App\Support\LocaleManager::supported();
        $profilePref = array_merge([
            'timezone' => config('app.timezone', 'UTC'),
            'locale' => 'en',
            'bio' => '',
            'avatar_url' => null,
        ], is_array($profilePref ?? null) ? $profilePref : []);
        $profilePref['locale'] = \App\Support\LocaleManager::normalize((string) ($profilePref['locale'] ?? 'en'));
        $mfaPolicyRequired = (bool) ($mfaPolicyRequired ?? false);
        $mfaSecretCorrupted = (bool) ($mfaSecretCorrupted ?? false);
        $mfaEnabled = (bool) ($user->mfa_enabled ?? false);
        $mfaHasSecret = !empty($mfaSecretPlain);
        $mfaCanRotate = !($mfaPolicyRequired && $mfaEnabled);
        $profileAvatarUrl = is_string($profilePref['avatar_url'] ?? null) ? trim((string) $profilePref['avatar_url']) : '';
        if ($profileAvatarUrl !== '' && preg_match('/^https?:\/\//i', $profileAvatarUrl) === 1) {
            $path = parse_url($profileAvatarUrl, PHP_URL_PATH);
            $profileAvatarUrl = is_string($path) ? $path : '';
        }
        $uploadsPos = strpos($profileAvatarUrl, '/uploads/avatars/');
        if ($uploadsPos !== false) {
            $profileAvatarUrl = substr($profileAvatarUrl, $uploadsPos);
        }
        $profileAvatarUrl = $profileAvatarUrl === '' ? '' : '/'.ltrim($profileAvatarUrl, '/');
        if ($profileAvatarUrl !== '' && !str_starts_with($profileAvatarUrl, '/uploads/avatars/')) {
            $profileAvatarUrl = '';
        }
    @endphp

    <div data-pf-classic><x-ui.page-header :title="__('ui.profile.title')" :description="__('ui.profile.account_short')" :help="__('ui.profile.account_help')" icon="user" /></div>

    <div class="space-y-6" data-pf-stack>
        {{-- Modern view: the ID badge replaces the header and the hero; the cards below are the same forms. --}}
        @include('partials.modern-desk.profile-card')
        {{-- Who you are and how well the account is protected. --}}
        <div data-pf-classic><x-ui.hero :tone="$mfaEnabled ? 'success' : 'warning'">
            <div class="flex flex-wrap items-center gap-4">
                @if($profileAvatarUrl !== '')
                    <img src="{{ asset(ltrim($profileAvatarUrl, '/')) }}" alt="Avatar" class="h-16 w-16 rounded-full object-cover border border-slate-200">
                @else
                    <span class="h-16 w-16 rounded-full bg-slate-200 text-slate-700 flex items-center justify-center text-xl font-semibold">
                        {{ strtoupper(substr((string) ($user->name ?? 'U'), 0, 1)) }}
                    </span>
                @endif
                <div class="min-w-0">
                    <p class="text-lg font-semibold" translate="no">{{ $user->name }}</p>
                    <p class="text-sm text-slate-500" translate="no">{{ $user->email }}</p>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <x-ui.badge :tone="$mfaEnabled ? 'success' : 'warning'" :label="$mfaEnabled ? 'Enabled' : 'Disabled'" icon="shield-check" />
                        <span class="text-xs text-slate-500">Multi-Factor Authentication (TOTP)</span>
                    </div>
                </div>
            </div>
            <x-slot:aside>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.stat :label="__('ui.profile.language')" :value="$supportedLocales[$profilePref['locale']] ?? $profilePref['locale']" icon="globe" :noTranslate="true" />
                    <x-ui.stat :label="__('ui.profile.time_zone')" :value="$profilePref['timezone']" icon="clock" :noTranslate="true" />
                </div>
            </x-slot:aside>
        </x-ui.hero></div>

        <x-ui.card :title="__('ui.profile.preferences')" icon="user-cog" id="pf-preferences">
            <form method="POST" action="{{ route('admin.profile.update') }}" enctype="multipart/form-data" class="grid gap-4 md:grid-cols-2">
                @csrf
                <input type="hidden" name="_form" value="profile">
                <div>
                    <label class="ds-label">{{ __('ui.profile.full_name') }}</label>
                    <input name="name" value="{{ old('name', $user->name) }}" required class="ds-input mt-1 w-full">
                </div>
                <div>
                    <label class="ds-label">{{ __('ui.profile.email') }}</label>
                    <input type="email" name="email" value="{{ old('email', $user->email) }}" required class="ds-input mt-1 w-full">
                </div>
                <div>
                    <label class="ds-label">{{ __('ui.profile.time_zone') }}</label>
                    <input name="timezone" value="{{ old('timezone', $profilePref['timezone']) }}" placeholder="UTC" class="ds-input mt-1 w-full">
                </div>
                <div>
                    <label class="ds-label">{{ __('ui.profile.language') }}</label>
                    <select name="locale" class="ds-select mt-1 w-full">
                        @foreach($supportedLocales as $localeCode => $localeLabel)
                            <option value="{{ $localeCode }}" @selected(old('locale', $profilePref['locale']) === $localeCode)>{{ $localeLabel }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-500">{{ __('ui.locale.help') }}</p>
                </div>
                <div class="md:col-span-2">
                    <label class="ds-label">{{ __('ui.profile.bio') }}</label>
                    <textarea name="bio" class="ds-textarea mt-1 w-full min-h-24">{{ old('bio', $profilePref['bio']) }}</textarea>
                </div>
                <div class="md:col-span-2">
                    <label class="ds-label">{{ __('ui.profile.avatar') }}</label>
                    <input type="file" name="avatar" accept="image/*" class="ds-input mt-1 w-full text-xs">
                    <label class="mt-2 inline-flex items-center gap-2 text-xs text-slate-700">
                        <input type="checkbox" name="remove_avatar" value="1" class="rounded border-slate-300">
                        {{ __('ui.profile.remove_avatar') }}
                    </label>
                </div>

                <div class="md:col-span-2 border-t border-slate-200 pt-4" id="pf-password">
                    <h3 class="flex items-center gap-2 text-sm font-semibold"><x-icon name="key-round" :size="16" /><span>Change password</span></h3>
                    <div class="mt-3 grid gap-4 md:grid-cols-2">
                        <div>
                            <label class="ds-label">{{ __('ui.profile.new_password') }}</label>
                            <input type="password" name="password" autocomplete="new-password" minlength="12" class="ds-input mt-1 w-full" @error('password') aria-invalid="true" aria-describedby="profile-password-error" @enderror>
                            @if (old('_form') === 'profile')
                                @error('password')
                                    <p id="profile-password-error" class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>
                                @enderror
                            @endif
                            <p class="mt-1 text-xs text-slate-500">At least 12 characters with letters and numbers. Leave empty to keep your password.</p>
                        </div>
                        <div>
                            <label class="ds-label">{{ __('ui.profile.confirm_new_password') }}</label>
                            <input type="password" name="password_confirmation" autocomplete="new-password" class="ds-input mt-1 w-full">
                        </div>
                        <div class="md:col-span-2">
                            <label class="ds-label">Current password (needed only to change your password)</label>
                            <input type="password" name="current_password" autocomplete="current-password" class="ds-input mt-1 w-full">
                            @error('current_password')
                                <p class="mt-1 text-xs text-red-700">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </div>
                <div class="md:col-span-2">
                    <x-ui.button type="submit" variant="primary" icon="check">{{ __('ui.profile.save') }}</x-ui.button>
                </div>
            </form>
        </x-ui.card>

        <x-ui.card title="Multi-Factor Authentication (TOTP)" description="Protect your admin account with an authenticator app." icon="shield-check" id="pf-mfa">
            <x-slot:actions>
                <x-ui.badge :tone="$mfaEnabled ? 'success' : 'neutral'" :label="$mfaEnabled ? 'Enabled' : 'Disabled'" />
            </x-slot:actions>

            <x-ui.alert :tone="$mfaPolicyRequired ? 'warning' : 'info'">
                <span>Policy:</span>
                @if($mfaPolicyRequired)
                    <span>MFA is required by admin auth policy. Disable and rotate actions are restricted to prevent lockout.</span>
                @else
                    <span>MFA is optional for this account.</span>
                @endif
            </x-ui.alert>

            @if($mfaSecretCorrupted)
                <x-ui.alert tone="danger" class="mt-3">Stored MFA secret could not be decrypted. Generate a new setup secret and re-enable MFA.</x-ui.alert>
            @endif

            @error('profile_mfa')
                <x-ui.alert tone="danger" class="mt-3">{{ $message }}</x-ui.alert>
            @enderror
            @error('code')
                <x-ui.alert tone="danger" class="mt-3">{{ $message }}</x-ui.alert>
            @enderror
            {{-- The new-password errors of the profile form are shown beside its password fields, not here. --}}
            @if (old('_form') !== 'profile')
                @error('password')
                    <x-ui.alert tone="danger" class="mt-3">{{ $message }}</x-ui.alert>
                @enderror
            @endif

            <ol class="ds-steps mt-4">
                <x-ui.step :number="1" :state="($mfaEnabled || $mfaHasSecret) ? 'done' : 'current'" title="Setup Secret">
                    <form method="POST" action="{{ route('admin.profile.mfa.setup') }}" class="mt-2">
                        @csrf
                        <x-ui.button type="submit" icon="refresh-cw" :disabled="! $mfaCanRotate">Generate / Rotate Secret</x-ui.button>
                    </form>
                    @if(! $mfaCanRotate)
                        <p class="mt-2 text-xs text-amber-700">Disable policy requirement first before rotating a currently enabled MFA secret.</p>
                    @endif
                    @if(!empty($mfaSecretPlain))
                        <div class="mt-3 space-y-2">
                            <p class="text-xs text-slate-600">Setup Secret</p>
                            <code class="block rounded border border-slate-200 bg-white px-2 py-2 text-xs break-all">{{ $mfaSecretPlain }}</code>
                            @if(!empty($mfaProvisioningUri))
                                <x-ui.button id="mfa-qr-open-btn" icon="eye">Show QR Code</x-ui.button>
                                <p class="text-xs text-slate-600">otpauth URI</p>
                                <code class="block rounded border border-slate-200 bg-white px-2 py-2 text-[11px] break-all">{{ $mfaProvisioningUri }}</code>
                            @endif
                        </div>
                    @endif
                </x-ui.step>

                @if(session('mfa_recovery_codes'))
                    <li class="ds-step" data-state="current">
                        <span class="ds-step__dot" aria-hidden="true"><x-icon name="key-round" :size="16" /></span>
                        <div class="ds-step__body">
                            <x-ui.alert tone="warning">
                                <p class="text-xs font-medium">Recovery codes (shown once). Each works one time if you lose your authenticator.</p>
                                <pre class="mt-2 text-xs font-mono">{{ implode("
", session('mfa_recovery_codes')) }}</pre>
                            </x-ui.alert>
                        </div>
                    </li>
                @endif

                <x-ui.step :number="2" :state="$mfaEnabled ? 'done' : ($mfaHasSecret ? 'current' : 'todo')" title="Enable MFA">
                    <form method="POST" action="{{ route('admin.profile.mfa.enable') }}" class="mt-2 flex flex-wrap items-start gap-2">
                        @csrf
                        <input name="code" value="{{ old('code') }}" placeholder="Enter 6-digit code" inputmode="numeric" pattern="\d{6}" maxlength="6" class="ds-input w-full sm:w-56" required>
                        <x-ui.button type="submit" variant="primary" icon="shield-check" :disabled="! $mfaHasSecret">Enable MFA</x-ui.button>
                    </form>
                    @if(! $mfaHasSecret)
                        <p class="mt-2 text-xs text-slate-600">Generate setup secret first, then enter a 6-digit authenticator code.</p>
                    @endif
                </x-ui.step>
            </ol>
        </x-ui.card>

        {{-- Only while MFA is on: with MFA off the form did nothing visible. Dangerous, so it comes last. --}}
        @if($mfaEnabled)
            <x-ui.card title="Disable MFA" icon="shield-off" class="border-red-300">
                <form method="POST" action="{{ route('admin.profile.mfa.disable') }}" class="flex flex-wrap items-start gap-2" onsubmit="return confirm('Disable MFA for your account?');">
                    @csrf
                    <input type="password" name="password" placeholder="Current password" class="ds-input w-full sm:w-64" @disabled($mfaPolicyRequired) required>
                    <x-ui.button type="submit" variant="danger" icon="shield-off" :disabled="$mfaPolicyRequired">Disable MFA</x-ui.button>
                </form>
                @if($mfaPolicyRequired)
                    <p class="mt-2 text-xs text-amber-700">Disable is blocked while global "Require MFA" policy is enabled.</p>
                @endif
            </x-ui.card>
        @endif
    </div>

    @if(!empty($mfaProvisioningUri))
        {{-- Drawn on this server: the otpauth URI holds the MFA secret and must never go to an online QR service. --}}
        <div id="mfa-qr-modal" class="fixed inset-0 z-[80] hidden items-center justify-center bg-slate-900/60 px-4">
            <div class="w-full max-w-sm rounded-2xl border border-slate-200 bg-white p-4 shadow-2xl">
                <div class="flex items-center justify-between">
                    <h4 class="text-sm font-semibold text-slate-900">Scan MFA QR Code</h4>
                    <button type="button" id="mfa-qr-close-btn" class="rounded px-2 py-1 text-slate-500 hover:bg-slate-100 hover:text-slate-800">X</button>
                </div>
                <p class="mt-1 text-xs text-slate-500">Scan with Microsoft Authenticator, Google Authenticator, or similar app.</p>
                <div class="mt-3 rounded-xl border border-slate-200 bg-slate-50 p-3 flex items-center justify-center">
                    <div id="mfa-qr-box" class="h-64 w-64 rounded bg-white border border-slate-200 p-1"><style>#mfa-qr-box svg { width: 100%; height: 100%; }</style>{!! \App\Support\QrCode::svg((string) $mfaProvisioningUri, 256) !!}</div>
                </div>
                <div class="mt-3 flex justify-end">
                    <x-ui.button id="mfa-qr-done-btn" variant="primary">Done</x-ui.button>
                </div>
            </div>
        </div>

        <script>
            (() => {
                const openBtn = document.getElementById('mfa-qr-open-btn');
                const closeBtn = document.getElementById('mfa-qr-close-btn');
                const doneBtn = document.getElementById('mfa-qr-done-btn');
                const modal = document.getElementById('mfa-qr-modal');
                if (!openBtn || !closeBtn || !doneBtn || !modal) return;

                const openModal = () => {
                    modal.classList.remove('hidden');
                    modal.classList.add('flex');
                };
                const closeModal = () => {
                    modal.classList.add('hidden');
                    modal.classList.remove('flex');
                };

                openBtn.addEventListener('click', openModal);
                closeBtn.addEventListener('click', closeModal);
                doneBtn.addEventListener('click', closeModal);
                modal.addEventListener('click', (e) => {
                    if (e.target === modal) closeModal();
                });
                document.addEventListener('keydown', (e) => {
                    if (e.key === 'Escape') closeModal();
                });
            })();
        </script>
    @endif
</x-admin-layout>

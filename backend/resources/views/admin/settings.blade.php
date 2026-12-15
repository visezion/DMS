<x-admin-layout title="Settings" heading="Configuration">
    @php
        $signatureBypassEnabled = (bool) ($signatureBypassEnabled ?? false);
        $endpointIntelligenceEnabled = (bool) ($endpointIntelligenceEnabled ?? true);
        $currentEnv = strtolower((string) old('app_env', (string) ($environmentPolicy['app_env'] ?? 'local')));
        $debugDisabled = old('disable_debug_mode', !((bool) ($environmentPolicy['app_debug'] ?? false)));
        $secureCookies = old('secure_session_cookies', (bool) ($environmentPolicy['session_secure_cookie'] ?? false));
        $httpsEnabled = str_starts_with(strtolower((string) ($httpsPolicy['app_url'] ?? '')), 'https://');
        $killSwitchEnabled = (bool) ($ops['kill_switch'] ?? false);
        $killSwitchStatus = $killSwitchEnabled ? 'Dispatch Halted' : 'Dispatch Active';
        $killSwitchModalTitle = $killSwitchEnabled ? 'Restore Command Dispatch' : 'Engage Emergency Kill Switch';
        $killSwitchModalDescription = $killSwitchEnabled
            ? 'Release the kill switch and allow new command dispatch to continue from the control plane.'
            : 'Immediately stop all new command dispatch from the control plane until an administrator explicitly restores it.';
        $killSwitchConfirmLabel = $killSwitchEnabled ? 'Restore Dispatch' : 'Engage Kill Switch';
        $killSwitchConfirmPhrase = $killSwitchEnabled ? 'RESTORE DISPATCH' : 'PAUSE DISPATCH';
        $postureWarnings = (int) $signatureBypassEnabled + (int) ! $httpsEnabled + (int) ! $debugDisabled + (int) ! $secureCookies + (int) $killSwitchEnabled;
    @endphp

    <x-ui.page-header title="Settings" description="Security and runtime controls" help="Structured controls for security, environment posture, enrollment and runtime operations." icon="settings">
        <x-ui.button variant="primary" icon="palette" :href="route('admin.settings.branding')">Open Branding</x-ui.button>
    </x-ui.page-header>

    <x-ui.hero :tone="$killSwitchEnabled ? 'danger' : ($postureWarnings > 0 ? 'warning' : 'success')" :icon="$killSwitchEnabled ? 'siren' : ($postureWarnings > 0 ? 'shield-alert' : 'shield-check')" eyebrow="Security posture" :title="$killSwitchEnabled ? 'Command dispatch is halted' : ($postureWarnings > 0 ? 'Some settings need attention' : 'Production-safe settings are on')" data-posture="{{ $postureWarnings }}">
        <div class="flex flex-wrap gap-2">
            <a class="ds-chip" href="#settings-security"><x-icon name="shield-check" :size="14" /><span>Security Controls</span></a>
            <a class="ds-chip" href="#settings-environment"><x-icon name="server" :size="14" /><span>Environment &amp; Transport</span></a>
            <a class="ds-chip" href="#settings-operations"><x-icon name="sliders-horizontal" :size="14" /><span>Operations Controls</span></a>
            <a class="ds-chip" href="#settings-enrollment"><x-icon name="laptop" :size="14" /><span>Enrollment</span></a>
            <a class="ds-chip" data-tone="danger" href="#settings-emergency"><x-icon name="siren" :size="14" /><span>Emergency Kill Switch</span></a>
        </div>
    </x-ui.hero>

    <section class="ds-stats">
        <x-ui.stat label="Signature Bypass" :value="$signatureBypassEnabled ? 'Enabled' : 'Disabled'" icon="shield-alert" :tone="$signatureBypassEnabled ? 'warning' : null" />
        <x-ui.stat label="Endpoint Intelligence" :value="$endpointIntelligenceEnabled ? 'Enabled' : 'Disabled'" icon="activity" />
        <x-ui.stat label="APP URL TLS" :value="$httpsEnabled ? 'HTTPS' : 'Needs HTTPS'" icon="lock" :tone="$httpsEnabled ? null : 'warning'" />
        <x-ui.stat label="Debug Mode" :value="$debugDisabled ? 'Disabled' : 'Enabled'" icon="wrench" :tone="$debugDisabled ? null : 'warning'" />
        <x-ui.stat label="Session Cookie" :value="$secureCookies ? 'Secure' : 'Insecure'" icon="key-round" :tone="$secureCookies ? null : 'warning'" />
    </section>

    <section class="mt-4 grid gap-4 xl:grid-cols-2">
        <x-ui.card id="settings-security" title="Security Controls" icon="shield-check" description="Restrict dangerous behaviors and keep production-safe defaults.">
            <div class="space-y-4">
                <form method="POST" action="{{ route('admin.settings.endpoint-intelligence') }}" class="rounded-xl border border-slate-200 bg-slate-50/40 p-3">
                    @csrf
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-medium text-slate-900">Endpoint Intelligence</p>
                            <p class="mt-1 text-xs text-slate-600">Master switch for Fleet Health, Risk Dashboard, Incidents, Assistant, Remediation, Approvals, Action History, and Autonomy.</p>
                        </div>
                        <label class="inline-flex items-center gap-2 text-sm">
                            <input type="hidden" name="endpoint_intelligence_enabled" value="0">
                            <input type="checkbox" name="endpoint_intelligence_enabled" value="1" {{ $endpointIntelligenceEnabled ? 'checked' : '' }} class="rounded border-slate-300">
                            Enable
                        </label>
                    </div>
                    <p class="mt-3 text-xs text-slate-500">When disabled, Endpoint Intelligence navigation is hidden and direct intelligence routes redirect back to the admin overview.</p>
                    <div class="mt-3 flex justify-end">
                        <x-ui.button variant="secondary" type="submit" icon="save">Save Endpoint Intelligence</x-ui.button>
                    </div>
                </form>

                <form method="POST" action="{{ route('admin.settings.auth-policy') }}" class="rounded-xl border border-slate-200 bg-slate-50/40 p-3">
                    @csrf
                    <p class="text-sm font-medium text-slate-900">Harden Login Lockout Policy</p>
                    <p class="mt-1 text-xs text-slate-600">Limits repeated failures and forces lockout windows per email + IP.</p>
                    <label class="mt-3 inline-flex items-center gap-2 text-sm text-slate-700">
                        <input type="hidden" name="require_mfa" value="0">
                        <input type="checkbox" name="require_mfa" value="1" @checked((bool) ($authPolicy['require_mfa'] ?? false)) class="rounded border-slate-300">
                        Enforce admin MFA (require MFA for all admin logins)
                    </label>
                    <label class="mt-2 inline-flex items-center gap-2 text-sm text-slate-700">
                        <input type="hidden" name="verify_new_context" value="0">
                        <input type="checkbox" name="verify_new_context" value="1" @checked((bool) ($authPolicy['verify_new_context'] ?? false)) class="rounded border-slate-300">
                        Verify new IP/device context (blocks non-MFA accounts on unfamiliar sign-ins)
                    </label>
                    <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="ds-label">Max Login Attempts</label>
                            <input name="max_login_attempts" type="number" min="1" max="20" value="{{ (int) ($authPolicy['max_login_attempts'] ?? 5) }}" class="ds-input mt-1 w-full" />
                        </div>
                        <div>
                            <label class="ds-label">Lockout Minutes</label>
                            <input name="lockout_minutes" type="number" min="1" max="1440" value="{{ (int) ($authPolicy['lockout_minutes'] ?? 15) }}" class="ds-input mt-1 w-full" />
                        </div>
                    </div>
                    <div class="mt-3 flex justify-end">
                        <x-ui.button variant="secondary" type="submit" icon="save">Save Lockout Policy</x-ui.button>
                    </div>
                </form>
            </div>
        </x-ui.card>

        <x-ui.card id="settings-environment" title="Environment & Transport" icon="server" description="Control TLS URL policy, deployment mode, debug posture, and secure cookie behavior.">
            <div class="space-y-4">
                <form method="POST" action="{{ route('admin.settings.https-app-url') }}" class="rounded-xl border border-slate-200 bg-slate-50/40 p-3">
                    @csrf
                    <p class="text-sm font-medium text-slate-900">Enforce HTTPS App URL</p>
                    <p class="mt-1 text-xs text-slate-600">Set <span class="font-mono">APP_URL</span> to HTTPS and optionally enforce secure cookie mode.</p>
                    <div class="mt-3">
                        <label class="ds-label">Application address (HTTPS)</label>
                        <input name="app_url" type="url" required value="{{ old('app_url', (string) ($httpsPolicy['app_url'] ?? '')) }}" placeholder="https://your-domain.example" class="ds-input mt-1 w-full" />
                    </div>
                    <label class="mt-3 inline-flex items-center gap-2 text-sm">
                        <input type="checkbox" name="enforce_secure_cookie" value="1" {{ old('enforce_secure_cookie', (bool) ($httpsPolicy['session_secure_cookie'] ?? false)) ? 'checked' : '' }} class="rounded border-slate-300">
                        Also set SESSION_SECURE_COOKIE=true
                    </label>
                    @error('https_app_url')
                        <p class="mt-2 text-xs font-medium text-red-700" role="alert" data-https-error>{{ $message }}</p>
                    @enderror
                    <div class="mt-3 flex justify-end">
                        <x-ui.button variant="secondary" type="submit" icon="save">Save HTTPS Policy</x-ui.button>
                    </div>
                </form>

                <form method="POST" action="{{ route('admin.settings.environment-posture') }}" class="rounded-xl border border-slate-200 bg-slate-50/40 p-3">
                    @csrf
                    <p class="text-sm font-medium text-slate-900">Environment Posture</p>
                    <p class="mt-1 text-xs text-slate-600">Keep production-safe runtime profile with secure diagnostics and session controls.</p>
                    <div class="mt-3">
                        <label class="ds-label">Environment</label>
                        <select name="app_env" class="ds-input mt-1 w-full">
                            <option value="production" @selected($currentEnv === 'production')>Production</option>
                            <option value="staging" @selected($currentEnv === 'staging')>Staging</option>
                            <option value="local" @selected($currentEnv === 'local')>Local</option>
                            <option value="testing" @selected($currentEnv === 'testing')>Testing</option>
                        </select>
                    </div>
                    <div class="mt-3 flex flex-col gap-2">
                        <label class="flex items-center gap-2 text-sm">
                            <input type="hidden" name="disable_debug_mode" value="0">
                            <input type="checkbox" name="disable_debug_mode" value="1" {{ $debugDisabled ? 'checked' : '' }} class="rounded border-slate-300">
                            Disable debug mode
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input type="hidden" name="secure_session_cookies" value="0">
                            <input type="checkbox" name="secure_session_cookies" value="1" {{ $secureCookies ? 'checked' : '' }} class="rounded border-slate-300">
                            Use secure session cookies
                        </label>
                    </div>
                    <div class="mt-3 flex justify-end">
                        <x-ui.button variant="secondary" type="submit" icon="save">Save Environment Posture</x-ui.button>
                    </div>
                </form>
            </div>
        </x-ui.card>
    </section>

    <section class="mt-4 grid gap-4 xl:grid-cols-3">
        <x-ui.card id="settings-operations" class="xl:col-span-2" title="Operations Controls" icon="sliders-horizontal" description="Tune dispatch safety, retries, script allowlist, and package URL mode.">
            <form method="POST" action="{{ route('admin.ops.update') }}" class="grid gap-3 md:grid-cols-2">
                @csrf
                <div>
                    <label class="ds-label">Max Retries</label>
                    <input name="max_retries" type="number" min="0" max="10" value="{{ $ops['max_retries'] ?? 3 }}" class="ds-input mt-1 w-full" />
                </div>
                <div>
                    <label class="ds-label">Base Backoff (Seconds)</label>
                    <input name="base_backoff_seconds" type="number" min="5" max="1800" value="{{ $ops['base_backoff_seconds'] ?? 30 }}" class="ds-input mt-1 w-full" />
                </div>
                <div class="md:col-span-2">
                    <label class="ds-label">Allowed Script SHA256 (One Per Line)</label>
                    <textarea name="allowed_script_hashes" class="ds-input mt-1 min-h-28 w-full font-mono text-xs">{{ old('allowed_script_hashes', implode("\n", $ops['allowed_script_hashes'] ?? [])) }}</textarea>
                </div>
                <label class="flex items-center gap-2 text-sm text-slate-700 md:col-span-2">
                    <input type="checkbox" name="auto_allow_run_command_hashes" value="1" @checked(($ops['auto_allow_run_command_hashes'] ?? false))>
                    Auto-allow new run_command script hashes (generated from payload.script)
                </label>
                <label class="flex items-center gap-2 text-sm text-slate-700 md:col-span-2">
                    <input type="checkbox" name="delete_cleanup_before_uninstall" value="1" @checked(($ops['delete_cleanup_before_uninstall'] ?? false))>
                    On device delete: remove assigned policies and uninstall packages before uninstalling agent
                </label>
                <div class="md:col-span-2">
                    <label class="ds-label">Package Download URL Mode</label>
                    <select name="package_download_url_mode" class="ds-input mt-1 w-full">
                        <option value="public" @selected(($ops['package_download_url_mode'] ?? 'public') === 'public')>Public (stable URL for uploaded files)</option>
                        <option value="signed" @selected(($ops['package_download_url_mode'] ?? 'public') === 'signed')>Signed (expires by deploy window)</option>
                    </select>
                    <p class="mt-1 text-xs text-slate-500">External source URLs always use their original URL.</p>
                </div>
                <div class="md:col-span-2 flex justify-end">
                    <x-ui.button variant="primary" type="submit" icon="save">Save Ops Settings</x-ui.button>
                </div>
            </form>
        </x-ui.card>

        <x-ui.card id="settings-enrollment" title="Enrollment" icon="laptop" description="Generate enrollment tokens for onboarding devices.">
            <form method="POST" action="{{ route('admin.devices.enrollment-token') }}" class="space-y-3">
                @csrf
                <div>
                    <label class="ds-label">Expires (hours)</label>
                    <input name="expires_hours" type="number" min="1" max="720" value="24" class="ds-input mt-1 w-full" />
                </div>
                <x-ui.button variant="primary" type="submit" icon="key-round" class="w-full justify-center">Generate Token</x-ui.button>
            </form>
        </x-ui.card>
    </section>

    <x-ui.card id="settings-emergency" class="mt-4 !border-red-300" title="Emergency Kill Switch" icon="siren" description="Use this control to immediately halt or restore new command dispatch with password + phrase confirmation.">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <x-ui.badge :tone="$killSwitchEnabled ? 'danger' : 'success'" :icon="$killSwitchEnabled ? 'ban' : 'circle-check'" :label="$killSwitchStatus" />
            <button
                type="button"
                class="ds-btn {{ $killSwitchEnabled ? 'ds-btn--secondary' : 'ds-btn--danger' }}"
                data-kill-switch-trigger="1"
                data-kill-switch-enabled="{{ $killSwitchEnabled ? '0' : '1' }}"
                data-kill-switch-title="{{ $killSwitchModalTitle }}"
                data-kill-switch-description="{{ $killSwitchModalDescription }}"
                data-kill-switch-confirm="{{ $killSwitchConfirmLabel }}"
                data-kill-switch-phrase="{{ $killSwitchConfirmPhrase }}"
            >
                <x-icon name="siren" :size="16" /><span>{{ $killSwitchEnabled ? 'Restore Dispatch' : 'Engage Kill Switch' }}</span>
            </button>
        </div>
    </x-ui.card>

    <datalist id="policy-category-options">
        @foreach(($policyCategories ?? []) as $cat)
            <option value="{{ $cat }}"></option>
        @endforeach
    </datalist>
</x-admin-layout>

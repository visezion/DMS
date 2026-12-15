@php
    use App\Support\Protection\ProtectionFormat;

    $password = $settings['local_password'];
    $editable = $can['manage'];
    $val = fn (string $key) => old($key, $settings[$key]);
    $passwordErrors = $errors->getBag('password');
@endphp
<x-protection.page title="Protection settings" description="Limits, warnings and PC password" help="Limits and warning levels, and the local password PCs ask for before someone at the keyboard can change protection.">
    <x-ui.hero :tone="$password['configured'] ? 'success' : 'warning'" :icon="$password['configured'] ? 'key-round' : 'lock-keyhole'" eyebrow="Local password" :title="$password['configured'] ? 'PCs ask for a password before protection changes' : 'PCs do not ask for a password yet'" data-settings-hero="{{ $password['configured'] ? 'set' : 'not-set' }}">
        <div class="flex flex-wrap items-center gap-2">
            <x-ui.badge :tone="$password['configured'] ? 'success' : 'warning'" :label="$password['configured'] ? 'Password set' : 'No password'" />
            <a href="#console-password" class="ds-btn ds-btn--secondary">{{ $password['configured'] ? 'Change the password' : 'Set a password' }}</a>
        </div>
    </x-ui.hero>

    <form method="POST" action="{{ route('admin.protection.settings.update') }}" class="space-y-5">
        @csrf
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <x-ui.section title="Limits and thresholds" icon="settings" />
            @unless ($editable)<p class="mt-1 text-xs text-slate-500">You can see these values. Changing them needs the protection.manage permission.</p>@endunless
            <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <div>
                    <label for="st-offline" class="pr-label">Offline after (minutes, 1-1440)</label>
                    <input id="st-offline" type="number" name="offline_after_minutes" min="1" max="1440" value="{{ $val('offline_after_minutes') }}" class="pr-field" @disabled(! $editable) required>
                    <p class="pr-hint">A device that has not checked in for longer is shown as Offline, whatever it last reported.</p>
                    @error('offline_after_minutes')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="st-expiry" class="pr-label">Command expiry (minutes, 5-10080)</label>
                    <input id="st-expiry" type="number" name="default_command_expiry_minutes" min="5" max="10080" value="{{ $val('default_command_expiry_minutes') }}" class="pr-field" @disabled(! $editable) required>
                    <p class="pr-hint">How long a device has to pick a command up before it expires. Approved commands count from the approval.</p>
                    @error('default_command_expiry_minutes')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="st-concurrency" class="pr-label">Maintenance at once (1-500)</label>
                    <input id="st-concurrency" type="number" name="max_maintenance_concurrency" min="1" max="500" value="{{ $val('max_maintenance_concurrency') }}" class="pr-field" @disabled(! $editable) required>
                    <p class="pr-hint">Fleet-wide limit of devices in a maintenance window at the same time, across all schedules.</p>
                    @error('max_maintenance_concurrency')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="st-codes" class="pr-label">Recovery codes per device per hour (1-100)</label>
                    <input id="st-codes" type="number" name="recovery_max_codes_per_device_per_hour" min="1" max="100" value="{{ $val('recovery_max_codes_per_device_per_hour') }}" class="pr-field" @disabled(! $editable) required>
                    @error('recovery_max_codes_per_device_per_hour')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="st-retention" class="pr-label">Keep events for (days, 7-3650)</label>
                    <input id="st-retention" type="number" name="event_retention_days" min="7" max="3650" value="{{ $val('event_retention_days') }}" class="pr-field" @disabled(! $editable) required>
                    <p class="pr-hint">A daily job deletes older events and finished maintenance runs. Commands and the audit log are kept.</p>
                    @error('event_retention_days')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="st-base" class="pr-label">Artifact base URL (optional)</label>
                    <input id="st-base" type="url" name="artifact_base_url" value="{{ old('artifact_base_url', $settings['artifact_base_url'] ?? '') }}" maxlength="255" placeholder="http://dms.example.com" class="pr-field" @disabled(! $editable)>
                    <p class="pr-hint">Where devices download engine and package files from. It must be reachable from the client PCs: a link that points at localhost is refused.</p>
                    @error('artifact_base_url')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
            </div>
            @if ($editable)<div class="mt-4"><button type="submit" class="pr-btn pr-btn-primary">Save settings</button></div>@endif
        </section>
    </form>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="console-password">
        <x-ui.section title="Local console password" icon="key-round" />
        <p class="mt-1 text-sm text-slate-600">When a device has a console password, a person at the keyboard must enter it (or a recovery code) before they can change protection locally. The server stores only a salted PBKDF2 hash and sends that hash to devices; the password itself is never kept, shown, logged or sent.</p>

        <div class="mt-4 rounded-xl border p-3 text-sm {{ $password['configured'] ? 'border-emerald-200 bg-emerald-50 text-emerald-950' : 'border-amber-200 bg-amber-50 text-amber-950' }}" data-password-status="{{ $password['configured'] ? 'configured' : 'not-configured' }}">
            @if ($password['configured'])
                <p class="font-semibold">A console password is stored on the server.</p>
                <p class="text-xs">{{ number_format($password['iterations']) }} PBKDF2 iterations · set {{ ProtectionFormat::dateTime($password['set_at']) }}@if ($passwordSetBy) by {{ $passwordSetBy }}@endif. Devices keep the hash they already received until you push this one.</p>
            @else
                <p class="font-semibold">No console password is stored.</p>
                <p class="text-xs">Devices without a password let any local administrator change protection (the engine's pipe is already closed to standard users).</p>
            @endif
        </div>

        @if ($editable)
            <form method="POST" action="{{ route('admin.protection.settings.password') }}" class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-[1fr,1fr,auto]" autocomplete="off">
                @csrf
                <div>
                    <label for="cp-password" class="pr-label">{{ $password['configured'] ? 'New password' : 'Password' }} ({{ $passwordMinLength }}-{{ $passwordMaxLength }} characters, no leading or trailing space)</label>
                    <input id="cp-password" type="password" name="password" autocomplete="new-password" minlength="{{ $passwordMinLength }}" maxlength="{{ $passwordMaxLength }}" class="pr-field" required>
                    @if ($passwordErrors->has('password'))<p class="pr-error">{{ $passwordErrors->first('password') }}</p>@endif
                </div>
                <div>
                    <label for="cp-confirm" class="pr-label">Repeat the password</label>
                    <input id="cp-confirm" type="password" name="password_confirmation" autocomplete="new-password" minlength="{{ $passwordMinLength }}" maxlength="{{ $passwordMaxLength }}" class="pr-field" required>
                    @if ($passwordErrors->has('password_confirmation'))<p class="pr-error">{{ $passwordErrors->first('password_confirmation') }}</p>@endif
                </div>
                <div class="flex items-end"><button type="submit" class="pr-btn pr-btn-primary">Save password</button></div>
            </form>

            @if ($password['configured'])
                <div class="mt-5 grid gap-4 xl:grid-cols-[1.4fr,0.6fr]">
                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                        <p class="text-sm font-semibold text-slate-800">Push the stored password to devices</p>
                        <p class="mt-1 text-xs text-slate-500">Sends the hash to the devices you choose in a signed job. Devices without the engine are skipped. You review the exact devices first.</p>
                        <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="mt-3 space-y-3">
                            @csrf
                            <input type="hidden" name="op" value="set_local_password">
                            <input type="hidden" name="return_to" value="{{ url()->full() }}">
                            @include('admin.protection.partials.target-picker', ['pickerId' => 'pw', 'groups' => $groups])
                            <button type="submit" class="pr-btn pr-btn-caution">Review push</button>
                        </form>
                    </div>
                    <div class="rounded-xl border bg-slate-50 p-4" style="border-color: var(--ds-danger-bd)">
                        <p class="flex items-center gap-1.5 text-sm font-semibold text-slate-800"><x-icon name="triangle-alert" :size="16" /><span>Remove the stored password</span></p>
                        <p class="mt-1 text-xs text-slate-500">Deletes the hash from the server only. Devices that already received it keep it.</p>
                        <form method="POST" action="{{ route('admin.protection.settings.password.clear') }}" class="mt-3" onsubmit="return confirm('Remove the stored console password from the server? Devices keep the hash they already received.');">
                            @csrf @method('DELETE')
                            <button type="submit" class="pr-btn pr-btn-danger">Remove password</button>
                        </form>
                    </div>
                </div>
            @endif
        @else
            <p class="mt-3 text-xs text-slate-500">Setting or pushing the password needs the protection.manage permission.</p>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <x-ui.section title="Operating notes" icon="list-checks" />
        <ul class="mt-3 list-disc space-y-1 pl-5 text-sm text-slate-700">
            <li>Run <span class="pr-mono">php artisan migrate</span> after updating: the module adds its own tables and permissions.</li>
            <li>Maintenance schedules need the Laravel scheduler: a cron job or Task Scheduler entry that runs <span class="pr-mono">php artisan schedule:run</span> every minute.</li>
            <li>The native kernel driver is test-signed and lab only. It loads only on devices with Windows test signing turned on. It ships inside engine releases, which are managed under Engine &amp; Driver Releases. A production build needs an <strong>attestation-signed</strong> driver (EV code-signing certificate and Microsoft Partner Center); until then do not deploy it to devices you cannot put in test-signing mode.</li>
            <li><span>The native driver can protect the system volume C: when the device reports that it supports this.</span> <span>The engine prepares C: itself while it is thawed: it moves or disables the paging file and turns off hibernation, Fast Startup, System Restore and scheduled defragmentation.</span> <span>It also removes any dedicated dump file and sets the driver to start at boot.</span> <span>Then it asks for a restart before the first freeze.</span> <span>While any of these items is still in effect, the engine refuses to freeze C: and the device shows that its system volume is not ready.</span> <span>A disk overlay (4096 MiB by default for C:), persistent spaces (only while the host volume is thawed) and a next-boot mode for each volume are also available.</span> <span>Check each device on its detail page: readiness checklist, state space and control block status.</span></li>
            <li data-provider-model>Provider model: choose one of two providers per policy. <strong>DMS Native Protection</strong> (experimental) <span class="text-[11px] text-slate-400" translate="no">vhdx</span> is the choice for Windows Pro: Windows boots from a protected VHDX baseline plus a disposable differencing child, using only Microsoft-signed boot components. It is <strong>pending validation and not production-ready</strong>, protects C: only in this version, and <strong>BitLocker is not available with it</strong>. <strong>Microsoft UWF</strong> (optional) <span class="text-[11px] text-slate-400" translate="no">uwf</span> works only on editions that include it (Enterprise, Education, IoT). Provider ids in stored policies and reports never change.</li>
            <li>Native device problems to watch: <span>the volume layout no longer matches the disk (rebuild it while thawed)</span> <span class="text-[11px] text-slate-400" translate="no">layout_moved</span> and <span>the engine state disk did not attach</span> <span class="text-[11px] text-slate-400" translate="no">state_space_unavailable</span>. Both are critical and show the device as Error. Recovery of a machine that no longer boots is in the freeze recovery guide (WinRE: remove <span class="pr-mono">DmsFreezeFlt</span> from the volume's UpperFilters or set its start type to 4).</li>
        </ul>
    </section>
</x-protection.page>

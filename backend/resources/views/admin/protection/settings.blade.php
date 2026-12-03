@php
    use App\Support\Protection\ProtectionFormat;

    $password = $settings['local_password'];
    $editable = $can['manage'];
    $val = fn (string $key) => old($key, $settings[$key]);
    $passwordErrors = $errors->getBag('password');
@endphp
<x-protection.page title="Protection settings" description="Limits, warnings and PC password" help="Limits and warning levels, and the local password PCs ask for before someone at the keyboard can change protection.">
    <form method="POST" action="{{ route('admin.protection.settings.update') }}" class="space-y-5">
        @csrf
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="font-semibold text-slate-900">Limits and thresholds</h3>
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
                    <input id="st-base" type="url" name="artifact_base_url" value="{{ old('artifact_base_url', $settings['artifact_base_url'] ?? '') }}" maxlength="255" placeholder="http://dms.school.example" class="pr-field" @disabled(! $editable)>
                    <p class="pr-hint">Where devices download engine and package files from. It must be reachable from the client PCs: a link that points at localhost is refused.</p>
                    @error('artifact_base_url')<p class="pr-error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2 xl:col-span-3">
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="require_distinct_approver" value="1" class="mt-1 rounded border-slate-300" @checked(old('require_distinct_approver', $settings['require_distinct_approver'])) @disabled(! $editable)><span>A second person must approve: whoever asks for an action that needs approval (installing or removing DMS Native Protection, an engine uninstall, an emergency recovery code) cannot approve their own request. Leave off when one administrator runs DMS.</span></label>
                </div>
            </div>
            @if ($editable)<div class="mt-4"><button type="submit" class="pr-btn pr-btn-primary">Save settings</button></div>@endif
        </section>
    </form>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="console-password">
        <h3 class="font-semibold text-slate-900">Local console password</h3>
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
                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                        <p class="text-sm font-semibold text-slate-800">Remove the stored password</p>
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
        <h3 class="font-semibold text-slate-900">Operating notes</h3>
        <ul class="mt-3 list-disc space-y-1 pl-5 text-sm text-slate-700">
            <li>Run <span class="pr-mono">php artisan migrate</span> after updating: the module adds its own tables and permissions.</li>
            <li>Maintenance schedules need the Laravel scheduler: a cron job or Task Scheduler entry that runs <span class="pr-mono">php artisan schedule:run</span> every minute.</li>
            <li>The native kernel driver is test-signed and lab only. It loads only on devices with Windows test signing turned on. It ships inside engine releases, which are managed under Engine &amp; Driver Releases. A production build needs an <strong>attestation-signed</strong> driver (EV code-signing certificate and Microsoft Partner Center); until then do not deploy it to devices you cannot put in test-signing mode.</li>
            <li>Phase 6 (driver protocol 3): the native driver can protect the <strong>system volume C:</strong> when the device reports the <span class="pr-mono">system_volume</span> capability. The engine prepares C: itself in a thawed session (paging file moved or disabled, hibernation, Fast Startup, System Restore and scheduled defragmentation off, no dedicated dump file, driver start type boot) and asks for a <strong>restart</strong> before the first freeze; it refuses to freeze C: while any item is still in effect (<span class="pr-mono">system_volume_not_ready</span>). A disk overlay (default 4096 MiB for C:), persistent spaces (host volume thawed only) and a per-volume next-boot mode kept in the driver control block are also available. Check each device on its detail page: readiness checklist, state space, control block status.</li>
            <li data-provider-model>Provider model: DMS Freeze supports several protection providers, chosen per policy or per volume change. <strong>DMS Native Protection</strong> (<span class="pr-mono">vhdx</span>, experimental) is the certificate-free provider and the primary candidate: Windows boots from a protected VHDX baseline plus a disposable differencing child, using only Microsoft-signed boot components. It is <strong>pending validation and not production-ready</strong>, protects C: only in this version, and <strong>BitLocker is not available with it</strong>. <strong>DMS Kernel Protection</strong> (<span class="pr-mono">native</span>, research) needs a driver signature; <strong>Microsoft UWF</strong> (<span class="pr-mono">uwf</span>, optional) works only on editions that include it; <strong>DMS Recovery</strong> (<span class="pr-mono">recovery</span>, experimental) is planned for later. <em>auto</em> lets the device decide. Provider ids in stored policies and reports never change.</li>
            <li>Native device problems to watch: <span class="pr-mono">layout_moved</span> (the volume layout no longer matches the disk; rebuild it while thawed) and <span class="pr-mono">state_space_unavailable</span> (the engine state disk did not attach). Both are critical and show the device as Error. Recovery of a machine that no longer boots is in the freeze recovery guide (WinRE: remove <span class="pr-mono">DmsFreezeFlt</span> from the volume's UpperFilters or set its start type to 4).</li>
        </ul>
    </section>
</x-protection.page>

<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h3 class="font-semibold text-slate-900">Volume setting</h3>
    <div class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <div>
            <label for="cv-provider" class="pr-label">Provider</label>
            <select id="cv-provider" name="provider" class="pr-field">
                @foreach (\App\Support\Protection\ProtectionProviders::options() as $option)
                    <option value="{{ $option['value'] }}" @selected(($v['provider'] ?? 'auto') === $option['value']) @disabled($option['disabled'])>{{ $option['label'] }}@if ($option['value'] === 'native') - secondary volumes, C: with a capable driver @endif @if ($option['hint']) ({{ $option['hint'] }}) @endif</option>
                @endforeach
            </select>
            @error('provider')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="cv-volume" class="pr-label">Volume</label>
            <input id="cv-volume" type="text" name="volume" value="{{ $v['volume'] ?? 'C:' }}" maxlength="2" pattern="[A-Za-z]:" class="pr-field pr-mono" required>
            @error('volume')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="cv-protect" class="pr-label">Restore-on-restart</label>
            <select id="cv-protect" name="protect" class="pr-field"><option value="1" @selected((string) $v['protect'] === '1')>Turn on</option><option value="0" @selected((string) $v['protect'] === '0')>Turn off</option></select>
            @error('protect')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="cv-type" class="pr-label">Overlay type</label>
            <select id="cv-type" name="overlay_type" class="pr-field"><option value="">unchanged</option><option value="disk" @selected(($v['overlay_type'] ?? '') === 'disk')>disk (UWF, or native with a disk overlay driver)</option><option value="ram" @selected(($v['overlay_type'] ?? '') === 'ram')>ram</option></select>
            @error('overlay_type')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="cv-max" class="pr-label">Overlay size, MB (128-1048576; native C: default 4096)</label>
            <input id="cv-max" type="number" name="overlay_max_mb" min="128" max="1048576" value="{{ $v['overlay_max_mb'] ?? '' }}" placeholder="unchanged" class="pr-field">
            @error('overlay_max_mb')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="cv-warn" class="pr-label">Warning at, MB</label>
            <input id="cv-warn" type="number" name="overlay_warning_mb" min="64" max="1048576" value="{{ $v['overlay_warning_mb'] ?? '' }}" placeholder="unchanged" class="pr-field">
            @error('overlay_warning_mb')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="cv-crit" class="pr-label">Critical at, MB</label>
            <input id="cv-crit" type="number" name="overlay_critical_mb" min="64" max="1048576" value="{{ $v['overlay_critical_mb'] ?? '' }}" placeholder="unchanged" class="pr-field">
            @error('overlay_critical_mb')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
    </div>
    <p class="pr-hint" data-native-hint>Native driver: C: only when the driver can protect the system volume and the system is ready (the engine prepares it and asks for a restart), RAM or disk overlay (a disk overlay needs a driver that supports it; 4096 MiB is the default for C:), one overlay budget split evenly across the protected volumes (16 MiB to 16 GiB each), no exclusions, changes take effect at the next restart. Persistent spaces are configured on their own page and need the host volume thawed.</p>
    <div class="mt-3">@include('admin.protection.partials.provider-notice')</div>
    @if (! empty($nativeAdvice))<div class="mt-3">@include('admin.protection.partials.native-advice', ['advice' => $nativeAdvice, 'scope' => 'volume'])</div>@endif
    <p class="pr-hint">Only the setting above is sent. The warning threshold must be lower than the critical one, and neither may exceed the size. A device refuses an overlay change while its filter is active in the current session (state_conflict).</p>
</section>

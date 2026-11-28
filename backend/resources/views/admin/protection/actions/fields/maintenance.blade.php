<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h3 class="font-semibold text-slate-900">Maintenance window</h3>
    <div class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <div>
            <label for="mt-duration" class="pr-label">Window length (minutes, 15-1440)</label>
            <input id="mt-duration" type="number" name="duration_minutes" min="15" max="1440" value="{{ $v['duration_minutes'] }}" class="pr-field" required>
            <p class="pr-hint">The engine owns this deadline: when it passes, the previous mode is re-requested for the next boot even if this server is gone.</p>
            @error('duration_minutes')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="mt-delay" class="pr-label">Restart delay (seconds, 0-3600)</label>
            <input id="mt-delay" type="number" name="restart_delay_seconds" min="0" max="3600" value="{{ $v['restart_delay_seconds'] }}" class="pr-field">
            @error('restart_delay_seconds')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div class="space-y-2">
            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="require_no_users" value="1" class="mt-1 rounded border-slate-300" @checked(! empty($v['require_no_users']))><span>Only start when nobody is signed in</span></label>
            <label class="flex items-start gap-2 text-sm text-slate-400"><input type="checkbox" disabled class="mt-1 rounded border-slate-300"><span>Lock users out: not supported in this engine build, so it is never requested.</span></label>
        </div>
        <div class="sm:col-span-2">
            <label for="mt-notify-title" class="pr-label">Message title shown before the restart (optional)</label>
            <input id="mt-notify-title" type="text" name="maintenance_notify_title" maxlength="120" value="{{ $v['maintenance_notify_title'] }}" class="pr-field">
            @error('maintenance_notify_title')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label for="mt-notify-message" class="pr-label">Message text (optional)</label>
            <input id="mt-notify-message" type="text" name="maintenance_notify_message" maxlength="500" value="{{ $v['maintenance_notify_message'] }}" class="pr-field">
            @error('maintenance_notify_message')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
    </div>
</section>

@include('admin.protection.partials.maintenance-tasks', ['v' => $v, 'packageOptions' => $packageOptions])

<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <label for="mt-base" class="pr-label">Download base URL override (optional)</label>
    <input id="mt-base" type="url" name="public_base_url" maxlength="255" value="{{ $v['public_base_url'] }}" placeholder="{{ $artifactBase }}" class="pr-field">
    <p class="pr-hint">Package files are downloaded with signed links built on this address. Default: <span class="pr-mono">{{ $artifactBase }}</span>.</p>
    @if ($artifactBaseLocal)
        <p class="mt-1 rounded-lg border border-rose-300 bg-rose-50 p-2 text-xs text-rose-900">That default points at localhost, which client PCs cannot reach: tasks that download a package would fail. Enter a LAN address or DNS name here, or set the artifact base URL in Protection Settings.</p>
    @endif
    @error('public_base_url')<p class="pr-error">{{ $message }}</p>@enderror
</section>

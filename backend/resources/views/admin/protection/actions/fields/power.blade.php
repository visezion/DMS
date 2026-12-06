<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h3 class="font-semibold text-slate-900">{{ $op->label }}</h3>
    <div class="mt-3 grid gap-3 sm:grid-cols-2">
        <div>
            <label for="pw-delay" class="pr-label">Warning time (seconds, 0-3600)</label>
            <input id="pw-delay" type="number" name="power_delay" min="0" max="3600" value="{{ $v['power_delay'] }}" class="pr-field">
            @error('power_delay')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="pw-message" class="pr-label">Message shown to the user</label>
            <input id="pw-message" type="text" name="power_message" maxlength="500" value="{{ $v['power_message'] }}" class="pr-field">
            @error('power_message')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="only_if_no_users" value="1" class="mt-1 rounded border-slate-300" @checked(! empty($v['only_if_no_users']))><span>Only when nobody is signed in</span></label>
        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="force" value="1" class="mt-1 rounded border-slate-300" @checked(! empty($v['force']))><span>Force applications to close (unsaved work is lost)</span></label>
    </div>
</section>

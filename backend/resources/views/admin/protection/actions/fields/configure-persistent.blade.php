<section class="rounded-2xl border border-amber-300 bg-amber-50 p-5 shadow-sm">
    <h3 class="font-semibold text-amber-950">Persistent spaces</h3>
    <p class="mt-1 text-sm text-amber-950">The current engine build refuses any non-empty list of persistent spaces with <span class="pr-mono">provider_unavailable</span>. Removing all of them is accepted.</p>
    <div class="mt-3 grid gap-3 sm:grid-cols-2">
        <div>
            <label for="cps-mode" class="pr-label">Request</label>
            <select id="cps-mode" name="ps_mode" class="pr-field"><option value="set" @selected(($v['ps_mode'] ?? 'set') === 'set')>Create the space below</option><option value="clear" @selected(($v['ps_mode'] ?? 'set') === 'clear')>Remove all persistent spaces</option></select>
            @error('ps_mode')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="cps-label" class="pr-label">Label (needed when creating)</label>
            <input id="cps-label" type="text" name="ps_label" maxlength="64" value="{{ $v['ps_label'] ?? '' }}" class="pr-field">
            @error('ps_label')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="cps-letter" class="pr-label">Drive letter (optional, not C:)</label>
            <input id="cps-letter" type="text" name="ps_drive_letter" maxlength="2" pattern="[A-Za-z]:" value="{{ $v['ps_drive_letter'] ?? '' }}" class="pr-field pr-mono">
            @error('ps_drive_letter')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="cps-size" class="pr-label">Size, MB (optional)</label>
            <input id="cps-size" type="number" name="ps_size_mb" min="1" value="{{ $v['ps_size_mb'] ?? '' }}" class="pr-field">
            @error('ps_size_mb')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="ps_hidden" value="1" class="rounded border-slate-300" @checked(! empty($v['ps_hidden']))> Hidden from users</label>
    </div>
</section>

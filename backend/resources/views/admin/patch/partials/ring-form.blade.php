@php
    // After a refused save the form that was sent keeps what was typed (a ring form is told apart by its key); the others show the saved ring.
    $ringKey = $ring->id ?? 'new';
    $useOld = old('_ring_key') === $ringKey;
    $val = fn (string $field, $default) => $useOld ? old($field, $default) : $default;
    $flag = fn (string $field, bool $default) => $useOld ? old($field) !== null : $default;
    $oldList = fn (string $field, array $default): array => $useOld ? (array) old($field, []) : $default;
@endphp
<form method="post" action="{{ $action }}" class="mt-3 grid gap-3 md:grid-cols-2" data-ring-form>
    @csrf
    <input type="hidden" name="_ring_key" value="{{ $ringKey }}">
    <label class="text-xs text-slate-600">Name<input class="pr-field w-full" name="name" value="{{ $val('name', $ring->name ?? '') }}" required maxlength="80"></label>
    <label class="text-xs text-slate-600">Type
        <select name="kind" class="pr-field w-full">@foreach ($kinds as $k => $label)<option value="{{ $k }}" @selected($val('kind', $ring->kind ?? 'broad') === $k)>{{ $label }}</option>@endforeach</select>
    </label>
    <label class="text-xs text-slate-600">PCs in this ring (a group)
        <select name="device_group_id" class="pr-field w-full"><option value="">None yet</option>@foreach ($groups as $g)<option value="{{ $g->id }}" @selected($val('device_group_id', $ring->device_group_id ?? null) === $g->id)>{{ $g->name }}</option>@endforeach</select>
    </label>
    <label class="text-xs text-slate-600">Order (smaller goes first)<input class="pr-field w-full" type="number" name="sort_order" value="{{ $val('sort_order', $ring->sort_order ?? 10) }}" min="0" max="1000"></label>
    <label class="text-xs text-slate-600">Wait before quality updates (days, 0 to 30)<input class="pr-field w-full" type="number" name="quality_deferral_days" value="{{ $val('quality_deferral_days', $ring->quality_deferral_days ?? 0) }}" min="0" max="30"></label>
    <label class="text-xs text-slate-600">Wait before feature updates (days, 0 to 365)<input class="pr-field w-full" type="number" name="feature_deferral_days" value="{{ $val('feature_deferral_days', $ring->feature_deferral_days ?? 0) }}" min="0" max="365"></label>
    <label class="text-xs text-slate-600">Stay on Windows version (for example 24H2, empty = no limit)<input class="pr-field w-full" name="target_release_version" value="{{ $val('target_release_version', $ring->target_release_version ?? '') }}" maxlength="4"></label>
    <label class="text-xs text-slate-600">Windows product<select name="target_product_version" class="pr-field w-full"><option value="Windows 11" @selected($val('target_product_version', $ring->target_product_version ?? 'Windows 11') === 'Windows 11')>Windows 11</option><option value="Windows 10" @selected($val('target_product_version', $ring->target_product_version ?? '') === 'Windows 10')>Windows 10</option></select></label>
    <label class="text-xs text-slate-600">Active hours start (0 to 23, no automatic restart)<input class="pr-field w-full" type="number" name="active_hours_start" value="{{ $val('active_hours_start', $ring->active_hours_start ?? '') }}" min="0" max="23"></label>
    <label class="text-xs text-slate-600">Active hours end (at most 18 hours later)<input class="pr-field w-full" type="number" name="active_hours_end" value="{{ $val('active_hours_end', $ring->active_hours_end ?? '') }}" min="0" max="23"></label>
    <label class="text-xs text-slate-600">When Windows may install by itself
        <select name="auto_update_option" class="pr-field w-full">
            <option value="">Do not change</option>
            @foreach ([2 => 'Only tell the user', 3 => 'Download, then tell the user', 4 => 'Download and install on a schedule', 5 => 'Local administrator decides'] as $v => $label)<option value="{{ $v }}" @selected((int) $val('auto_update_option', $ring->auto_update_option ?? 0) === $v)>{{ $label }}</option>@endforeach
        </select>
    </label>
    <div class="space-y-1 text-sm text-slate-700">
        <label class="flex items-center gap-2"><input type="checkbox" name="requires_approval" value="1" @checked($flag('requires_approval', (bool) ($ring->requires_approval ?? true)))> Updates need approval before they are installed</label>
        <label class="flex items-center gap-2"><input type="checkbox" name="no_auto_reboot_with_logged_on_users" value="1" @checked($flag('no_auto_reboot_with_logged_on_users', (bool) ($ring->no_auto_reboot_with_logged_on_users ?? true)))> No automatic restart while someone is signed in</label>
        <label class="flex items-center gap-2"><input type="checkbox" name="exclude_drivers" value="1" @checked($flag('exclude_drivers', (bool) ($ring->exclude_drivers ?? false)))> Leave drivers out of Windows quality updates</label>
        <label class="flex items-center gap-2"><input type="checkbox" name="pause_updates" value="1" @checked($flag('pause_updates', (bool) ($ring->pause_updates ?? false)))> Pause Windows updates (up to 35 days)</label>
    </div>
    <fieldset class="rounded-xl border border-slate-200 p-3 text-sm md:col-span-2" data-auto-approve>
        <legend class="px-1 text-xs font-semibold text-slate-600">Automatic approval (optional)</legend>
        <label class="flex items-center gap-2"><input type="checkbox" name="auto_enabled" value="1" @checked($flag('auto_enabled', ! empty($rule['enabled'])))> Approve matching updates for this ring automatically</label>
        <p class="mt-1 text-xs text-slate-500">For the first ring, after the update has been known for the waiting days. For later rings, after it was approved in the ring before, installed there, and failed on none of its PCs for the waiting days. Feature updates and drivers always need a person.</p>
        <div class="mt-2 flex flex-wrap gap-3">
            @foreach ($classes as $key => $label)<label class="flex items-center gap-1"><input type="checkbox" name="auto_classifications[]" value="{{ $key }}" @checked(in_array($key, $oldList('auto_classifications', $rule['classifications'] ?? []), true))> {{ $label }}</label>@endforeach
            @foreach ($sevs as $s)<label class="flex items-center gap-1"><input type="checkbox" name="auto_severities[]" value="{{ $s }}" @checked(in_array($s, $oldList('auto_severities', $rule['severities'] ?? []), true))> rated {{ $s }}</label>@endforeach
        </div>
        <label class="mt-2 block text-xs text-slate-600">Waiting days (0 to 60)<input class="pr-field w-24" type="number" name="auto_soak_days" value="{{ $val('auto_soak_days', $rule['soak_days'] ?? 0) }}" min="0" max="60"></label>
    </fieldset>
    <div class="md:col-span-2"><x-ui.button variant="primary" size="sm" :icon="$ring ? 'check' : 'plus'" type="submit">{{ $ring ? 'Save ring' : 'Add ring' }}</x-ui.button></div>
</form>

{{--
    Target chooser for pages that have no device list (policies, releases, settings, maintenance, uninstall).
    Posts scope=group|filter|all (+ group_id, search, status); the review step shows the exact device count.
    Inputs: $groups, optional $pickerId (unique per form on the page), optional $defaultScope.
--}}
@php
    $pickerId = $pickerId ?? 'target';
    $defaultScope = $defaultScope ?? old('scope', '');
@endphp
<fieldset class="space-y-2 rounded-xl border border-slate-200 bg-white p-3" data-target-picker>
    <legend class="px-1 text-xs font-semibold text-slate-600">Which devices?</legend>
    <div class="flex flex-wrap items-center gap-2 text-sm">
        <label class="flex items-center gap-2">
            <input type="radio" name="scope" value="group" @checked($defaultScope === 'group')>
            <span>A group</span>
        </label>
        <select name="group_id" id="{{ $pickerId }}-group" class="pr-field max-w-xs" aria-label="Group">
            <option value="">Choose a group...</option>
            @foreach ($groups as $group)
                <option value="{{ $group->id }}" @selected(old('group_id') === $group->id)>{{ $group->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="flex flex-wrap items-center gap-2 text-sm">
        <label class="flex items-center gap-2">
            <input type="radio" name="scope" value="filter" @checked($defaultScope === 'filter')>
            <span>Devices matching</span>
        </label>
        <input type="text" name="search" value="{{ old('search') }}" maxlength="100" placeholder="hostname, serial number or OS contains..." class="pr-field max-w-xs" aria-label="Search text">
        <select name="status" class="pr-field max-w-[12rem]" aria-label="Status">
            <option value="">any status</option>
            @foreach (\App\Services\Protection\ProtectionStatus::DISPLAY_LABELS as $statusKey => $statusLabel)
                <option value="{{ $statusKey }}" @selected(old('status') === $statusKey)>{{ $statusLabel }}</option>
            @endforeach
        </select>
    </div>
    <label class="flex items-center gap-2 text-sm">
        <input type="radio" name="scope" value="all" @checked($defaultScope === 'all')>
        <span>All enrolled devices</span>
    </label>
    @if ($errors->has('group_id') || $errors->has('search') || $errors->has('targets'))
        <p class="pr-error">{{ $errors->first('group_id') ?: ($errors->first('search') ?: $errors->first('targets')) }}</p>
    @endif
</fieldset>

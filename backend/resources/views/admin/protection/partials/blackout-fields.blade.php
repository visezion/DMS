{{--
    Blackout period fields. Inputs: $b (name, starts_at, ends_at in "Y-m-d\TH:i", timezone, target_type, target_group_id,
    target_device, reason, enabled), $idPrefix, $groups. The page defines <datalist id="pr-timezones">.
--}}
<div class="grid gap-3 sm:grid-cols-2">
    <div class="sm:col-span-2">
        <label for="{{ $idPrefix }}-name" class="pr-label">Name</label>
        <input id="{{ $idPrefix }}-name" type="text" name="name" value="{{ $b['name'] }}" maxlength="160" class="pr-field" required>
        @if ($showErrors ?? true)@error('name')<p class="pr-error">{{ $message }}</p>@enderror @endif
    </div>
    <div>
        <label for="{{ $idPrefix }}-starts" class="pr-label">Starts</label>
        <input id="{{ $idPrefix }}-starts" type="datetime-local" name="starts_at" value="{{ $b['starts_at'] }}" class="pr-field" required>
        @if ($showErrors ?? true)@error('starts_at')<p class="pr-error">{{ $message }}</p>@enderror @endif
    </div>
    <div>
        <label for="{{ $idPrefix }}-ends" class="pr-label">Ends (at most 366 days after the start)</label>
        <input id="{{ $idPrefix }}-ends" type="datetime-local" name="ends_at" value="{{ $b['ends_at'] }}" class="pr-field" required>
        @if ($showErrors ?? true)@error('ends_at')<p class="pr-error">{{ $message }}</p>@enderror @endif
    </div>
    <div>
        <label for="{{ $idPrefix }}-zone" class="pr-label">Time zone of the two times</label>
        <input id="{{ $idPrefix }}-zone" type="text" name="timezone" list="pr-timezones" value="{{ $b['timezone'] }}" class="pr-field" autocomplete="off">
        @if ($showErrors ?? true)@error('timezone')<p class="pr-error">{{ $message }}</p>@enderror @endif
    </div>
    <div>
        <label for="{{ $idPrefix }}-type" class="pr-label">Applies to</label>
        <select id="{{ $idPrefix }}-type" name="target_type" class="pr-field">
            @foreach (['all' => 'All devices', 'group' => 'A group', 'device' => 'One device'] as $value => $text)
                <option value="{{ $value }}" @selected($b['target_type'] === $value)>{{ $text }}</option>
            @endforeach
        </select>
        @if ($showErrors ?? true)@error('target_type')<p class="pr-error">{{ $message }}</p>@enderror @endif
    </div>
    <div>
        <label for="{{ $idPrefix }}-group" class="pr-label">Group (when "A group")</label>
        <select id="{{ $idPrefix }}-group" name="target_group_id" class="pr-field">
            <option value="">Choose a group...</option>
            @foreach ($groups as $group)
                <option value="{{ $group->id }}" @selected($b['target_group_id'] === $group->id)>{{ $group->name }}</option>
            @endforeach
        </select>
        @if ($showErrors ?? true)@error('target_group_id')<p class="pr-error">{{ $message }}</p>@enderror @endif
    </div>
    <div>
        <label for="{{ $idPrefix }}-device" class="pr-label">Device (when "One device"): hostname or id</label>
        <input id="{{ $idPrefix }}-device" type="text" name="target_device" value="{{ $b['target_device'] }}" class="pr-field" autocomplete="off">
        @if ($showErrors ?? true)@error('target_device')<p class="pr-error">{{ $message }}</p>@enderror @endif
    </div>
    <div class="sm:col-span-2">
        <label for="{{ $idPrefix }}-reason" class="pr-label">Reason (optional)</label>
        <input id="{{ $idPrefix }}-reason" type="text" name="reason" value="{{ $b['reason'] }}" maxlength="500" class="pr-field">
        @if ($showErrors ?? true)@error('reason')<p class="pr-error">{{ $message }}</p>@enderror @endif
    </div>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" class="rounded border-slate-300" @checked(! empty($b['enabled']))> Enabled</label>
</div>

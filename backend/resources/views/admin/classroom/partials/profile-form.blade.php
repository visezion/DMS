{{-- Only the submitted form gets the typed values back after an error; the other profile forms keep their saved values. --}}
@php
    $useOld = old('_form') === ($profile->id ?? 'new');
    $pick = fn (string $field, $default = null) => $useOld ? old($field, $default) : $default;
    $box = fn (string $field, $default = false) => $useOld ? old($field) !== null : (bool) $default;
@endphp
<form method="post" action="{{ $action }}" class="mt-3 grid gap-3 md:grid-cols-2" data-profile-form>
    @csrf
    <input type="hidden" name="_form" value="{{ $profile->id ?? 'new' }}">
    <label class="text-xs text-slate-600">Name<input class="pr-field w-full" name="name" value="{{ $pick('name', $profile->name ?? '') }}" required maxlength="190"></label>
    <label class="text-xs text-slate-600">Description<input class="pr-field w-full" name="description" value="{{ $pick('description', $profile->description ?? '') }}" maxlength="2000"></label>
    <label class="text-xs text-slate-600">Websites
        <select name="web_mode" class="pr-field w-full">
            @foreach (['off' => 'No website limits', 'deny' => 'Block the listed sites', 'allow' => 'Only the listed sites open'] as $v => $l)<option value="{{ $v }}" @selected($pick('web_mode', $profile->web_mode ?? 'off') === $v)>{{ $l }}</option>@endforeach
        </select>
    </label>
    <label class="text-xs text-slate-600">Sites (one per line, such as portal.example.com)<textarea class="pr-field w-full" name="web_domains" rows="3">{{ $pick('web_domains', implode("\n", $profile->web_domains ?? [])) }}</textarea>@if ($useOld && in_array(session('classroom_error.code'), ['invalid_domain', 'domains_required', 'too_many_entries'], true))<span class="mt-1 block text-rose-800" role="alert" data-web-domains-error>{{ session('classroom_error.message') }}</span>@endif</label>
    <label class="text-xs text-slate-600">Programs
        <select name="app_mode" class="pr-field w-full">
            @foreach (['off' => 'No program limits', 'block' => 'Close the listed programs', 'allow' => 'Close visible programs that are not listed'] as $v => $l)<option value="{{ $v }}" @selected($pick('app_mode', $profile->app_mode ?? 'off') === $v)>{{ $l }}</option>@endforeach
        </select>
    </label>
    <label class="text-xs text-slate-600">Programs to close (file names, one per line)<textarea class="pr-field w-full" name="blocked_apps" rows="3">{{ $pick('blocked_apps', implode("\n", $profile->blocked_apps ?? [])) }}</textarea></label>
    <label class="text-xs text-slate-600 md:col-span-2">Allowed programs (file names, one per line, used when the mode is "not listed")<textarea class="pr-field w-full" name="allowed_apps" rows="2">{{ $pick('allowed_apps', implode("\n", $profile->allowed_apps ?? [])) }}</textarea></label>
    <label class="text-xs text-slate-600">When the session ends
        <select name="end_cleanup" class="pr-field w-full">
            @foreach (['logoff' => 'Sign users out', 'restart' => 'Restart (a protected PC returns to its clean state)', 'none' => 'Do nothing'] as $v => $l)<option value="{{ $v }}" @selected($pick('end_cleanup', $profile->end_cleanup ?? 'logoff') === $v)>{{ $l }}</option>@endforeach
        </select>
    </label>
    <label class="text-xs text-slate-600">Check programs every (seconds, 2 to 60)<input class="pr-field w-full" type="number" name="enforce_interval_seconds" min="2" max="60" value="{{ $pick('enforce_interval_seconds', $profile->enforce_interval_seconds ?? 5) }}"></label>
    <div class="space-y-1 text-sm text-slate-700 md:col-span-2" data-switches>
        <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="usb_block" value="1" @checked($box('usb_block', $profile->usb_block ?? false))> Block USB storage</label>
        <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="block_messaging" value="1" @checked($box('block_messaging', $profile->block_messaging ?? false))> Close messaging apps</label>
        <label class="flex items-center gap-2"><input type="checkbox" role="switch" name="exam_mode" value="1" @checked($box('exam_mode', $profile->exam_mode ?? false))> Strict mode (USB, messaging, developer tools, private browsing, printing and clipboard history off)</label>
    </div>
    <div class="md:col-span-2"><button class="pr-btn pr-btn-primary" type="submit">Save profile</button></div>
</form>

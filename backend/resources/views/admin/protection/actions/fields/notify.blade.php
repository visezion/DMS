<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h3 class="font-semibold text-slate-900">Message</h3>
    <div class="mt-3 space-y-3">
        <div>
            <label for="nt-title" class="pr-label">Title (up to 120 characters)</label>
            <input id="nt-title" type="text" name="notify_title" maxlength="120" value="{{ $v['notify_title'] }}" class="pr-field" required>
            @error('notify_title')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="nt-message" class="pr-label">Message (up to 1000 characters)</label>
            <textarea id="nt-message" name="notify_message" rows="3" maxlength="1000" class="pr-field" required>{{ $v['notify_message'] }}</textarea>
            @error('notify_message')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
        <div class="max-w-xs">
            <label for="nt-timeout" class="pr-label">Show for (seconds, 0-3600; 0 = until dismissed)</label>
            <input id="nt-timeout" type="number" name="notify_timeout" min="0" max="3600" value="{{ $v['notify_timeout'] }}" class="pr-field">
            @error('notify_timeout')<p class="pr-error">{{ $message }}</p>@enderror
        </div>
    </div>
    <p class="pr-hint">A device with nobody signed in still counts as delivered (no session to show it in).</p>
</section>

<x-admin-layout :title="$schedule->exists ? 'Edit power schedule' : 'New power schedule'" heading="Power schedule">
    @php
        $dayNames = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
        $days = old('days', $schedule->dayList());
        $days = array_map('intval', (array) $days);
        $skip = session()->hasOldInput() ? (bool) old('skip_if_signed_in') : (bool) $schedule->skip_if_signed_in;
        $dates = old('exclude_dates', implode("\n", $schedule->excludedDates()));
        $action = $schedule->exists ? route('admin.power.update', ['scheduleId' => $schedule->id]) : route('admin.power.store');
    @endphp
    <div class="space-y-5" data-power-form>
        <x-ui.page-header :title="$schedule->exists ? 'Edit power schedule' : 'New power schedule'" description="Choose rooms or PCs, the weekdays and the times" icon="power">
            <x-ui.button :href="route('admin.power.index')">All power schedules</x-ui.button>
        </x-ui.page-header>

        <form method="post" action="{{ $action }}" class="space-y-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">@csrf
            <label class="block text-sm"><span class="block text-xs font-medium text-slate-700">Name</span>
                <input type="text" name="name" required maxlength="120" value="{{ old('name', $schedule->name) }}" class="mt-1 w-full max-w-md rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Lab 1 weekdays" data-placeholder>
            </label>

            <fieldset class="text-sm">
                <legend class="text-xs font-medium text-slate-700">Rooms (groups)</legend>
                <select name="group_ids[]" multiple size="6" class="mt-1 w-full max-w-md rounded-lg border border-slate-300 text-sm" data-power-groups>
                    @foreach ($groups as $g)<option value="{{ $g->id }}" @selected(in_array((string) $g->id, array_map('strval', (array) $selected['groups']), true)) translate="no">{{ $g->name }}</option>@endforeach
                </select>
                <p class="mt-1 text-xs text-slate-500">Hold Ctrl (or Cmd) to choose several. Every PC in a chosen group is included once, even if it is also picked below.</p>
            </fieldset>
            <fieldset class="text-sm">
                <legend class="text-xs font-medium text-slate-700">Single PCs (optional)</legend>
                <select name="device_ids[]" multiple size="6" class="mt-1 w-full max-w-md rounded-lg border border-slate-300 text-sm" data-power-devices>
                    @foreach ($devices as $d)<option value="{{ $d->id }}" @selected(in_array((string) $d->id, array_map('strval', (array) $selected['devices']), true)) translate="no">{{ $d->hostname }}</option>@endforeach
                </select>
            </fieldset>

            <fieldset class="text-sm" data-power-days>
                <legend class="text-xs font-medium text-slate-700">Weekdays</legend>
                <div class="mt-1 flex flex-wrap gap-3">
                    @foreach ($dayNames as $n => $label)
                        <label class="flex items-center gap-1"><input type="checkbox" name="days[]" value="{{ $n }}" data-day @checked(in_array($n, $days, true))> <span>{{ $label }}</span></label>
                    @endforeach
                </div>
                <div class="mt-2 flex gap-2">
                    <button type="button" class="underline text-xs" data-preset="1,2,3,4,5">Weekdays</button>
                    <button type="button" class="underline text-xs" data-preset="1,2,3,4,5,6,7">Every day</button>
                </div>
            </fieldset>

            <div class="flex flex-wrap gap-4 text-sm">
                <label class="block"><span class="block text-xs font-medium text-slate-700">Wake time (before people arrive)</span><input type="time" name="wake_at" value="{{ old('wake_at', $schedule->wake_at) }}" class="mt-1 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                <label class="block"><span class="block text-xs font-medium text-slate-700">Shutdown time (after everyone has left)</span><input type="time" name="shutdown_at" value="{{ old('shutdown_at', $schedule->shutdown_at) }}" class="mt-1 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                <label class="block"><span class="block text-xs font-medium text-slate-700">Warning before shutdown (minutes, 0 to 30)</span><input type="number" name="warn_minutes" min="0" max="30" value="{{ old('warn_minutes', $schedule->warn_minutes) }}" class="mt-1 w-28 rounded-lg border border-slate-300 px-3 py-2 text-sm"><span class="mt-1 block text-xs text-slate-500">Used when PCs with someone signed in are shut down too. A PC with nobody signed in shuts down one minute after the check.</span></label>
                <label class="block"><span class="block text-xs font-medium text-slate-700">Time zone</span>
                    <select name="timezone" class="mt-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        @foreach ($zones as $z)<option value="{{ $z }}" translate="no" @selected(old('timezone', $schedule->timezone) === $z)>{{ $z }}</option>@endforeach
                    </select>
                </label>
            </div>
            <p class="text-xs text-slate-500">Leave a time empty to skip that action. The times are wall-clock times in the chosen time zone, so they follow daylight saving changes.</p>

            <div class="space-y-2 text-sm">
                <label class="flex items-start gap-2"><input type="checkbox" name="skip_if_signed_in" value="1" @checked($skip) data-skip-signed-in> <span>Don't shut down a PC while someone is signed in</span></label>
                <label class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-2 text-amber-950" data-sign-out-confirm @if ($skip) style="display:none" @endif><input type="checkbox" name="confirm_sign_out" value="1" @checked(old('confirm_sign_out'))> <span>I understand that people who are signed in get the warning and are then signed out when the PC shuts down, so unsaved work can be lost.</span></label>
            </div>

            <label class="block text-sm"><span class="block text-xs font-medium text-slate-700">Holidays (no wake-up or shutdown on these dates)</span>
                <textarea name="exclude_dates" rows="3" class="mt-1 w-full max-w-md rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="2027-01-01">{{ $dates }}</textarea>
                <span class="mt-1 block text-xs text-slate-500">One date per line, written year-month-day, for example 2027-01-01.</span>
            </label>

            <div class="text-sm" data-keep-relay>
                <label class="flex items-start gap-2"><input type="checkbox" name="keep_relay" value="1" @checked(session()->hasOldInput() ? old('keep_relay') : $schedule->keep_relay)> <span>Keep one PC on per network as the wake relay</span></label>
                <p class="mt-1 text-xs text-slate-500">PCs are woken with Wake-on-LAN, and a PC that is on in the same network has to send the signal. When the shutdown would turn off every PC of a network, DMS leaves one of them on, a PC you marked as wake relay first. Turn this off only if another PC in each network always stays on.</p>
            </div>

            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" @checked(session()->hasOldInput() ? old('enabled') : $schedule->enabled)> <span>Turn this power schedule on</span></label>

            <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm">
                <p class="mb-2 text-slate-700">This can shut PCs down. Confirm with your password to save.</p>
                <x-ui.confirm-password />
            </div>
            <div class="flex gap-2">
                <x-ui.button variant="primary" type="submit">Save</x-ui.button>
                <x-ui.button :href="route('admin.power.index')">Cancel</x-ui.button>
            </div>
        </form>
    </div>
    <script>
        (function () {
            document.querySelectorAll('[data-preset]').forEach(function (b) {
                b.addEventListener('click', function () {
                    var on = b.getAttribute('data-preset').split(',');
                    document.querySelectorAll('[data-day]').forEach(function (c) { c.checked = on.indexOf(c.value) !== -1; });
                });
            });
            var skip = document.querySelector('[data-skip-signed-in]'), box = document.querySelector('[data-sign-out-confirm]');
            if (skip && box) { skip.addEventListener('change', function () { box.style.display = skip.checked ? 'none' : ''; }); }
        })();
    </script>
</x-admin-layout>

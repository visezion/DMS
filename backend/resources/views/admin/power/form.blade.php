<x-admin-layout :title="$schedule->exists ? 'Edit power schedule' : 'New power schedule'" heading="Power schedule">
    @php
        $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $days = old('days', $schedule->dayList());
        $days = array_map('intval', (array) $days);
        $skip = session()->hasOldInput() ? (bool) old('skip_if_signed_in') : (bool) $schedule->skip_if_signed_in;
        $dates = old('exclude_dates', implode("\n", $schedule->excludedDates()));
        $action = $schedule->exists ? route('admin.power.update', ['scheduleId' => $schedule->id]) : route('admin.power.store');
        $pickedGroups = array_map('strval', (array) $selected['groups']);
        $pickedDevices = array_map('strval', (array) $selected['devices']);
        $offStripes = 'repeating-linear-gradient(135deg, rgba(100,116,139,.10) 0 6px, rgba(100,116,139,.04) 6px 12px)';
        $step = fn (int $n) => new \Illuminate\Support\HtmlString(
            '<span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-sky-600 text-sm font-semibold text-white" translate="no">'.$n.'</span>'
        );
        $input = 'rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-sky-500 focus:outline-none focus:ring-2 focus:ring-sky-500/30';
    @endphp
    <div class="space-y-5" data-power-form>
        <x-ui.page-header :title="$schedule->exists ? 'Edit power schedule' : 'New power schedule'" description="Choose rooms or PCs, the weekdays and the times" icon="power">
            <x-ui.button :href="route('admin.power.index')">All power schedules</x-ui.button>
        </x-ui.page-header>

        <form method="post" action="{{ $action }}" class="space-y-5">@csrf
            {{-- 1. Name --}}
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-start gap-3">
                    {{ $step(1) }}
                    <div class="flex-1">
                        <h3 class="font-semibold text-slate-900">Name</h3>
                        <input type="text" name="name" required maxlength="120" value="{{ old('name', $schedule->name) }}" class="mt-2 w-full max-w-md {{ $input }}" placeholder="Lab 1 weekdays" data-placeholder>
                        <x-ui.field-error name="name" />
                    </div>
                </div>
            </section>

            {{-- 2. Which PCs: tick rooms (groups) and single PCs from searchable lists. --}}
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-start gap-3">
                    {{ $step(2) }}
                    <div class="min-w-0 flex-1">
                        <h3 class="font-semibold text-slate-900">Which PCs</h3>
                        <p class="mt-0.5 text-sm text-slate-600">Every PC in a chosen group is included once, even if it is also picked as a single PC.</p>
                        <div class="mt-3 grid gap-4 lg:grid-cols-2">
                            @foreach ([['group_ids[]', 'Rooms (groups)', $groups, 'name', $pickedGroups, 'data-power-groups', 'users'], ['device_ids[]', 'Single PCs (optional)', $devices, 'hostname', $pickedDevices, 'data-power-devices', 'monitor']] as [$field, $label, $items, $attr, $picked, $hook, $icon])
                                <fieldset class="rounded-xl border border-slate-200" {{ $hook }} data-pick-list>
                                    <legend class="sr-only">{{ $label }}</legend>
                                    <div class="flex items-center justify-between gap-2 border-b border-slate-100 px-3 py-2">
                                        <p class="flex items-center gap-1.5 text-sm font-medium text-slate-800"><x-icon :name="$icon" :size="16" /><span>{{ $label }}</span></p>
                                        <span class="rounded-full bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-800 dark:bg-sky-500/15 dark:text-sky-200"><span translate="no" data-pick-count>{{ count(array_intersect($picked, $items->pluck('id')->map(fn ($v) => (string) $v)->all())) }}</span> <span>chosen</span></span>
                                    </div>
                                    @if ($items->isEmpty())
                                        <p class="px-3 py-4 text-sm text-slate-500">None</p>
                                    @else
                                        <div class="px-3 pt-2"><input type="search" class="w-full {{ $input }} py-1.5" placeholder="Search" aria-label="Search" data-pick-search data-placeholder></div>
                                        <div class="max-h-56 space-y-0.5 overflow-y-auto p-2">
                                            @foreach ($items as $item)
                                                <label class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-slate-50 has-[:checked]:bg-sky-50 dark:has-[:checked]:bg-sky-500/10" data-pick-item>
                                                    <input type="checkbox" name="{{ $field }}" value="{{ $item->id }}" @checked(in_array((string) $item->id, $picked, true)) class="rounded border-slate-300 text-sky-600">
                                                    <span translate="no" data-pick-name>{{ $item->{$attr} }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    @endif
                                </fieldset>
                            @endforeach
                        </div>
                    </div>
                </div>
            </section>

            {{-- 3. When: weekday pills, the two times and a live day bar. --}}
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-start gap-3">
                    {{ $step(3) }}
                    <div class="min-w-0 flex-1 space-y-4">
                        <h3 class="font-semibold text-slate-900">When</h3>
                        <fieldset data-power-days>
                            <legend class="text-xs font-medium text-slate-700">Weekdays</legend>
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                @foreach ($dayNames as $n => $label)
                                    <label class="cursor-pointer">
                                        <input type="checkbox" name="days[]" value="{{ $n }}" class="peer sr-only" data-day @checked(in_array($n, $days, true))>
                                        <span class="inline-block rounded-full border border-slate-300 px-3.5 py-1.5 text-sm font-medium text-slate-600 transition peer-checked:border-sky-600 peer-checked:bg-sky-600 peer-checked:text-white peer-focus-visible:ring-2 peer-focus-visible:ring-sky-500/40 dark:peer-checked:bg-sky-500">{{ $label }}</span>
                                    </label>
                                @endforeach
                                <span class="mx-1 h-6 w-px bg-slate-200"></span>
                                <button type="button" class="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-200" data-preset="1,2,3,4,5">Weekdays</button>
                                <button type="button" class="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-200" data-preset="1,2,3,4,5,6,7">Every day</button>
                            </div>
                            <x-ui.field-error name="days" />
                        </fieldset>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="block rounded-2xl border border-amber-200/70 bg-gradient-to-br from-amber-50 to-orange-50 p-4 dark:border-amber-400/20 dark:from-amber-500/10 dark:to-orange-500/5">
                                <span class="flex items-center gap-1.5 text-xs font-medium text-amber-800 dark:text-amber-300"><x-icon name="sun" :size="14" /><span>Wake time (before people arrive)</span></span>
                                <input type="time" name="wake_at" value="{{ old('wake_at', $schedule->wake_at) }}" class="mt-2 w-full {{ $input }} text-xl font-semibold tabular-nums" data-time-wake>
                                <x-ui.field-error name="wake_at" />
                            </label>
                            <label class="block rounded-2xl border border-indigo-200/70 bg-gradient-to-br from-indigo-50 to-violet-50 p-4 dark:border-indigo-400/20 dark:from-indigo-500/10 dark:to-violet-500/5">
                                <span class="flex items-center gap-1.5 text-xs font-medium text-indigo-800 dark:text-indigo-300"><x-icon name="moon" :size="14" /><span>Shutdown time (after everyone has left)</span></span>
                                <input type="time" name="shutdown_at" value="{{ old('shutdown_at', $schedule->shutdown_at) }}" class="mt-2 w-full {{ $input }} text-xl font-semibold tabular-nums" data-time-shutdown>
                                <x-ui.field-error name="shutdown_at" />
                            </label>
                        </div>

                        {{-- Live preview of one chosen day: green while the PCs are on. --}}
                        <div aria-hidden="true">
                            <div class="relative h-4 overflow-hidden rounded-full border border-slate-200" style="background: {{ $offStripes }}" data-day-preview></div>
                            <div class="mt-1 flex justify-between text-[10px] tabular-nums text-slate-400" translate="no"><span>00</span><span>06</span><span>12</span><span>18</span><span>24</span></div>
                        </div>

                        <div class="flex flex-wrap items-end gap-4">
                            <label class="block"><span class="block text-xs font-medium text-slate-700">Time zone</span>
                                <select name="timezone" class="mt-1 {{ $input }}">
                                    @foreach ($zones as $z)<option value="{{ $z }}" translate="no" @selected(old('timezone', $schedule->timezone) === $z)>{{ $z }}</option>@endforeach
                                </select>
                            </label>
                            <p class="max-w-xl text-xs text-slate-500">Leave a time empty to skip that action. The times are wall-clock times in the chosen time zone, so they follow daylight saving changes.</p>
                        </div>
                    </div>
                </div>
            </section>

            {{-- 4. Safety: what happens to someone who is still signed in, and the wake relay. --}}
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-start gap-3">
                    {{ $step(4) }}
                    <div class="min-w-0 flex-1 space-y-4">
                        <h3 class="font-semibold text-slate-900">When someone is still signed in</h3>
                        <div class="grid gap-3 md:grid-cols-2">
                            <label class="flex cursor-pointer gap-3 rounded-2xl border-2 border-slate-200 p-4 transition has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50 dark:has-[:checked]:bg-emerald-500/10">
                                <input type="radio" name="skip_if_signed_in" value="1" class="mt-1" @checked($skip) data-skip-signed-in>
                                <span>
                                    <span class="flex items-center gap-1.5 font-medium text-slate-900"><x-icon name="shield-check" :size="16" class="text-emerald-600" /><span>Don't shut down a PC while someone is signed in</span></span>
                                    <span class="mt-1 block text-xs text-slate-600">Recommended. Nobody loses unsaved work. A PC with nobody signed in shuts down one minute after the check.</span>
                                </span>
                            </label>
                            <label class="flex cursor-pointer gap-3 rounded-2xl border-2 border-slate-200 p-4 transition has-[:checked]:border-amber-500 has-[:checked]:bg-amber-50 dark:has-[:checked]:bg-amber-500/10">
                                <input type="radio" name="skip_if_signed_in" value="0" class="mt-1" @checked(! $skip) data-skip-signed-in-off>
                                <span>
                                    <span class="flex items-center gap-1.5 font-medium text-slate-900"><x-icon name="triangle-alert" :size="16" class="text-amber-600" /><span>Shut down after a warning</span></span>
                                    <span class="mt-1 block text-xs text-slate-600">Signed-in people see a warning, then the PC shuts down.</span>
                                </span>
                            </label>
                        </div>
                        <div class="space-y-3 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-amber-950 dark:border-amber-400/30 dark:bg-amber-500/10 dark:text-amber-100" data-sign-out-confirm @if ($skip) style="display:none" @endif>
                            <label class="block text-sm"><span class="block text-xs font-medium">Warning before shutdown (minutes, 0 to 30)</span><input type="number" name="warn_minutes" min="0" max="30" value="{{ old('warn_minutes', $schedule->warn_minutes) }}" class="mt-1 w-28 {{ $input }}"><x-ui.field-error name="warn_minutes" /></label>
                            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="confirm_sign_out" value="1" class="mt-0.5" @checked(old('confirm_sign_out'))> <span>I understand that people who are signed in get the warning and are then signed out when the PC shuts down, so unsaved work can be lost.</span></label>
                            <x-ui.field-error name="confirm_sign_out" />
                        </div>

                        <label class="flex cursor-pointer items-start gap-3 rounded-2xl border border-slate-200 p-4 has-[:checked]:border-sky-300 has-[:checked]:bg-sky-50/60 dark:has-[:checked]:bg-sky-500/10" data-keep-relay>
                            <input type="checkbox" name="keep_relay" value="1" class="mt-1" @checked(session()->hasOldInput() ? old('keep_relay') : $schedule->keep_relay)>
                            <span>
                                <span class="flex items-center gap-1.5 font-medium text-slate-900"><x-icon name="router" :size="16" /><span>Keep one PC on per network as the wake relay</span></span>
                                <span class="mt-1 block text-xs text-slate-600">PCs are woken with Wake-on-LAN, and a PC that is on in the same network has to send the signal. When the shutdown would turn off every PC of a network, DMS leaves one of them on, a PC you marked as wake relay first. Turn this off only if another PC in each network always stays on.</span>
                            </span>
                        </label>
                    </div>
                </div>
            </section>

            {{-- 5. Holidays --}}
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-start gap-3">
                    {{ $step(5) }}
                    <div class="flex-1">
                        <h3 class="font-semibold text-slate-900">Holidays (no wake-up or shutdown on these dates)</h3>
                        <textarea name="exclude_dates" rows="3" class="mt-2 w-full max-w-md {{ $input }} font-mono" placeholder="2027-01-01">{{ $dates }}</textarea>
                        <p class="mt-1 text-xs text-slate-500">One date per line, written year-month-day, for example 2027-01-01.</p>
                        <x-ui.field-error name="exclude_dates" />
                    </div>
                </div>
            </section>

            {{-- Save: turn on, password, buttons — kept in view while scrolling. --}}
            <div class="sticky bottom-3 z-30 rounded-2xl border border-slate-200 bg-white/95 p-4 shadow-lg backdrop-blur">
                <div class="flex flex-wrap items-end gap-4">
                    <label class="flex cursor-pointer items-center gap-2 text-sm font-medium text-slate-800">
                        <input type="checkbox" name="enabled" value="1" class="peer sr-only" @checked(session()->hasOldInput() ? old('enabled') : $schedule->enabled)>
                        <span class="relative h-6 w-11 rounded-full bg-slate-300 transition after:absolute after:left-0.5 after:top-0.5 after:h-5 after:w-5 after:rounded-full after:bg-white after:shadow after:transition peer-checked:bg-emerald-500 peer-checked:after:translate-x-5 peer-focus-visible:ring-2 peer-focus-visible:ring-sky-500/40"></span>
                        <span>Turn this power schedule on</span>
                    </label>
                    <div class="min-w-[16rem] flex-1">
                        <p class="mb-1 text-xs text-slate-600">This can shut PCs down. Confirm with your password to save.</p>
                        <x-ui.confirm-password />
                    </div>
                    <div class="flex gap-2">
                        <x-ui.button variant="primary" type="submit" icon="circle-check">Save</x-ui.button>
                        <x-ui.button :href="route('admin.power.index')">Cancel</x-ui.button>
                    </div>
                </div>
            </div>
        </form>
    </div>
    <script>
        (function () {
            var days = function () { return document.querySelectorAll('[data-day]'); };
            document.querySelectorAll('[data-preset]').forEach(function (b) {
                b.addEventListener('click', function () {
                    var on = b.getAttribute('data-preset').split(',');
                    days().forEach(function (c) { c.checked = on.indexOf(c.value) !== -1; });
                });
            });

            // Safety: the warning minutes and the sign-out confirmation only matter when signed-in PCs are shut down too.
            var skip = document.querySelector('[data-skip-signed-in]'), off = document.querySelector('[data-skip-signed-in-off]'), box = document.querySelector('[data-sign-out-confirm]');
            var syncBox = function () { if (box && skip) { box.style.display = skip.checked ? 'none' : ''; } };
            [skip, off].forEach(function (r) { if (r) { r.addEventListener('change', syncBox); } });

            // Searchable pick lists with a live "chosen" counter.
            document.querySelectorAll('[data-pick-list]').forEach(function (list) {
                var search = list.querySelector('[data-pick-search]'), count = list.querySelector('[data-pick-count]');
                var boxes = list.querySelectorAll('input[type=checkbox]');
                var recount = function () { if (count) { count.textContent = Array.prototype.filter.call(boxes, function (b) { return b.checked; }).length; } };
                boxes.forEach(function (b) { b.addEventListener('change', recount); });
                if (search) {
                    search.addEventListener('input', function () {
                        var q = search.value.trim().toLowerCase();
                        list.querySelectorAll('[data-pick-item]').forEach(function (item) {
                            var name = (item.querySelector('[data-pick-name]') || item).textContent.toLowerCase();
                            item.style.display = q === '' || name.indexOf(q) !== -1 ? '' : 'none';
                        });
                    });
                }
            });

            // Day bar preview: PCs are on from the wake-up to the shutdown (around midnight when the shutdown comes first).
            var bar = document.querySelector('[data-day-preview]'), wake = document.querySelector('[data-time-wake]'), down = document.querySelector('[data-time-shutdown]');
            var minutes = function (v) { var m = /^(\d{2}):(\d{2})/.exec(v || ''); return m ? parseInt(m[1], 10) * 60 + parseInt(m[2], 10) : null; };
            var segment = function (a, b) {
                var s = document.createElement('div');
                s.className = 'absolute inset-y-0 rounded-full bg-gradient-to-r from-emerald-400 to-teal-500';
                s.style.left = (a / 14.4) + '%'; s.style.width = ((b - a) / 14.4) + '%';
                return s;
            };
            var draw = function () {
                if (!bar) { return; }
                bar.innerHTML = '';
                var w = minutes(wake && wake.value), d = minutes(down && down.value);
                if (w === null && d === null) { bar.appendChild(segment(0, 1440)); return; }
                if (w !== null && d !== null && w < d) { bar.appendChild(segment(w, d)); }
                else if (w !== null && d !== null) { bar.appendChild(segment(0, d)); bar.appendChild(segment(w, 1440)); }
                else if (w !== null) { bar.appendChild(segment(w, 1440)); }
                else { bar.appendChild(segment(0, d)); }
            };
            [wake, down].forEach(function (i) { if (i) { i.addEventListener('input', draw); } });
            draw();
        })();
    </script>
</x-admin-layout>

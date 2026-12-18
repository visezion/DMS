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
    @endphp
    <style>
        .pf-card { border: 1px solid var(--ds-border); border-radius: var(--ds-radius-xl); background: var(--ds-surface); box-shadow: var(--ds-shadow); }
        .pf-row { display: grid; gap: 1rem; padding: 1.25rem 1.5rem; border-top: 1px solid var(--ds-border); }
        .pf-row:first-child { border-top: 0; }
        @media (min-width: 1024px) { .pf-row { grid-template-columns: 19rem minmax(0, 1fr); gap: 1.5rem; } }
        .pf-head { display: flex; align-items: flex-start; gap: .9rem; }
        .pf-head__icon { display: flex; flex-shrink: 0; align-items: center; justify-content: center; width: 2.75rem; height: 2.75rem; border-radius: .8rem; color: var(--ds-text-2); background: var(--ds-surface-2); border: 1px solid var(--ds-border); }
        .pf-head__title { font-size: 1rem; font-weight: 700; color: var(--ds-text); }
        .pf-head__title .pf-req { color: var(--ds-danger-fg); }
        .pf-head__text { margin-top: .15rem; font-size: .8125rem; color: var(--ds-text-2); }
        .pf-input { width: 100%; padding: .55rem .8rem; border: 1px solid var(--ds-border-strong); border-radius: .6rem; background: var(--ds-surface); color: var(--ds-text); font-size: .9375rem; }
        .pf-input:focus { outline: 2px solid var(--ds-focus); outline-offset: 0; border-color: var(--ds-focus); }
        .pf-iconfield { position: relative; display: block; }
        .pf-iconfield > .ds-icon { position: absolute; left: .75rem; top: .8rem; color: var(--ds-muted); pointer-events: none; }
        .pf-iconfield > .pf-input { padding-left: 2.4rem; }
        .pf-pick { border: 1px solid var(--ds-border); border-radius: var(--ds-radius); padding: .9rem; background: var(--ds-surface); transition: border-color .15s, background-color .15s, box-shadow .15s; }
        .pf-pick:has(input:checked) { border-color: var(--ds-accent); background: color-mix(in srgb, var(--ds-accent) 5%, var(--ds-surface)); box-shadow: 0 0 0 1px var(--ds-accent); }
        .pf-pick__top { display: flex; align-items: flex-start; gap: .7rem; }
        .pf-pick__icon { color: var(--ds-text); flex-shrink: 0; margin-top: .1rem; }
        .pf-pick__count { margin-left: auto; flex-shrink: 0; padding: .1rem .55rem; border-radius: 999px; font-size: .75rem; font-weight: 600; color: var(--ds-accent-text); background: var(--ds-accent-soft); }
        .pf-pick__list { max-height: 13rem; overflow-y: auto; margin-top: .5rem; }
        .pf-pick__item { display: flex; align-items: center; gap: .6rem; padding: .4rem .5rem; border-radius: .45rem; font-size: .9rem; font-weight: 500; color: var(--ds-text); cursor: pointer; }
        .pf-pick__item:hover { background: var(--ds-hover); }
        .pf-day .ds-day-chip { display: inline-flex; align-items: center; gap: .35rem; min-width: 3.6rem; justify-content: center; font-weight: 600; }
        .pf-day .ds-day-chip .ds-icon { display: none; }
        .pf-day input:checked + .ds-day-chip .ds-icon { display: inline-block; }
        .pf-preset { padding: .35rem .8rem; border-radius: 999px; font-size: .8125rem; font-weight: 500; color: var(--ds-text-2); background: var(--ds-surface-2); border: 1px dashed var(--ds-border-strong); }
        .pf-preset:hover { color: var(--ds-text); background: var(--ds-hover); }
        .pf-time { display: flex; align-items: center; gap: .9rem; padding: .8rem 1rem; border-radius: var(--ds-radius); border: 1px solid; }
        .pf-time--wake { border-color: color-mix(in srgb, #f59e0b 35%, var(--ds-border)); background: linear-gradient(135deg, color-mix(in srgb, #f59e0b 12%, var(--ds-surface)), var(--ds-surface)); }
        .pf-time--wake > .ds-icon { color: #f59e0b; }
        .pf-time--off { border-color: color-mix(in srgb, #6366f1 35%, var(--ds-border)); background: linear-gradient(135deg, color-mix(in srgb, #6366f1 12%, var(--ds-surface)), var(--ds-surface)); }
        .pf-time--off > .ds-icon { color: #6366f1; }
        html[data-theme="dark"] .pf-time--off > .ds-icon { color: #a5b4fc; }
        .pf-time__label { display: block; font-size: .8125rem; font-weight: 600; color: var(--ds-text); }
        .pf-time .pf-input { margin-top: .3rem; font-size: 1.25rem; font-weight: 700; font-variant-numeric: tabular-nums; }
        .pf-choice { display: flex; gap: .8rem; padding: .9rem 1rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius); cursor: pointer; transition: border-color .15s, background-color .15s, box-shadow .15s; }
        .pf-choice:has(input:checked) { border-color: var(--ds-accent); background: color-mix(in srgb, var(--ds-accent) 6%, var(--ds-surface)); box-shadow: 0 0 0 1px var(--ds-accent); }
        .pf-choice input[type=radio], .pf-choice input[type=checkbox] { margin-top: .2rem; width: 1.1rem; height: 1.1rem; flex-shrink: 0; accent-color: var(--ds-accent-strong); }
        .pf-choice__title { display: block; font-weight: 600; color: var(--ds-text); }
        .pf-choice__text { display: block; margin-top: .15rem; font-size: .8125rem; color: var(--ds-text-2); }
        .pf-foot { position: sticky; bottom: .75rem; z-index: 30; display: flex; flex-wrap: wrap; align-items: center; gap: 1rem 1.5rem; padding: 1rem 1.5rem; border-top: 1px solid var(--ds-border); border-radius: 0 0 var(--ds-radius-xl) var(--ds-radius-xl); background: color-mix(in srgb, var(--ds-surface) 94%, transparent); backdrop-filter: blur(6px); }
        @media (max-width: 767px) { .pf-foot { position: static; } }
        .pf-switch { position: relative; flex-shrink: 0; width: 3rem; height: 1.6rem; border-radius: 999px; background: var(--ds-border-strong); transition: background-color .15s; }
        .pf-switch::after { content: ""; position: absolute; left: .2rem; top: .2rem; width: 1.2rem; height: 1.2rem; border-radius: 999px; background: #fff; box-shadow: 0 1px 2px rgb(0 0 0 / .25); transition: transform .15s; }
        input:checked + .pf-switch { background: #22c55e; }
        input:checked + .pf-switch::after { transform: translateX(1.4rem); }
        input:focus-visible + .pf-switch { box-shadow: 0 0 0 3px color-mix(in srgb, var(--ds-focus) 40%, transparent); }
        .pf-pw { position: relative; }
        .pf-pw .pf-input { padding-right: 2.75rem; }
        .pf-pw button { position: absolute; right: .35rem; top: 50%; transform: translateY(-50%); display: flex; padding: .35rem; border-radius: .4rem; color: var(--ds-text-2); }
        .pf-pw button:hover { background: var(--ds-hover); color: var(--ds-text); }
        @media (min-width: 1024px) { .pf-foot__sep { align-self: stretch; width: 1px; background: var(--ds-border); } }
    </style>

    <div class="space-y-5" data-power-form>
        <x-ui.page-header :title="$schedule->exists ? 'Edit power schedule' : 'New power schedule'" description="Choose groups or PCs, the weekdays and the times" icon="power" />

        {{-- Modern view only: the live ticket above the form, and the glass skin (partials/modern-desk/power-form). --}}
        @include('partials.modern-desk.power-form')

        <form method="post" action="{{ $action }}" class="pf-card">@csrf
            {{-- Name --}}
            <div class="pf-row">
                <div class="pf-head">
                    <span class="pf-head__icon"><x-icon name="calendar" :size="20" /></span>
                    <div><p class="pf-head__title"><label for="pf-name">Schedule name</label> <span class="pf-req" aria-hidden="true">*</span></p></div>
                </div>
                <div class="min-w-0 self-center">
                    <input id="pf-name" type="text" name="name" required maxlength="120" value="{{ old('name', $schedule->name) }}" class="pf-input" placeholder="Office weekdays" data-placeholder>
                    <x-ui.field-error name="name" />
                </div>
            </div>

            {{-- Which PCs: groups and single PCs, both may be used together. --}}
            <div class="pf-row">
                <div class="pf-head">
                    <span class="pf-head__icon"><x-icon name="monitor" :size="20" /></span>
                    <div>
                        <p class="pf-head__title">Target devices</p>
                        <p class="pf-head__text">Choose which PCs follow this schedule. Every PC in a chosen group is included once, even if it is also picked as a single PC.</p>
                    </div>
                </div>
                <div class="grid min-w-0 gap-4 md:grid-cols-2">
                    @foreach ([['group_ids[]', 'Groups', 'Apply to whole groups of PCs.', 'Search groups', $groups, 'name', $pickedGroups, 'data-power-groups', 'users'], ['device_ids[]', 'Single PCs (optional)', 'Apply to specific PCs only.', 'Search PCs', $devices, 'hostname', $pickedDevices, 'data-power-devices', 'monitor']] as [$field, $label, $hint, $searchLabel, $items, $attr, $picked, $hook, $icon])
                        <fieldset class="pf-pick min-w-0" {{ $hook }} data-pick-list>
                            <legend class="sr-only">{{ $label }}</legend>
                            <div class="pf-pick__top">
                                <x-icon :name="$icon" :size="22" class="pf-pick__icon" />
                                <div class="min-w-0">
                                    <p class="font-semibold" style="color: var(--ds-text)">{{ $label }}</p>
                                    <p class="text-xs" style="color: var(--ds-text-2)">{{ $hint }}</p>
                                </div>
                                <span class="pf-pick__count"><span translate="no" data-pick-count>{{ count(array_intersect($picked, $items->pluck('id')->map(fn ($v) => (string) $v)->all())) }}</span> <span>chosen</span></span>
                            </div>
                            @if ($items->isEmpty())
                                <p class="mt-3 text-sm" style="color: var(--ds-muted)">None</p>
                            @else
                                <label class="pf-iconfield mt-3"><span class="sr-only">{{ $searchLabel }}</span><x-icon name="search" :size="16" /><input type="search" class="pf-input py-1.5 text-sm" placeholder="{{ $searchLabel }}" data-pick-search data-placeholder></label>
                                <div class="pf-pick__list">
                                    @foreach ($items as $item)
                                        <label class="pf-pick__item" data-pick-item>
                                            <input type="checkbox" name="{{ $field }}" value="{{ $item->id }}" @checked(in_array((string) $item->id, $picked, true)) class="h-4 w-4 rounded" style="accent-color: var(--ds-accent-strong)">
                                            <span translate="no" data-pick-name>{{ $item->{$attr} }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            @endif
                        </fieldset>
                    @endforeach
                </div>
            </div>

            {{-- When: weekdays, the two times and the time zone. --}}
            <div class="pf-row">
                <div class="pf-head">
                    <span class="pf-head__icon"><x-icon name="calendar-days" :size="20" /></span>
                    <div>
                        <p class="pf-head__title">Schedule time</p>
                        <p class="pf-head__text">Set the weekdays, the wake-up and shutdown times, and the time zone.</p>
                    </div>
                </div>
                <div class="min-w-0 space-y-4">
                    <fieldset data-power-days>
                        <legend class="mb-2 text-sm font-semibold" style="color: var(--ds-text)">Weekdays</legend>
                        <div class="flex flex-wrap items-center gap-2">
                            @foreach ($dayNames as $n => $label)
                                <label class="pf-day cursor-pointer">
                                    <input type="checkbox" name="days[]" value="{{ $n }}" class="peer sr-only" data-day @checked(in_array($n, $days, true))>
                                    <span class="ds-day-chip"><x-icon name="check" :size="14" /><span>{{ $label }}</span></span>
                                </label>
                            @endforeach
                            <span class="mx-1 h-6 w-px" style="background: var(--ds-border)"></span>
                            <button type="button" class="pf-preset" data-preset="1,2,3,4,5">Weekdays</button>
                            <button type="button" class="pf-preset" data-preset="1,2,3,4,5,6,7">Every day</button>
                        </div>
                        <x-ui.field-error name="days" />
                    </fieldset>

                    <div class="grid gap-3 md:grid-cols-2">
                        <label class="pf-time pf-time--wake">
                            <x-icon name="sun" :size="30" />
                            <span class="min-w-0 flex-1">
                                <span class="pf-time__label">Wake time (before people arrive)</span>
                                <input type="time" name="wake_at" value="{{ old('wake_at', $schedule->wake_at) }}" class="pf-input" data-time-wake>
                                <x-ui.field-error name="wake_at" />
                            </span>
                        </label>
                        <label class="pf-time pf-time--off">
                            <x-icon name="moon" :size="30" />
                            <span class="min-w-0 flex-1">
                                <span class="pf-time__label">Shutdown time (after everyone has left)</span>
                                <input type="time" name="shutdown_at" value="{{ old('shutdown_at', $schedule->shutdown_at) }}" class="pf-input" data-time-shutdown>
                                <x-ui.field-error name="shutdown_at" />
                            </span>
                        </label>
                    </div>

                    <div class="grid items-center gap-3 md:grid-cols-[auto_minmax(0,18rem)_minmax(0,1fr)]">
                        <label for="pf-zone" class="text-sm font-semibold" style="color: var(--ds-text)">Time zone</label>
                        <span class="pf-iconfield">
                            <x-icon name="globe" :size="16" />
                            <select id="pf-zone" name="timezone" class="pf-input">
                                @foreach ($zones as $z)<option value="{{ $z }}" translate="no" @selected(old('timezone', $schedule->timezone) === $z)>{{ $z }}</option>@endforeach
                            </select>
                        </span>
                        <p class="flex items-start gap-2 text-xs" style="color: var(--ds-text-2)"><x-icon name="info" :size="16" class="shrink-0" /><span>Leave a time empty to skip that action. The times are wall-clock times in the chosen time zone, so they follow daylight saving changes.</span></p>
                    </div>
                </div>
            </div>

            {{-- Safety: people still signed in, and the wake relay. --}}
            <div class="pf-row">
                <div class="pf-head">
                    <span class="pf-head__icon"><x-icon name="user" :size="20" /></span>
                    <div>
                        <p class="pf-head__title">When someone is still signed in</p>
                        <p class="pf-head__text">And how PCs are woken again.</p>
                    </div>
                </div>
                <div class="min-w-0 space-y-3">
                    <div class="grid gap-3 md:grid-cols-2">
                        <label class="pf-choice">
                            <input type="radio" name="skip_if_signed_in" value="1" @checked($skip) data-skip-signed-in>
                            <span>
                                <span class="pf-choice__title">Don't shut down a PC while someone is signed in</span>
                                <span class="pf-choice__text">Recommended. Nobody loses unsaved work. A PC with nobody signed in shuts down one minute after the check.</span>
                            </span>
                        </label>
                        <label class="pf-choice">
                            <input type="radio" name="skip_if_signed_in" value="0" @checked(! $skip) data-skip-signed-in-off>
                            <span>
                                <span class="pf-choice__title">Shut down after a warning</span>
                                <span class="pf-choice__text">Signed-in people see a warning, then the PC shuts down.</span>
                            </span>
                        </label>
                    </div>
                    <div class="space-y-3 rounded-xl border p-4 text-sm" style="border-color: var(--ds-warning-bd); background: var(--ds-warning-bg); color: var(--ds-warning-fg)" data-sign-out-confirm @if ($skip) hidden @endif>
                        <label class="block"><span class="block text-xs font-semibold">Warning before shutdown (minutes, 0 to 30)</span><input type="number" name="warn_minutes" min="0" max="30" value="{{ old('warn_minutes', $schedule->warn_minutes) }}" class="pf-input mt-1 w-28"><x-ui.field-error name="warn_minutes" /></label>
                        <label class="flex items-start gap-2"><input type="checkbox" name="confirm_sign_out" value="1" class="mt-0.5" @checked(old('confirm_sign_out'))> <span>I understand that people who are signed in get the warning and are then signed out when the PC shuts down, so unsaved work can be lost.</span></label>
                        <x-ui.field-error name="confirm_sign_out" />
                    </div>
                    <label class="pf-choice" data-keep-relay>
                        <input type="checkbox" name="keep_relay" value="1" @checked(session()->hasOldInput() ? old('keep_relay') : $schedule->keep_relay)>
                        <span>
                            <span class="pf-choice__title flex items-center gap-1.5"><x-icon name="router" :size="16" /><span>Keep one PC on per network as the wake relay</span></span>
                            <span class="pf-choice__text">PCs are woken with Wake-on-LAN, and a PC that is on in the same network has to send the signal. When the shutdown would turn off every PC of a network, DMS leaves one of them on, a PC you marked as wake relay first. Turn this off only if another PC in each network always stays on.</span>
                        </span>
                    </label>
                </div>
            </div>

            {{-- Holidays --}}
            <div class="pf-row">
                <div class="pf-head">
                    <span class="pf-head__icon"><x-icon name="calendar-clock" :size="20" /></span>
                    <div>
                        <p class="pf-head__title"><label for="pf-dates">Holidays</label></p>
                        <p class="pf-head__text">No wake-up or shutdown on these dates.</p>
                    </div>
                </div>
                <div class="grid min-w-0 items-start gap-3 md:grid-cols-[minmax(0,22rem)_minmax(0,1fr)]">
                    <span class="pf-iconfield">
                        <x-icon name="calendar" :size="16" />
                        <textarea id="pf-dates" name="exclude_dates" rows="2" class="pf-input font-mono" placeholder="2027-01-01">{{ $dates }}</textarea>
                    </span>
                    <p class="text-xs md:pt-2.5" style="color: var(--ds-text-2)">One date per line, written year-month-day, for example 2027-01-01.</p>
                    <x-ui.field-error name="exclude_dates" />
                </div>
            </div>

            {{-- Save: turn on, password, buttons; stays in view while scrolling. --}}
            <div class="pf-foot">
                <label class="flex cursor-pointer items-center gap-3 text-sm font-semibold" style="color: var(--ds-text)">
                    <input type="checkbox" name="enabled" value="1" class="peer sr-only" @checked(session()->hasOldInput() ? old('enabled') : $schedule->enabled)>
                    <span class="pf-switch"></span>
                    <span>Turn this power schedule on</span>
                </label>
                <span class="pf-foot__sep hidden lg:block"></span>
                <div class="flex min-w-[16rem] flex-1 items-start gap-3">
                    <x-icon name="lock" :size="20" class="mt-6 shrink-0" style="color: var(--ds-text-2)" />
                    <div class="min-w-0 flex-1">
                        <label for="pf-password" class="mb-1 block text-xs font-semibold" style="color: var(--ds-text)">This can shut PCs down. Confirm with your password to save.</label>
                        <span class="pf-pw block">
                            <input id="pf-password" type="password" name="confirm_password" required autocomplete="current-password" class="pf-input" data-pw>
                            <button type="button" aria-label="Show password" data-pw-toggle><x-icon name="eye" :size="18" /></button>
                        </span>
                        @error('confirm_password')<p class="mt-1 text-xs" style="color: var(--ds-danger-fg)">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="flex gap-2">
                    <x-ui.button :href="route('admin.power.index')">Cancel</x-ui.button>
                    <x-ui.button variant="primary" type="submit" icon="save">Save schedule</x-ui.button>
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
            var syncBox = function () { if (box && skip) { box.hidden = skip.checked; } };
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

            // Show or hide the typed password.
            var pw = document.querySelector('[data-pw]'), eye = document.querySelector('[data-pw-toggle]');
            if (pw && eye) { eye.addEventListener('click', function () { pw.type = pw.type === 'password' ? 'text' : 'password'; }); }
        })();
    </script>
</x-admin-layout>

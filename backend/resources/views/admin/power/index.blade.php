<x-admin-layout title="Power schedules" heading="Power schedules">
    @php
        $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $Plan = \App\Services\Power\PowerDayPlan::class;
        $Times = \App\Services\Power\PowerScheduleTimes::class;
        $UiText = \App\Support\Admin\UiText::class;
        $enabledCount = $schedules->where('enabled', true)->count();
        $sky = 'linear-gradient(90deg, #1e1b4b 0%, #312e81 18%, #f59e0b 26%, #7dd3fc 34%, #bae6fd 50%, #7dd3fc 66%, #fb923c 75%, #312e81 82%, #1e1b4b 100%)';
        $ordered = $schedules->sortBy(fn ($s) => [$s->enabled ? 0 : 1, $s->name])->values();
        // Weekdays on which at least one schedule that is turned on acts.
        $daysOn = $schedules->where('enabled', true)->flatMap(fn ($s) => $s->dayList())->unique()->sort()->values();
    @endphp
    <style>
        .pw-energy { position: relative; overflow: hidden; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-xl); box-shadow: var(--ds-shadow);
            background: radial-gradient(120% 140% at 100% 0%, color-mix(in srgb, var(--ds-accent) 16%, transparent) 0%, transparent 55%), linear-gradient(120deg, var(--ds-surface) 40%, color-mix(in srgb, var(--ds-accent) 7%, var(--ds-surface)) 100%); }
        .pw-energy__grid { display: grid; gap: 1.25rem; padding: 1.25rem 1.5rem; align-items: center; }
        @media (min-width: 1024px) { .pw-energy__grid.has-form { grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr); } }
        @media (min-width: 1440px) { .pw-energy__grid { grid-template-columns: minmax(0, 1fr) 15rem; } .pw-energy__grid.has-form { grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr) 15rem; } }
        .pw-energy__icon { display: flex; flex-shrink: 0; align-items: center; justify-content: center; width: 3.5rem; height: 3.5rem; border-radius: 1rem; color: #fff; background: linear-gradient(135deg, #4ade80, #16a34a); box-shadow: 0 6px 16px -6px rgb(22 163 74 / .6); }
        .pw-energy__value { margin-top: .15rem; font-size: 2.25rem; line-height: 1.1; font-weight: 700; font-variant-numeric: tabular-nums; color: #16a34a; }
        html[data-theme="dark"] .pw-energy__value { color: #4ade80; }
        .pw-energy__unit { font-size: 1.5rem; }
        .pw-energy__facts { display: inline-flex; align-items: center; gap: .5rem; margin-top: .75rem; padding: .45rem .8rem; border-radius: .6rem; font-size: .8125rem; color: var(--ds-text); background: color-mix(in srgb, var(--ds-accent) 9%, var(--ds-surface)); border: 1px solid color-mix(in srgb, var(--ds-accent) 18%, transparent); }
        .pw-energy__facts .ds-icon { color: var(--ds-accent-text); flex-shrink: 0; }
        .pw-energy__form { min-width: 0; }
        @media (min-width: 1024px) { .pw-energy__form { border-left: 1px solid var(--ds-border); padding-left: 1.5rem; } }
        .pw-energy__art { display: none; width: 100%; max-width: 15rem; height: auto; }
        @media (min-width: 1440px) { .pw-energy__art { display: block; } }
        .pw-energy__form label { display: flex; flex-direction: column; justify-content: flex-end; }
        .pw-field__label { display: block; margin-bottom: .35rem; font-size: .8125rem; font-weight: 600; color: var(--ds-text); }
        .pw-field { position: relative; display: block; }
        .pw-field > .ds-icon { position: absolute; left: .7rem; top: 50%; transform: translateY(-50%); color: var(--ds-muted); pointer-events: none; }
        .pw-field > .ds-input { padding-left: 2.2rem; width: 100%; }

        .pw-stat { --t: #2563eb; position: relative; display: flex; align-items: flex-start; gap: .9rem; min-width: 0; padding: 1.1rem 1.2rem; border: 1px solid color-mix(in srgb, var(--t) 22%, var(--ds-border)); border-left: 4px solid var(--t); border-radius: var(--ds-radius-xl); box-shadow: var(--ds-shadow);
            background: linear-gradient(135deg, color-mix(in srgb, var(--t) 11%, var(--ds-surface)) 0%, var(--ds-surface) 85%); }
        .pw-stat--green { --t: #16a34a; } .pw-stat--purple { --t: #7c3aed; } .pw-stat--orange { --t: #ea580c; }
        .pw-stat__icon { display: flex; flex-shrink: 0; align-items: center; justify-content: center; width: 2.9rem; height: 2.9rem; border-radius: .85rem; color: var(--t); background: color-mix(in srgb, var(--t) 14%, var(--ds-surface)); }
        html[data-theme="dark"] .pw-stat__icon { color: color-mix(in srgb, var(--t) 65%, #fff); }
        .pw-stat__label { font-size: .875rem; font-weight: 600; color: var(--ds-text); }
        .pw-stat__value { margin-top: .15rem; font-size: 1.75rem; line-height: 1.15; font-weight: 700; color: var(--ds-text); font-variant-numeric: tabular-nums; }
        .pw-stat__value--text { font-size: 1.125rem; line-height: 1.35; }
        .pw-stat__hint { margin-top: .2rem; font-size: .8125rem; color: var(--ds-text-2); }

        .pw-list { border: 1px solid var(--ds-border); border-radius: var(--ds-radius-xl); background: var(--ds-surface); box-shadow: var(--ds-shadow); padding: 1.25rem 1.25rem 1rem; }
        .pw-list__icon { display: flex; flex-shrink: 0; align-items: center; justify-content: center; width: 2.75rem; height: 2.75rem; border-radius: .85rem; color: var(--ds-accent-text); background: var(--ds-accent-soft); }
        .pw-table-box { margin-top: 1rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius); }
        .pw-table th { background: color-mix(in srgb, var(--ds-accent) 6%, var(--ds-surface-2)); }
        .pw-table td { vertical-align: middle; }
        .pw-table th, .pw-table td { padding-left: .85rem; padding-right: .85rem; }
        .pw-cell-name { min-width: 10rem; }
        .pw-nowrap { white-space: nowrap; }
        .pw-extra { display: block; font-size: .75rem; }
        .pw-table tbody tr:hover td { background: color-mix(in srgb, var(--ds-accent) 3%, var(--ds-surface)); }
        .pw-time { display: inline-block; padding: .3rem .75rem; border-radius: 999px; font-weight: 700; font-variant-numeric: tabular-nums; border: 1px solid; }
        .pw-time--wake { color: var(--ds-success-fg); background: var(--ds-success-bg); border-color: var(--ds-success-bd); }
        .pw-time--off { color: var(--ds-danger-fg); background: var(--ds-danger-bg); border-color: var(--ds-danger-bd); }
        .pw-name-icon { color: var(--ds-accent-text); flex-shrink: 0; }
        .pw-name-icon.is-off { color: var(--ds-muted); }
        .pw-menu { position: relative; display: inline-block; }
        .pw-menu > summary { list-style: none; display: flex; align-items: center; justify-content: center; width: 2rem; height: 2rem; border-radius: .5rem; cursor: pointer; color: var(--ds-text-2); }
        .pw-menu > summary::-webkit-details-marker { display: none; }
        .pw-menu > summary:hover, .pw-menu[open] > summary { background: var(--ds-hover); color: var(--ds-text); }
        .pw-menu > summary:focus-visible { outline: 2px solid var(--ds-focus); outline-offset: 1px; }
        .pw-menu__list { position: absolute; right: 0; top: calc(100% + .25rem); z-index: 30; min-width: 11rem; padding: .3rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius); background: var(--ds-surface); box-shadow: var(--ds-shadow-hover); }
        .pw-menu__list a { display: flex; align-items: center; gap: .5rem; padding: .45rem .6rem; border-radius: .4rem; font-size: .875rem; color: var(--ds-text); text-decoration: none; }
        .pw-menu__list a:hover, .pw-menu__list a:focus-visible { background: var(--ds-hover); }
        /* Narrower screens: each schedule becomes a small card, one fact per line. */
        @media (max-width: 1439px) {
            .pw-table thead { display: none; }
            .pw-table, .pw-table tbody, .pw-table tr, .pw-table td { display: block; width: 100%; }
            .pw-table tr { padding: .75rem 1rem; border-bottom: 1px solid var(--ds-border); }
            .pw-table tbody tr:last-child { border-bottom: 0; }
            .pw-table td { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: .35rem 0; border: 0; text-align: right; }
            .pw-table td[data-label]::before { content: attr(data-label); flex-shrink: 0; font-size: .75rem; font-weight: 600; letter-spacing: .03em; text-transform: uppercase; color: var(--ds-muted); text-align: left; }
            .pw-table td.pw-cell-name { text-align: left; }
            .pw-table td.pw-cell-menu { position: absolute; right: .75rem; top: .6rem; width: auto; padding: 0; }
            .pw-table tr { position: relative; }
        }
    </style>

    {{-- Modern view only: the day dial (partials/modern-desk/power); it hides the classic page below. --}}
    @include('partials.modern-desk.power')

    <div class="space-y-6" data-power-page data-power-classic>
        <x-ui.page-header title="Power schedules" description="Wake PCs before work, shut them down after" icon="power">
            @if ($can['manage'])<x-ui.button variant="primary" icon="plus" :href="route('admin.power.create')">New power schedule</x-ui.button>@endif
        </x-ui.page-header>

        @if ($schedules->isEmpty())
            {{-- First visit: a friendly picture of what a schedule does, in three steps. --}}
            <section class="relative overflow-hidden rounded-3xl border border-slate-200 bg-white p-8 shadow-sm" data-no-schedules>
                <div class="pointer-events-none absolute inset-x-0 top-0 h-1.5" style="background: {{ $sky }}"></div>
                <div class="mx-auto max-w-2xl text-center">
                    <div class="mx-auto flex w-fit items-center gap-3">
                        <span class="flex h-14 w-14 items-center justify-center rounded-2xl bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-300"><x-icon name="sun" :size="28" /></span>
                        <span class="h-px w-10 bg-gradient-to-r from-amber-300 to-indigo-400"></span>
                        <span class="flex h-14 w-14 items-center justify-center rounded-2xl bg-indigo-100 text-indigo-600 dark:bg-indigo-500/15 dark:text-indigo-300"><x-icon name="moon" :size="28" /></span>
                    </div>
                    <p class="mt-4 text-lg font-semibold text-slate-900">No power schedules yet.</p>
                    <p class="mt-1 text-sm text-slate-600">Pick a group, the weekdays, a wake time and a shutdown time. Nothing happens until you save it with your password.</p>
                </div>
                <ol class="mx-auto mt-6 grid max-w-3xl gap-3 sm:grid-cols-3">
                    @foreach ([['monitor', 'Choose the PCs', 'A group or single PCs.'], ['clock', 'Set the times', 'Weekdays, a wake-up and a shutdown.'], ['shield-check', 'Save with your password', 'PCs with someone signed in are skipped.']] as $i => [$icon, $title, $text])
                        <li class="rounded-2xl border border-slate-200 bg-slate-50 p-4 text-left">
                            <p class="flex items-center gap-2 text-sm font-semibold text-slate-900"><span class="flex h-6 w-6 items-center justify-center rounded-full bg-sky-600 text-xs text-white" translate="no">{{ $i + 1 }}</span><x-icon :name="$icon" :size="16" /> <span>{{ $title }}</span></p>
                            <p class="mt-1 text-xs text-slate-600">{{ $text }}</p>
                        </li>
                    @endforeach
                </ol>
                @if ($can['manage'])
                    <div class="mt-6 text-center"><x-ui.button variant="primary" icon="plus" :href="route('admin.power.create')">New power schedule</x-ui.button></div>
                @endif
            </section>
            @include('admin.power.partials.energy')
        @else
            @include('admin.power.partials.energy')

            {{-- Four numbers at a glance. --}}
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" data-power-stats>
                <div class="pw-stat" data-stat>
                    <span class="pw-stat__icon"><x-icon name="calendar" :size="24" /></span>
                    <div class="min-w-0">
                        <p class="pw-stat__label">Power schedules</p>
                        <p class="pw-stat__value" translate="no">{{ $schedules->count() }}</p>
                        <p class="pw-stat__hint"><span>Turned on:</span> <span translate="no">{{ $enabledCount }}</span></p>
                    </div>
                </div>
                <div class="pw-stat pw-stat--green" data-stat>
                    <span class="pw-stat__icon"><x-icon name="monitor" :size="24" /></span>
                    <div class="min-w-0">
                        <p class="pw-stat__label">PCs in schedules</p>
                        <p class="pw-stat__value" translate="no">{{ $covered }}</p>
                        <p class="pw-stat__hint">In schedules that are turned on.</p>
                    </div>
                </div>
                <div class="pw-stat pw-stat--purple" data-stat data-power-days>
                    <span class="pw-stat__icon"><x-icon name="calendar-days" :size="24" /></span>
                    <div class="min-w-0">
                        <p class="pw-stat__label">Scheduled days</p>
                        @if ($daysOn->isNotEmpty())
                            <p class="pw-stat__value"><span translate="no">{{ $daysOn->count() }}</span> <span>{{ $daysOn->count() === 1 ? 'day' : 'days' }}</span></p>
                            <p class="pw-stat__hint">@foreach ($daysOn as $d)<span>{{ $dayNames[$d] }}</span>@if (! $loop->last), @endif @endforeach</p>
                        @else
                            <p class="pw-stat__value" translate="no">-</p>
                            <p class="pw-stat__hint">No schedule is turned on.</p>
                        @endif
                    </div>
                </div>
                <div class="pw-stat pw-stat--orange" data-stat data-power-next>
                    <span class="pw-stat__icon"><x-icon name="clock" :size="24" /></span>
                    <div class="min-w-0">
                        <p class="pw-stat__label">Next scheduled action</p>
                        @if ($soonest)
                            @php $left = $Plan::timeLeft($now, $soonest['at']); $sz = $Times::zone($soonest['schedule']); $at = $soonest['at']->setTimezone($sz); @endphp
                            <p class="pw-stat__value pw-stat__value--text"><span>{{ $soonest['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span> <span>{{ $dayNames[(int) $at->dayOfWeekIso] }}</span> <span translate="no">{{ $at->format('Y-m-d H:i') }}</span></p>
                            <p class="pw-stat__hint"><span>From schedule:</span> <span translate="no">{{ $soonest['schedule']->name }}</span></p>
                            <p class="pw-stat__hint"><span>Time left:</span> <span translate="no">{{ $left['hours'] }}</span> <span>h</span> <span translate="no">{{ $left['minutes'] }}</span> <span>min</span></p>
                        @else
                            <p class="pw-stat__value" translate="no">-</p>
                            <p class="pw-stat__hint">Nothing planned in the next two weeks.</p>
                        @endif
                    </div>
                </div>
            </div>

            {{-- Every schedule in one table. --}}
            <section class="pw-list" data-power-list>
                <div class="flex items-start gap-3">
                    <span class="pw-list__icon"><x-icon name="layers" :size="22" /></span>
                    <div class="min-w-0">
                        <h2 class="text-lg font-semibold" style="color: var(--ds-text)">All power schedules</h2>
                        <p class="mt-0.5 text-sm" style="color: var(--ds-text-2)">A power schedule wakes its PCs before people start work and shuts them down when the day is over, on the weekdays you choose. A PC that someone is signed in on is never shut down unless you chose otherwise. Power schedules are the better replacement for the blunt Recurring power schedule policy preset, which shuts PCs down at a fixed time even when someone is working.</p>
                    </div>
                </div>
                <div class="pw-table-box">
                    <table class="ds-table pw-table">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col">PCs</th>
                                <th scope="col">Days</th>
                                <th scope="col">Wake</th>
                                <th scope="col">Shut down</th>
                                <th scope="col">Next action</th>
                                <th scope="col">Last results</th>
                                <th scope="col">State</th>
                                <th scope="col"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($ordered as $s)
                                @php $n = $next[$s->id] ?? null; $lr = $lastRuns[$s->id] ?? []; $z = $Times::zone($s); $days = $s->dayList(); @endphp
                                <tr data-schedule="{{ $s->id }}">
                                    <td class="pw-cell-name">
                                        <div class="flex items-center gap-2">
                                            <x-icon name="power" :size="18" :class="$s->enabled ? 'pw-name-icon' : 'pw-name-icon is-off'" />
                                            <a class="font-semibold underline-offset-2 hover:underline" style="color: var(--ds-accent-text)" href="{{ route('admin.power.show', ['scheduleId' => $s->id]) }}" translate="no">{{ $s->name }}</a>
                                        </div>
                                        @if ($z !== $displayZone)<p class="mt-0.5 pl-7 text-xs" style="color: var(--ds-muted)" translate="no">{{ $z }}</p>@endif
                                        @unless ($s->skip_if_signed_in)
                                            <p class="mt-1 flex items-start gap-1 pl-7 text-xs" style="color: var(--ds-warning-fg)"><x-icon name="triangle-alert" :size="12" class="mt-0.5 shrink-0" /><span>Shuts down even when someone is signed in.</span></p>
                                        @endunless
                                    </td>
                                    <td data-label="{{ $UiText::t('PCs') }}" translate="no">{{ $reach[$s->id] ?? 0 }}</td>
                                    <td data-label="{{ $UiText::t('Days') }}">
                                        <span>@if (count($days) === 7)<span>Every day</span>@else @foreach ($dayNames as $iso => $label)@if (in_array($iso, $days, true))<span>{{ $label }}</span>@if ($iso !== max($days)), @endif @endif @endforeach @endif</span>
                                    </td>
                                    <td data-label="{{ $UiText::t('Wake') }}">@if ($s->wake_at)<span class="pw-time pw-time--wake" translate="no">{{ $s->wake_at }}</span>@else<span style="color: var(--ds-muted)" translate="no">-</span>@endif</td>
                                    <td data-label="{{ $UiText::t('Shut down') }}">@if ($s->shutdown_at)<span class="pw-time pw-time--off" translate="no">{{ $s->shutdown_at }}</span>@else<span style="color: var(--ds-muted)" translate="no">-</span>@endif</td>
                                    <td data-label="{{ $UiText::t('Next action') }}">
                                        @if ($n)
                                            @php $nAt = $n['at']->setTimezone($z); @endphp
                                            <span class="inline-flex items-center gap-2"><x-icon name="calendar-days" :size="16" style="color: var(--ds-text-2)" /><span><span>{{ $n['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span> <span>{{ $dayNames[(int) $nAt->dayOfWeekIso] }}</span> <span class="pw-nowrap" translate="no">{{ $nAt->format('Y-m-d H:i') }}</span></span></span>
                                        @else
                                            <span style="color: var(--ds-muted)">{{ $s->enabled ? 'Nothing planned in the next two weeks.' : 'Turned off' }}</span>
                                        @endif
                                    </td>
                                    <td data-label="{{ $UiText::t('Last results') }}" data-power-last>
                                        <div class="space-y-0.5 text-sm">
                                            @foreach (['wake' => 'Wake:', 'shutdown' => 'Shutdown:'] as $a => $label)
                                                <p>
                                                    @if (isset($lr[$a]))
                                                        @php $r = $lr[$a]; $skipped = $r->skipped_signed_in + $r->skipped_busy; $relayKept = $r->outcomeCount('kept_on_relay'); @endphp
                                                        <span class="pw-nowrap"><span class="font-medium">{{ $label }}</span> <span translate="no">{{ $r->scheduled_for->setTimezone($z)->format('m-d H:i') }}</span>, <span translate="no">{{ $r->sent }}</span> <span>sent</span></span>
                                                        @if ($r->already_on > 0 || $skipped > 0 || $r->failed > 0 || $relayKept > 0)
                                                            <span class="pw-extra">
                                                                @if ($r->already_on > 0)<span class="pw-nowrap" style="color: var(--ds-text-2)"><span translate="no">{{ $r->already_on }}</span> <span>already on</span></span>@endif
                                                                @if ($skipped > 0)<span class="pw-nowrap" style="color: var(--ds-warning-fg)"><span translate="no">{{ $skipped }}</span> <span>skipped</span></span>@endif
                                                                @if ($r->failed > 0)<span class="pw-nowrap" style="color: var(--ds-danger-fg)"><span translate="no">{{ $r->failed }}</span> <span>failed</span></span>@endif
                                                                @if ($relayKept > 0)<span class="pw-nowrap" style="color: var(--ds-info-fg)" data-run-relay><span translate="no">{{ $relayKept }}</span> <span>kept on as wake relay</span></span>@endif
                                                            </span>
                                                        @endif
                                                    @else
                                                        <span class="font-medium">{{ $label }}</span>
                                                        <span style="color: var(--ds-muted)">Nothing has run yet</span>
                                                    @endif
                                                </p>
                                            @endforeach
                                        </div>
                                    </td>
                                    <td data-label="{{ $UiText::t('State') }}"><x-ui.badge :tone="$s->enabled ? 'success' : 'neutral'" :icon="$s->enabled ? 'circle-check' : 'pause'" :label="$s->enabled ? 'Turned on' : 'Turned off'" /></td>
                                    <td class="pw-cell-menu text-right">
                                        <details class="pw-menu" data-power-menu>
                                            <summary><x-icon name="ellipsis-vertical" :size="18" /><span class="sr-only"><span>Actions</span> <span translate="no">{{ $s->name }}</span></span></summary>
                                            <div class="pw-menu__list">
                                                <a href="{{ route('admin.power.show', ['scheduleId' => $s->id]) }}"><x-icon name="eye" :size="16" /><span>Open</span></a>
                                                @if ($can['manage'])<a href="{{ route('admin.power.edit', ['scheduleId' => $s->id]) }}"><x-icon name="pencil" :size="16" /><span>Edit</span></a>@endif
                                            </div>
                                        </details>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if ($overlaps !== [])
            <section class="flex gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-400/30 dark:bg-amber-500/10 dark:text-amber-100" data-power-overlaps>
                <x-icon name="triangle-alert" :size="20" class="shrink-0 text-amber-600" />
                <div>
                    <p class="font-semibold">Some PCs are in more than one power schedule</p>
                    <p class="mt-1">Each schedule acts at its own time. A PC in two schedules is woken and shut down by both, so check that the times do not fight each other.</p>
                    <ul class="mt-2 list-disc pl-5">
                        @foreach ($overlaps as $deviceId => $names)
                            <li><span translate="no">{{ $overlapNames[$deviceId] ?? $deviceId }}</span>: <span translate="no">{{ implode(', ', $names) }}</span></li>
                        @endforeach
                    </ul>
                </div>
            </section>
        @endif
    </div>
    <script>
        // One actions menu open at a time; a click elsewhere or Escape closes it.
        document.addEventListener('click', (e) => {
            document.querySelectorAll('[data-power-menu][open]').forEach((m) => { if (!m.contains(e.target)) m.removeAttribute('open'); });
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') document.querySelectorAll('[data-power-menu][open]').forEach((m) => m.removeAttribute('open'));
        });
    </script>
</x-admin-layout>

<x-admin-layout title="Power schedules" heading="Power schedules">
    @php
        $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $Plan = \App\Services\Power\PowerDayPlan::class;
        $Times = \App\Services\Power\PowerScheduleTimes::class;
        $nowMin = $Plan::nowMinute($now, $displayZone);
        $nowPct = $Plan::percent($nowMin);
        $todayLocal = $now->setTimezone($displayZone);
        $todayIso = (int) $todayLocal->dayOfWeekIso;
        $hhmm = fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60) % 24, $m % 60);
        $enabledCount = $schedules->where('enabled', true)->count();
        // Night, dawn, day, dusk, night: a sky band behind the hour ruler (06:00 and 18:00 are only a picture, not data).
        $sky = 'linear-gradient(90deg, #1e1b4b 0%, #312e81 18%, #f59e0b 26%, #7dd3fc 34%, #bae6fd 50%, #7dd3fc 66%, #fb923c 75%, #312e81 82%, #1e1b4b 100%)';
        $offStripes = 'repeating-linear-gradient(135deg, rgba(100,116,139,.10) 0 6px, rgba(100,116,139,.04) 6px 12px)';
        $ordered = $schedules->sortBy(fn ($s) => [$s->enabled ? 0 : 1, $s->name])->values();
    @endphp
    <div class="space-y-6" data-power-page>
        <x-ui.page-header title="Power schedules" description="Wake PCs before work, shut them down after" icon="power">
            @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.power.create')">New power schedule</x-ui.button>@endif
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
        @else
            {{-- Today: one lane per schedule on a 24-hour ruler, green while the schedule keeps its PCs on. --}}
            <section class="relative overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm" data-power-today>
                <div class="flex flex-wrap items-end justify-between gap-3 px-5 pt-5">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-sky-700 dark:text-sky-300">Today</p>
                        <p class="mt-0.5 text-lg font-semibold text-slate-900"><span>{{ $dayNames[$todayIso] }}</span> <span translate="no">{{ $todayLocal->format('Y-m-d') }}</span></p>
                    </div>
                    <ul class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-600" data-power-legend>
                        <li class="flex items-center gap-1.5"><span class="h-2.5 w-5 rounded-full bg-gradient-to-r from-emerald-400 to-teal-500"></span><span>PCs on</span></li>
                        <li class="flex items-center gap-1.5"><span class="h-2.5 w-5 rounded-full border border-slate-300" style="background: {{ $offStripes }}"></span><span>PCs off</span></li>
                        <li class="flex items-center gap-1.5"><span class="flex h-4 w-4 items-center justify-center rounded-full bg-amber-400 text-white"><x-icon name="sun" :size="10" /></span><span>Wake-up</span></li>
                        <li class="flex items-center gap-1.5"><span class="flex h-4 w-4 items-center justify-center rounded-full bg-indigo-600 text-white"><x-icon name="moon" :size="10" /></span><span>Shutdown</span></li>
                    </ul>
                </div>

                <div class="px-5 pb-5 pt-4">
                    <div class="grid grid-cols-[minmax(7rem,11rem)_1fr] gap-x-4">
                        <div></div>
                        {{-- Hour ruler with the sky band and the "now" bubble. --}}
                        <div class="relative h-10">
                            <div class="absolute inset-x-0 top-6 h-1.5 rounded-full opacity-80" style="background: {{ $sky }}"></div>
                            @foreach ([0, 3, 6, 9, 12, 15, 18, 21, 24] as $h)
                                <span class="absolute top-0 -translate-x-1/2 text-[11px] tabular-nums text-slate-500 {{ $h === 0 ? 'translate-x-0' : '' }} {{ $h === 24 ? '-translate-x-full' : '' }}" style="left: {{ $Plan::percent($h * 60) }}%" translate="no">{{ sprintf('%02d', $h) }}</span>
                            @endforeach
                            <span class="absolute top-[18px] z-10 -translate-x-1/2 rounded-full bg-rose-500 px-1.5 py-px text-[10px] font-semibold text-white shadow" style="left: {{ $nowPct }}%" data-power-now><span>Now</span> <span translate="no">{{ $hhmm($nowMin) }}</span></span>
                        </div>

                        @foreach ($ordered as $s)
                            @php $p = $plans[$s->id]; @endphp
                            <div class="flex min-w-0 items-center gap-2 py-1.5 {{ $s->enabled ? '' : 'opacity-50' }}">
                                <span class="h-2 w-2 shrink-0 rounded-full {{ $s->enabled ? 'bg-emerald-500' : 'bg-slate-400' }}"></span>
                                <a href="{{ route('admin.power.show', ['scheduleId' => $s->id]) }}" class="truncate text-sm font-medium text-slate-800 hover:underline" translate="no">{{ $s->name }}</a>
                            </div>
                            <div class="relative my-1.5 h-9 overflow-hidden rounded-xl border border-slate-200 {{ $s->enabled ? '' : 'opacity-50' }}" style="background: {{ $offStripes }}" data-power-lane="{{ $s->id }}">
                                @foreach ($p['segments'] as [$a, $b])
                                    <div class="absolute inset-y-1 rounded-lg bg-gradient-to-r from-emerald-400 to-teal-500 shadow-sm dark:from-emerald-500 dark:to-teal-600" style="left: {{ $Plan::percent($a) }}%; width: {{ $Plan::percent($b - $a) }}%"></div>
                                @endforeach
                                @if ($p['wake'] !== null)
                                    <span class="absolute top-1/2 z-10 flex h-6 w-6 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full bg-amber-400 text-white ring-2 ring-white dark:ring-slate-900" style="left: {{ $Plan::percent($p['wake']) }}%" title="{{ $hhmm($p['wake']) }}"><x-icon name="sun" :size="14" /></span>
                                @endif
                                @if ($p['shutdown'] !== null)
                                    <span class="absolute top-1/2 z-10 flex h-6 w-6 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full bg-indigo-600 text-white ring-2 ring-white dark:ring-slate-900" style="left: {{ $Plan::percent($p['shutdown']) }}%" title="{{ $hhmm($p['shutdown']) }}"><x-icon name="moon" :size="14" /></span>
                                @endif
                                <div class="absolute inset-y-0 z-20 w-0.5 bg-rose-500/80" style="left: {{ $nowPct }}%"></div>
                                @if (! $s->enabled)
                                    <span class="absolute inset-0 flex items-center justify-center text-xs font-medium text-slate-600">Turned off</span>
                                @elseif (! $p['acts_today'])
                                    <span class="absolute inset-y-0 right-2 flex items-center text-[11px] font-medium text-slate-600">No action today</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            {{-- Four numbers at a glance. --}}
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" data-power-stats>
                <div class="ds-stat" data-stat>
                    <p class="ds-stat__label"><x-icon name="power" :size="16" /><span>Schedules turned on</span></p>
                    <p class="ds-stat__value" translate="no">{{ $enabledCount }} / {{ $schedules->count() }}</p>
                </div>
                <div class="ds-stat" data-stat>
                    <p class="ds-stat__label"><x-icon name="monitor" :size="16" /><span>PCs covered</span></p>
                    <p class="ds-stat__value" translate="no">{{ $covered }}</p>
                    <p class="ds-stat__hint">In schedules that are turned on.</p>
                </div>
                <div class="ds-stat" data-stat data-power-next>
                    <p class="ds-stat__label"><x-icon name="clock" :size="16" /><span>Next action</span></p>
                    @if ($soonest)
                        @php $left = $Plan::timeLeft($now, $soonest['at']); $sz = $Times::zone($soonest['schedule']); @endphp
                        <p class="ds-stat__value flex items-center gap-2">
                            <span class="flex h-7 w-7 items-center justify-center rounded-full {{ $soonest['action'] === 'wake' ? 'bg-amber-400' : 'bg-indigo-600' }} text-white"><x-icon :name="$soonest['action'] === 'wake' ? 'sun' : 'moon'" :size="16" /></span>
                            <span translate="no">{{ $soonest['at']->setTimezone($sz)->format('H:i') }}</span>
                        </p>
                        <p class="ds-stat__hint"><span>{{ $soonest['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span>, <span>{{ $dayNames[(int) $soonest['at']->setTimezone($sz)->dayOfWeekIso] }}</span>, <span translate="no">{{ $soonest['schedule']->name }}</span></p>
                        <p class="ds-stat__hint"><span>Time left:</span> <span translate="no">{{ $left['hours'] }}</span> <span>h</span> <span translate="no">{{ $left['minutes'] }}</span> <span>min</span></p>
                    @else
                        <p class="ds-stat__value text-slate-400" translate="no">-</p>
                        <p class="ds-stat__hint">Nothing planned in the next two weeks.</p>
                    @endif
                </div>
                <div class="ds-stat" data-stat>
                    <p class="ds-stat__label"><x-icon name="activity" :size="16" /><span>Energy saved, last 30 days</span></p>
                    <p class="ds-stat__value"><span translate="no">{{ number_format($energy['kwh'], 1) }}</span> <span class="text-base font-medium text-slate-500">kWh</span></p>
                    @if ($energy['cost'] !== null)<p class="ds-stat__hint" translate="no">&asymp; {{ number_format($energy['cost'], 2) }} {{ $energy['currency'] }}</p>@else<p class="ds-stat__hint">An estimate. See below.</p>@endif
                </div>
            </div>

            {{-- One card per schedule. --}}
            <section class="space-y-3">
                <div class="flex flex-wrap items-end justify-between gap-2">
                    <h3 class="text-base font-semibold text-slate-900">All power schedules</h3>
                </div>
                <p class="text-sm text-slate-600">A power schedule wakes its PCs before people start work and shuts them down when the day is over, on the weekdays you choose. A PC that someone is signed in on is never shut down unless you chose otherwise. Power schedules are the better replacement for the blunt Recurring power schedule policy preset, which shuts PCs down at a fixed time even when someone is working.</p>
                <div class="grid gap-4 lg:grid-cols-2">
                    @foreach ($ordered as $s)
                        @php $n = $next[$s->id] ?? null; $lr = $lastRuns[$s->id] ?? []; $p = $plans[$s->id]; $z = $Times::zone($s); @endphp
                        <article class="group relative overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm transition hover:-translate-y-0.5 hover:shadow-md" data-schedule="{{ $s->id }}">
                            <div class="h-1 {{ $s->enabled ? 'bg-gradient-to-r from-amber-400 via-emerald-400 to-indigo-500' : 'bg-slate-200' }}"></div>
                            <div class="space-y-4 p-5">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <a class="block truncate text-base font-semibold text-slate-900 hover:underline" href="{{ route('admin.power.show', ['scheduleId' => $s->id]) }}" translate="no">{{ $s->name }}</a>
                                        <p class="mt-0.5 flex items-center gap-1.5 text-xs text-slate-500"><x-icon name="monitor" :size="14" /><span translate="no">{{ $reach[$s->id] ?? 0 }}</span> <span>{{ (int) ($reach[$s->id] ?? 0) === 1 ? 'PC' : 'PCs' }}</span>@if ($z !== $displayZone)<span>&middot;</span><span translate="no">{{ $z }}</span>@endif</p>
                                    </div>
                                    <x-ui.badge :tone="$s->enabled ? 'success' : 'neutral'" :label="$s->enabled ? 'Turned on' : 'Turned off'" />
                                </div>

                                <div class="flex flex-wrap gap-1.5" aria-label="Days of the week">
                                    @foreach ($dayNames as $iso => $label)
                                        @php $active = in_array($iso, $s->dayList(), true); @endphp
                                        <span class="rounded-full px-2.5 py-1 text-xs font-medium {{ $active ? 'bg-sky-600 text-white dark:bg-sky-500' : 'bg-slate-100 text-slate-400' }} {{ $iso === $todayIso ? 'ring-2 ring-amber-400 ring-offset-1 dark:ring-offset-slate-900' : '' }}">{{ $label }}</span>
                                    @endforeach
                                </div>

                                <div class="grid grid-cols-2 gap-3">
                                    <div class="rounded-xl border border-amber-200/70 bg-gradient-to-br from-amber-50 to-orange-50 p-3 dark:border-amber-400/20 dark:from-amber-500/10 dark:to-orange-500/5">
                                        <p class="flex items-center gap-1.5 text-xs font-medium text-amber-800 dark:text-amber-300"><x-icon name="sun" :size="14" /><span>Wake-up</span></p>
                                        <p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900" translate="no">{{ $s->wake_at ?? '-' }}</p>
                                    </div>
                                    <div class="rounded-xl border border-indigo-200/70 bg-gradient-to-br from-indigo-50 to-violet-50 p-3 dark:border-indigo-400/20 dark:from-indigo-500/10 dark:to-violet-500/5">
                                        <p class="flex items-center gap-1.5 text-xs font-medium text-indigo-800 dark:text-indigo-300"><x-icon name="moon" :size="14" /><span>Shutdown</span></p>
                                        <p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900" translate="no">{{ $s->shutdown_at ?? '-' }}</p>
                                    </div>
                                </div>

                                <div class="relative h-2 overflow-hidden rounded-full" style="background: {{ $offStripes }}" aria-hidden="true">
                                    @foreach ($p['segments'] as [$a, $b])
                                        <div class="absolute inset-y-0 rounded-full bg-gradient-to-r from-emerald-400 to-teal-500" style="left: {{ $Plan::percent($a) }}%; width: {{ $Plan::percent($b - $a) }}%"></div>
                                    @endforeach
                                    <div class="absolute inset-y-0 w-0.5 bg-rose-500" style="left: {{ $nowPct }}%"></div>
                                </div>

                                @if ($s->skip_if_signed_in)
                                    <p class="flex items-start gap-2 rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-900 dark:bg-emerald-500/10 dark:text-emerald-200"><x-icon name="shield-check" :size="14" class="mt-px shrink-0" /><span>A PC with someone signed in is never shut down.</span></p>
                                @else
                                    <p class="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200"><x-icon name="triangle-alert" :size="14" class="mt-px shrink-0" /><span><span>Shuts down even when someone is signed in.</span> <span>Warning time:</span> <span translate="no">{{ (int) $s->warn_minutes }}</span> <span>min</span></span></p>
                                @endif

                                <div class="grid grid-cols-2 gap-3 text-xs" data-power-last>
                                    @foreach (['wake' => ['Last wake-up', 'sun'], 'shutdown' => ['Last shutdown', 'moon']] as $a => [$label, $icon])
                                        <div class="rounded-lg border border-slate-100 bg-slate-50 px-3 py-2">
                                            <p class="flex items-center gap-1.5 font-medium text-slate-700"><x-icon :name="$icon" :size="12" /><span>{{ $label }}</span></p>
                                            @if (isset($lr[$a]))
                                                @php $r = $lr[$a]; $skipped = $r->skipped_signed_in + $r->skipped_busy; @endphp
                                                <p class="mt-0.5 text-slate-500" translate="no">{{ $r->scheduled_for->setTimezone($z)->format('m-d H:i') }}</p>
                                                <p class="mt-1 flex flex-wrap gap-1">
                                                    <span class="rounded-full bg-sky-100 px-2 py-px text-sky-800 dark:bg-sky-500/15 dark:text-sky-200"><span translate="no">{{ $r->sent }}</span> <span>sent</span></span>
                                                    @if ($r->already_on > 0)<span class="rounded-full bg-slate-200 px-2 py-px text-slate-700"><span translate="no">{{ $r->already_on }}</span> <span>already on</span></span>@endif
                                                    @if ($skipped > 0)<span class="rounded-full bg-amber-100 px-2 py-px text-amber-800 dark:bg-amber-500/15 dark:text-amber-200"><span translate="no">{{ $skipped }}</span> <span>skipped</span></span>@endif
                                                    @if ($r->failed > 0)<span class="rounded-full bg-rose-100 px-2 py-px text-rose-800 dark:bg-rose-500/15 dark:text-rose-200"><span translate="no">{{ $r->failed }}</span> <span>failed</span></span>@endif
                                                </p>
                                            @else
                                                <p class="mt-0.5 text-slate-500">Nothing has run yet</p>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>

                                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 text-sm">
                                    @if ($n)
                                        @php $left = $Plan::timeLeft($now, $n['at']); @endphp
                                        <p class="flex items-center gap-2 text-slate-700">
                                            <x-icon name="clock" :size="14" />
                                            <span>Next action</span>
                                            <span class="font-medium">{{ $n['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span>
                                            <span translate="no">{{ $n['at']->setTimezone($z)->format('Y-m-d H:i') }}</span>
                                        </p>
                                        <p class="text-xs text-slate-500"><span>Time left:</span> <span translate="no">{{ $left['hours'] }}</span> <span>h</span> <span translate="no">{{ $left['minutes'] }}</span> <span>min</span></p>
                                    @else
                                        <p class="text-slate-500">{{ $s->enabled ? 'Nothing planned in the next two weeks.' : 'Turned off' }}</p>
                                    @endif
                                    <a class="text-xs font-medium text-sky-700 hover:underline dark:text-sky-300" href="{{ route('admin.power.show', ['scheduleId' => $s->id]) }}">Open</a>
                                </div>
                            </div>
                        </article>
                    @endforeach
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

        {{-- Energy: the estimate and how it is made; its settings are folded away. --}}
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" data-power-energy>
            <div class="grid gap-5 p-5 md:grid-cols-[auto_1fr]">
                <div class="flex items-center gap-4">
                    <span class="flex h-14 w-14 items-center justify-center rounded-2xl bg-gradient-to-br from-emerald-400 to-teal-500 text-white shadow-sm"><x-icon name="activity" :size="28" /></span>
                    <div>
                        <h3 class="text-sm font-semibold text-slate-700">Estimated energy saved (last 30 days)</h3>
                        <p class="text-3xl font-semibold tabular-nums text-slate-900"><span translate="no">{{ number_format($energy['kwh'], 1) }}</span> <span class="text-lg font-medium text-slate-500">kWh</span></p>
                        @if ($energy['cost'] !== null)<p class="text-sm text-slate-600" translate="no">&asymp; {{ number_format($energy['cost'], 2) }} {{ $energy['currency'] }}</p>@endif
                    </div>
                </div>
                <div class="text-sm text-slate-600">
                    <p data-power-energy-note>This is an estimate, not a measurement. DMS counts the hours each PC was off after a shutdown that the PC confirmed (until the next scheduled wake-up, until it was seen online again, or at most 24 hours) and multiplies them by <span translate="no">{{ $energy['watts'] }}</span> <span>watts per PC, which is your own assumption.</span>@if ($energy['cost'] === null) <span>Set a price per kWh below to see a cost.</span>@endif</p>
                    <p class="mt-2 flex flex-wrap gap-2 text-xs">
                        <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-700"><span translate="no">{{ $energy['shutdowns'] }}</span> <span>confirmed shutdowns</span></span>
                        <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-700"><span translate="no">{{ $energy['pc_hours'] }}</span> <span>PC hours off.</span></span>
                    </p>
                </div>
            </div>
            @if ($can['manage'])
                <details class="border-t border-slate-100 bg-slate-50 px-5 py-3" @if ($errors->hasAny(['watts_per_pc', 'price_per_kwh', 'currency'])) open @endif>
                    <summary class="cursor-pointer text-sm font-medium text-slate-700">Change the estimate</summary>
                    <form method="post" action="{{ route('admin.power.settings') }}" class="mt-3 flex flex-wrap items-end gap-3 text-sm" data-power-settings>@csrf
                        <label class="block"><span class="block text-xs font-medium text-slate-700">Watts per PC</span><input type="number" name="watts_per_pc" min="1" max="2000" value="{{ old('watts_per_pc', $settings['watts']) }}" class="w-28 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                        <label class="block"><span class="block text-xs font-medium text-slate-700">Price per kWh (optional)</span><input type="number" step="0.0001" min="0" name="price_per_kwh" value="{{ old('price_per_kwh', $settings['price']) }}" class="w-32 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                        <label class="block"><span class="block text-xs font-medium text-slate-700">Currency label (optional)</span><input type="text" name="currency" maxlength="12" value="{{ old('currency', $settings['currency']) }}" class="w-28 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                        <x-ui.button size="sm" type="submit">Save</x-ui.button>
                    </form>
                </details>
            @endif
        </section>
    </div>
</x-admin-layout>

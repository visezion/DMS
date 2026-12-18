<x-admin-layout title="Power schedule" heading="Power schedule">
    @php
        $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $Plan = \App\Services\Power\PowerDayPlan::class;
        $View = \App\Services\Power\PowerReadinessView::class;
        $zone = \App\Services\Power\PowerScheduleTimes::zone($schedule);
        $now = \Carbon\CarbonImmutable::now();
        $displayZone = (string) config('app.timezone', 'UTC');
        $plan = $Plan::forDay($schedule, $now, $displayZone);
        $nowPct = $Plan::percent($Plan::nowMinute($now, $displayZone));
        $todayIso = (int) $now->setTimezone($displayZone)->dayOfWeekIso;
        $titleHtml = new \Illuminate\Support\HtmlString('<span translate="no">'.e($schedule->name).'</span>');
        $offStripes = 'repeating-linear-gradient(135deg, rgba(100,116,139,.10) 0 6px, rgba(100,116,139,.04) 6px 12px)';
        $sky = 'linear-gradient(90deg, #1e1b4b 0%, #312e81 18%, #f59e0b 26%, #7dd3fc 34%, #bae6fd 50%, #7dd3fc 66%, #fb923c 75%, #312e81 82%, #1e1b4b 100%)';
        $outcomes = [
            'sent' => ['Waiting for the PC', 'neutral'], 'confirmed' => ['Done', 'success'], 'skipped_signed_in' => ['Left on: someone is signed in', 'warning'],
            'skipped_busy' => ['Left alone: busy', 'warning'], 'kept_on_relay' => ['Kept on as wake relay', 'info'], 'woke' => ['Woke up', 'success'], 'did_not_wake' => ['Did not wake up', 'danger'], 'offline' => ['Already off', 'neutral'], 'already_on' => ['Already on', 'neutral'], 'failed' => ['Failed', 'danger'],
        ];
        // How many PCs are in each Wake-on-LAN state, for the summary chips above the readiness table.
        $wolCounts = [];
        foreach ($targetDevices as $d) {
            [$label, $tone] = $View::wol($readiness->get($d->id), $d);
            $wolCounts[$label] ??= ['tone' => $tone, 'count' => 0];
            $wolCounts[$label]['count']++;
        }
        $toneChip = ['success' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-200', 'warning' => 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-200', 'danger' => 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-200', 'info' => 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-200', 'neutral' => 'bg-slate-100 text-slate-700'];
    @endphp
    <div class="space-y-6" data-power-show>
        <x-ui.page-header :title="$titleHtml" description="Power schedule" icon="power">
            <x-ui.button :href="route('admin.power.index')">All power schedules</x-ui.button>
            @if ($can['manage'])<x-ui.button icon="pencil" :href="route('admin.power.edit', ['scheduleId' => $schedule->id])">Edit</x-ui.button>@endif
        </x-ui.page-header>

        {{-- Modern view only: the flight deck hero replaces the summary below (partials/modern-desk/power-show). --}}
        @include('partials.modern-desk.power-show')

        {{-- The schedule at a glance: days, the two times on a day bar, the next action and the safety settings. --}}
        <section class="relative overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm" data-power-summary>
            <div class="h-1.5" style="background: {{ $sky }}"></div>
            <div class="grid gap-6 p-6 lg:grid-cols-[1.4fr_1fr]">
                <div class="space-y-5">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.badge :tone="$schedule->enabled ? 'success' : 'neutral'" :label="$schedule->enabled ? 'Turned on' : 'Turned off'" />
                        <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs text-slate-600" translate="no">{{ $zone }}</span>
                    </div>
                    <div class="flex flex-wrap gap-1.5" aria-label="Days of the week">
                        @foreach ($dayNames as $iso => $label)
                            @php $active = in_array($iso, $schedule->dayList(), true); @endphp
                            <span class="rounded-full px-3 py-1 text-xs font-medium {{ $active ? 'bg-sky-600 text-white dark:bg-sky-500' : 'bg-slate-100 text-slate-400' }} {{ $iso === $todayIso ? 'ring-2 ring-amber-400 ring-offset-1 dark:ring-offset-slate-900' : '' }}">{{ $label }}</span>
                        @endforeach
                    </div>
                    <div class="flex items-center gap-4">
                        <div class="text-center">
                            <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-300"><x-icon name="sun" :size="24" /></span>
                            <p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900" translate="no">{{ $schedule->wake_at ?? '-' }}</p>
                            <p class="text-xs text-slate-500">Wake-up</p>
                        </div>
                        <div class="flex-1">
                            <div class="relative h-3 overflow-hidden rounded-full border border-slate-200" style="background: {{ $offStripes }}" aria-hidden="true">
                                @foreach ($plan['segments'] as [$a, $b])
                                    <div class="absolute inset-y-0 rounded-full bg-gradient-to-r from-emerald-400 to-teal-500" style="left: {{ $Plan::percent($a) }}%; width: {{ $Plan::percent($b - $a) }}%"></div>
                                @endforeach
                                <div class="absolute inset-y-0 w-0.5 bg-rose-500" style="left: {{ $nowPct }}%"></div>
                            </div>
                            <div class="mt-1 flex justify-between text-[10px] tabular-nums text-slate-400" translate="no"><span>00</span><span>06</span><span>12</span><span>18</span><span>24</span></div>
                        </div>
                        <div class="text-center">
                            <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-indigo-100 text-indigo-600 dark:bg-indigo-500/15 dark:text-indigo-300"><x-icon name="moon" :size="24" /></span>
                            <p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900" translate="no">{{ $schedule->shutdown_at ?? '-' }}</p>
                            <p class="text-xs text-slate-500">Shutdown</p>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-3 rounded-2xl bg-slate-50 px-4 py-3 text-sm" data-power-next>
                        <x-icon name="clock" :size="16" class="text-slate-500" />
                        @if ($next && $schedule->enabled)
                            @php $left = $Plan::timeLeft($now, $next['at']); @endphp
                            <span class="text-slate-600">Next action</span>
                            <span class="font-semibold text-slate-900">{{ $next['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span>
                            <span class="tabular-nums text-slate-900"><span>{{ $dayNames[(int) $next['at']->setTimezone($zone)->dayOfWeekIso] }}</span> <span translate="no">{{ $next['at']->setTimezone($zone)->format('Y-m-d H:i') }}</span></span>
                            <span class="ml-auto rounded-full bg-white px-2.5 py-0.5 text-xs text-slate-600 shadow-sm"><span>Time left:</span> <span translate="no">{{ $left['hours'] }}</span> <span>h</span> <span translate="no">{{ $left['minutes'] }}</span> <span>min</span></span>
                        @else
                            <span class="text-slate-500">Nothing is planned while the schedule is turned off.</span>
                        @endif
                    </div>
                </div>

                <dl class="grid grid-cols-2 gap-3 self-start text-sm">
                    <div class="rounded-2xl border border-slate-200 p-4">
                        <dt class="flex items-center gap-1.5 text-xs font-medium text-slate-500"><x-icon name="monitor" :size="14" /><span>PCs covered</span></dt>
                        <dd class="mt-1 text-2xl font-semibold text-slate-900" translate="no">{{ $reach }}</dd>
                    </div>
                    <div class="rounded-2xl border border-slate-200 p-4">
                        <dt class="flex items-center gap-1.5 text-xs font-medium text-slate-500"><x-icon name="clock" :size="14" /><span>Warning before shutdown</span></dt>
                        <dd class="mt-1 text-2xl font-semibold text-slate-900"><span translate="no">{{ $schedule->warn_minutes }}</span> <span class="text-sm font-medium text-slate-500">minutes</span></dd>
                    </div>
                    <div class="col-span-2 rounded-2xl border p-4 {{ $schedule->skip_if_signed_in ? 'border-emerald-200 bg-emerald-50 dark:border-emerald-400/20 dark:bg-emerald-500/10' : 'border-amber-200 bg-amber-50 dark:border-amber-400/20 dark:bg-amber-500/10' }}">
                        <dt class="flex items-center gap-1.5 text-xs font-medium {{ $schedule->skip_if_signed_in ? 'text-emerald-800 dark:text-emerald-200' : 'text-amber-800 dark:text-amber-200' }}"><x-icon :name="$schedule->skip_if_signed_in ? 'shield-check' : 'triangle-alert'" :size="14" /><span>Someone is signed in</span></dt>
                        <dd class="mt-1 text-slate-800">{{ $schedule->skip_if_signed_in ? 'The PC is left on.' : 'The user gets the warning and is signed out by the shutdown.' }}</dd>
                    </div>
                    <div class="col-span-2 rounded-2xl border border-slate-200 p-4">
                        <dt class="flex items-center gap-1.5 text-xs font-medium text-slate-500"><x-icon name="router" :size="14" /><span>Wake relay</span></dt>
                        <dd class="mt-1 text-slate-800">{{ $schedule->keep_relay ? 'One PC stays on in each network to send the wake-up signal.' : 'No PC is kept on by this schedule.' }}</dd>
                    </div>
                    @if ($schedule->excludedDates() !== [])
                        <div class="col-span-2 rounded-2xl border border-slate-200 p-4">
                            <dt class="text-xs font-medium text-slate-500">Holidays</dt>
                            <dd class="mt-1 flex flex-wrap gap-1.5">@foreach ($schedule->excludedDates() as $date)<span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-700" translate="no">{{ $date }}</span>@endforeach</dd>
                        </div>
                    @endif
                </dl>
            </div>
        </section>

        {{-- Which PCs: groups and single PCs as chips. --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-covers>
            <h3 class="flex items-center gap-2 font-semibold text-slate-900"><x-icon name="layers" :size="18" /><span>What this schedule covers</span></h3>
            <div class="mt-3 grid gap-4 md:grid-cols-2">
                <div>
                    <p class="text-xs font-medium text-slate-500">Groups</p>
                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                        @forelse ($groupNames as $gid => $gname)
                            <a class="inline-flex items-center gap-1.5 rounded-full border border-sky-200 bg-sky-50 px-3 py-1 text-sm text-sky-800 hover:bg-sky-100 dark:border-sky-400/30 dark:bg-sky-500/10 dark:text-sky-200" href="{{ route('admin.groups.show', ['groupId' => $gid]) }}"><x-icon name="users" :size="14" /><span translate="no">{{ $gname }}</span></a>
                        @empty
                            <span class="text-sm text-slate-500">None</span>
                        @endforelse
                    </div>
                </div>
                <div>
                    <p class="text-xs font-medium text-slate-500">Single PCs</p>
                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                        @forelse ($deviceNames as $did => $dname)
                            <a class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-50 px-3 py-1 text-sm text-slate-800 hover:bg-slate-100" href="{{ route('admin.devices.show', ['deviceId' => $did]) }}"><x-icon name="monitor" :size="14" /><span translate="no">{{ $dname }}</span></a>
                        @empty
                            <span class="text-sm text-slate-500" translate="no">-</span>
                        @endforelse
                    </div>
                </div>
            </div>
            @if ($overlap !== [])
                <div class="mt-4 flex gap-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-400/30 dark:bg-amber-500/10 dark:text-amber-100" data-power-overlap>
                    <x-icon name="triangle-alert" :size="18" class="shrink-0 text-amber-600" />
                    <div>
                        <p>Some PCs of this schedule are also in other power schedules. Each schedule acts at its own time.</p>
                        <ul class="mt-1 list-disc pl-5">@foreach ($overlap as $o)<li><a class="underline" href="{{ route('admin.power.show', ['scheduleId' => $o['schedule']->id]) }}" translate="no">{{ $o['schedule']->name }}</a>: <span translate="no">{{ $o['count'] }}</span> <span>shared PCs</span></li>@endforeach</ul>
                    </div>
                </div>
            @endif
        </section>

        {{-- Wake-up: one relay per network, and how ready each PC is for Wake-on-LAN. --}}
        <div class="grid gap-6 xl:grid-cols-[1fr_2fr]">
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-relays>
                <h3 class="flex items-center gap-2 font-semibold text-slate-900"><x-icon name="router" :size="18" /><span>Wake relay per network</span></h3>
                <p class="mt-1 text-sm text-slate-600">Wake-on-LAN needs a PC that is on in the same network to send the wake-up signal.@if ($schedule->keep_relay) This schedule keeps one PC on in each network where the shutdown would otherwise turn off every PC, a PC marked as wake relay first.@else This schedule does not keep a PC on: an always-on PC in each network has to do it.@endif</p>
                @if ($relayRows === [])
                    <p class="mt-3 rounded-xl border border-dashed border-slate-300 p-3 text-sm text-slate-500">DMS does not know the network addresses of these PCs yet.</p>
                @else
                    <ul class="mt-3 space-y-2 text-sm">
                        @foreach ($relayRows as $row)
                            <li class="rounded-xl border p-3 {{ $row['relay'] === null ? 'border-rose-200 bg-rose-50 dark:border-rose-400/30 dark:bg-rose-500/10' : 'border-slate-200 bg-slate-50' }}" data-relay-row="{{ $row['segment'] }}">
                                <p class="flex items-center justify-between gap-2"><span class="flex items-center gap-1.5 font-medium text-slate-800"><x-icon name="network" :size="14" /><span translate="no">{{ $row['segment'] }}</span></span><span class="text-xs text-slate-500"><span translate="no">{{ $row['pcs'] }}</span> <span>{{ (int) $row['pcs'] === 1 ? 'PC' : 'PCs' }}</span></span></p>
                                @if ($row['kind'] === 'alone')
                                    <p class="mt-1 font-medium text-rose-700 dark:text-rose-300" data-relay-alone>The only PC of this schedule in this network. It is shut down, but no PC is left on to send the wake-up signal, so the wake-up will fail. Add a second PC with the DMS agent to this network, or mark a PC there that always stays on as wake relay.</p>
                                @elseif ($row['relay'] === null)
                                    <p class="mt-1 font-medium text-rose-700 dark:text-rose-300">No relay: wake-up will fail for these PCs.</p>
                                @else
                                    <p class="mt-1 flex flex-wrap items-center gap-1.5"><span class="text-slate-600">Relay:</span> <span class="rounded-full bg-sky-100 px-2 py-0.5 font-medium text-sky-800 dark:bg-sky-500/15 dark:text-sky-200" translate="no">{{ $row['relay'] }}</span> <span class="text-xs text-slate-500">{{ ['marked' => '(marked)', 'recent' => '(most recently seen)', 'outside' => '(another PC that stays on)'][$row['kind']] ?? '' }}</span></p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="pw-readiness" data-power-readiness>
                <h3 class="flex items-center gap-2 font-semibold text-slate-900"><x-icon name="list-checks" :size="18" /><span>Wake-up readiness</span></h3>
                <p class="mt-1 text-sm text-slate-600">DMS wakes PCs with Wake-on-LAN. Check reads the PCs and changes nothing. Prepare switches on what Windows needs (the network card, Fast Startup off) and, if you tick the box, Wake-on-LAN in the BIOS of Dell, HP and Lenovo business PCs. PCs with another BIOS need Wake-on-LAN switched on in the BIOS once by hand; this table shows which ones. Undo puts back what Prepare changed. Verified appears only after a PC really woke up by itself.</p>
                @if ($wolCounts !== [])
                    <div class="mt-3 flex flex-wrap gap-2" data-readiness-summary>
                        @foreach ($wolCounts as $label => $c)
                            <span class="rounded-full px-3 py-1 text-xs font-medium {{ $toneChip[$c['tone']] ?? $toneChip['neutral'] }}"><span translate="no">{{ $c['count'] }}</span> <span>{{ $label }}</span></span>
                        @endforeach
                    </div>
                @endif
                @if ($can['manage'])
                    <form method="post" class="mt-4 rounded-2xl border border-slate-200 bg-slate-50 p-4" data-readiness-form>@csrf
                        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="bios" value="1" class="mt-0.5" data-readiness-bios> <span>Also switch on Wake-on-LAN in the BIOS (Dell, HP and Lenovo business PCs)</span></label>
                        @if ($biosPasswordSet)<p class="mt-1 pl-6 text-xs text-slate-500">The saved BIOS password is used if the BIOS has one.</p>@endif
                        <div class="mt-3 flex flex-wrap items-end gap-3">
                            <button class="ds-btn ds-btn--sm" type="submit" formaction="{{ route('admin.power.readiness', ['scheduleId' => $schedule->id, 'mode' => 'check']) }}" formnovalidate data-readiness-check><x-icon name="search" :size="16" /> <span>Check</span></button>
                            <span class="hidden h-8 w-px bg-slate-200 sm:block"></span>
                            <x-ui.confirm-password />
                            <button class="ds-btn ds-btn--primary ds-btn--sm" type="submit" formaction="{{ route('admin.power.readiness', ['scheduleId' => $schedule->id, 'mode' => 'apply']) }}" data-readiness-apply><x-icon name="play" :size="16" /> <span>Prepare</span></button>
                            <button class="ds-btn ds-btn--sm" type="submit" formaction="{{ route('admin.power.readiness', ['scheduleId' => $schedule->id, 'mode' => 'undo']) }}" data-readiness-undo><x-icon name="rotate-ccw" :size="16" /> <span>Undo</span></button>
                        </div>
                    </form>
                @endif
                @if ($targetDevices === [])
                    <p class="mt-3 text-sm text-slate-500">This schedule covers no PCs.</p>
                @else
                    <div class="mt-4 overflow-x-auto"><table class="min-w-full text-xs">
                        <thead><tr class="text-left uppercase tracking-wide text-slate-500"><th class="py-2 pr-3">PC</th><th class="py-2 pr-3">Network card</th><th class="py-2 pr-3">Fast Startup</th><th class="py-2 pr-3">BIOS</th><th class="py-2 pr-3">Wake-on-LAN</th><th class="py-2 pr-3">Last verified wake</th></tr></thead>
                        <tbody>
                        @foreach ($targetDevices as $d)
                            @php $r = $readiness->get($d->id); @endphp
                            <tr class="border-t border-slate-100 hover:bg-slate-50" data-readiness-row="{{ $d->id }}">
                                <td class="py-2 pr-3"><a class="inline-flex items-center gap-1.5 font-medium hover:underline" href="{{ route('admin.devices.show', ['deviceId' => $d->id]) }}"><x-icon name="monitor" :size="14" /><span translate="no">{{ $d->hostname }}</span></a>@if ($d->wake_relay) <x-ui.badge tone="info" label="Wake relay" />@endif</td>
                                <td class="py-2 pr-3"><x-ui.badge :tone="$View::nic($r)[1]" :label="$View::nic($r)[0]" /></td>
                                <td class="py-2 pr-3"><x-ui.badge :tone="$View::fastStartup($r)[1]" :label="$View::fastStartup($r)[0]" /></td>
                                <td class="py-2 pr-3"><x-ui.badge :tone="$View::bios($r)[1]" :label="$View::bios($r)[0]" /></td>
                                <td class="py-2 pr-3"><x-ui.badge :tone="$View::wol($r, $d)[1]" :label="$View::wol($r, $d)[0]" /></td>
                                <td class="py-2 pr-3 tabular-nums" translate="no">{{ $r?->verified_wake_at ? $r->verified_wake_at->setTimezone($zone)->format('Y-m-d H:i') : '-' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
            </section>
        </div>

        @if ($can['manage'])
            <div class="grid gap-6 lg:grid-cols-2">
                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="pw-actions" data-power-actions>
                    <h3 class="flex items-center gap-2 font-semibold text-slate-900"><x-icon name="play" :size="18" /><span>Test it now</span></h3>
                    <p class="mt-1 text-sm text-slate-600">Run one action on this schedule's PCs right away, with the same safeguards: PCs with someone signed in (when that box is ticked), a running room session, a maintenance window or an update run are left alone. Both buttons need your password.</p>
                    <form method="post" class="mt-4 space-y-3">@csrf
                        <x-ui.confirm-password />
                        <div class="grid grid-cols-2 gap-3">
                            <button class="flex items-center justify-center gap-2 rounded-xl border border-amber-200 bg-gradient-to-br from-amber-50 to-orange-50 px-4 py-3 text-sm font-semibold text-amber-900 transition hover:shadow-md dark:border-amber-400/30 dark:from-amber-500/10 dark:to-orange-500/5 dark:text-amber-200" type="submit" formaction="{{ route('admin.power.run', ['scheduleId' => $schedule->id, 'action' => 'wake']) }}" data-run-wake><x-icon name="sun" :size="18" /> <span>Wake now</span></button>
                            <button class="flex items-center justify-center gap-2 rounded-xl border border-indigo-200 bg-gradient-to-br from-indigo-600 to-violet-600 px-4 py-3 text-sm font-semibold text-white transition hover:shadow-md" type="submit" formaction="{{ route('admin.power.run', ['scheduleId' => $schedule->id, 'action' => 'shutdown']) }}" data-run-shutdown><x-icon name="moon" :size="18" /> <span>Run shutdown now</span></button>
                        </div>
                    </form>
                </section>

                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-bios>
                    <h3 class="flex items-center gap-2 font-semibold text-slate-900"><x-icon name="key-round" :size="18" /><span>BIOS administrator password</span></h3>
                    <p class="mt-1 text-sm text-slate-600">Only needed if the BIOS of your Dell, HP or Lenovo PCs has an administrator password and you want DMS to switch Wake-on-LAN on in the BIOS. DMS stores it encrypted, never shows it again, and sends it to each PC sealed so that only that PC can open it. Leave it empty if your BIOS has no password.</p>
                    <p class="mt-3"><x-ui.badge :tone="$biosPasswordSet ? 'success' : 'neutral'" :label="$biosPasswordSet ? 'A BIOS password is set' : 'No BIOS password is set'" /></p>
                    <form method="post" action="{{ route('admin.power.bios-password') }}" class="mt-3 flex flex-wrap items-end gap-3 text-sm" autocomplete="off">@csrf
                        <label class="block"><span class="block text-xs font-medium text-slate-700">{{ $biosPasswordSet ? 'Replace the BIOS password' : 'BIOS password' }}</span><input type="password" name="bios_password" maxlength="64" required autocomplete="new-password" class="w-56 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                        <x-ui.confirm-password />
                        <x-ui.button size="sm" type="submit">Save the BIOS password</x-ui.button>
                    </form>
                    @if ($biosPasswordSet)
                        <form method="post" action="{{ route('admin.power.bios-password-clear') }}" class="mt-3 flex flex-wrap items-end gap-3 border-t border-slate-100 pt-3 text-sm">@csrf
                            <x-ui.confirm-password />
                            <button class="ds-btn ds-btn--danger ds-btn--sm" type="submit" data-bios-clear>Remove the BIOS password</button>
                        </form>
                    @endif
                </section>
            </div>
        @endif

        {{-- Run history as a timeline: one node per run, the per-PC results folded inside. --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="pw-runs" data-power-runs>
            <h3 class="flex items-center gap-2 font-semibold text-slate-900"><x-icon name="history" :size="18" /><span>Run history</span></h3>
            @if ($runs->isEmpty())
                <p class="mt-2 text-sm text-slate-600">Nothing has run yet.</p>
            @else
                <ol class="relative mt-4 space-y-3 border-l-2 border-slate-100 pl-6">
                    @foreach ($runs as $r)
                        @php $wake = $r->action === 'wake'; @endphp
                        <li class="relative" data-run="{{ $r->id }}">
                            <span class="absolute -left-[35px] top-2 flex h-7 w-7 items-center justify-center rounded-full text-white ring-4 ring-white dark:ring-slate-900 {{ $wake ? 'bg-amber-400' : 'bg-indigo-600' }}"><x-icon :name="$wake ? 'sun' : 'moon'" :size="14" /></span>
                            <details class="group rounded-xl border border-slate-200 bg-slate-50/60 p-3 text-sm open:bg-white open:shadow-sm">
                                <summary class="flex cursor-pointer flex-wrap items-center gap-2">
                                    <span class="font-semibold text-slate-900">{{ $wake ? 'Wake' : 'Shutdown' }}</span>
                                    <span class="tabular-nums text-slate-600" translate="no">{{ $r->scheduled_for->setTimezone($zone)->format('Y-m-d H:i') }}</span>
                                    @if ($r->trigger === 'manual')<span class="rounded-full bg-slate-200 px-2 py-px text-xs text-slate-700">(started by hand)</span>@endif
                                    <span class="ml-auto flex flex-wrap gap-1 text-xs">
                                        <span class="rounded-full bg-sky-100 px-2 py-px text-sky-800 dark:bg-sky-500/15 dark:text-sky-200"><span translate="no">{{ $r->sent }}</span> <span>sent</span></span>
                                        @if ($r->skipped_signed_in)<span class="rounded-full bg-amber-100 px-2 py-px text-amber-800 dark:bg-amber-500/15 dark:text-amber-200"><span translate="no">{{ $r->skipped_signed_in }}</span> <span>signed in</span></span>@endif
                                        @if ($r->skipped_busy)<span class="rounded-full bg-amber-100 px-2 py-px text-amber-800 dark:bg-amber-500/15 dark:text-amber-200"><span translate="no">{{ $r->skipped_busy }}</span> <span>busy</span></span>@endif
                                        @if ($r->offline)<span class="rounded-full bg-slate-200 px-2 py-px text-slate-700"><span translate="no">{{ $r->offline }}</span> <span>already off</span></span>@endif
                                        @if ($r->already_on)<span class="rounded-full bg-slate-200 px-2 py-px text-slate-700"><span translate="no">{{ $r->already_on }}</span> <span>already on</span></span>@endif
                                        @if (($relayKept = $r->outcomeCount('kept_on_relay')) > 0)<span class="rounded-full bg-sky-100 px-2 py-px text-sky-800 dark:bg-sky-500/15 dark:text-sky-200" data-run-relay><span translate="no">{{ $relayKept }}</span> <span>kept on as wake relay</span></span>@endif
                                        @if ($r->failed)<span class="rounded-full bg-rose-100 px-2 py-px text-rose-800 dark:bg-rose-500/15 dark:text-rose-200"><span translate="no">{{ $r->failed }}</span> <span>failed</span></span>@endif
                                    </span>
                                </summary>
                                @if (! empty($r->error))<p class="mt-2 rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-800" data-run-error><span>This run failed:</span> <span translate="no">{{ $r->error }}</span></p>@endif
                                <div class="mt-3 overflow-x-auto"><table class="min-w-full text-xs">
                                    <thead><tr class="text-left uppercase tracking-wide text-slate-500"><th class="py-1 pr-3">PC</th><th class="py-1 pr-3">Result</th><th class="py-1 pr-3">Details</th></tr></thead>
                                    <tbody>
                                    @foreach ($r->entries() as $deviceId => $e)
                                        @php $o = $outcomes[$e['outcome'] ?? 'failed'] ?? $outcomes['failed']; @endphp
                                        <tr class="border-t border-slate-100" data-entry="{{ $deviceId }}">
                                            <td class="py-1.5 pr-3"><a class="font-medium hover:underline" href="{{ route('admin.devices.show', ['deviceId' => $deviceId]) }}" translate="no">{{ $e['hostname'] ?? $deviceId }}</a></td>
                                            <td class="py-1.5 pr-3"><x-ui.badge :tone="$o[1]" :label="$o[0]" /></td>
                                            <td class="py-1.5 pr-3 text-slate-600">{{ $e['reason'] ?? '' }}</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table></div>
                            </details>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>

        {{-- Turning the schedule off or deleting it, kept apart from the everyday actions. --}}
        @if ($can['manage'])
            <section class="rounded-2xl border border-rose-200 bg-white p-5 shadow-sm dark:border-rose-400/30" id="pw-danger" data-power-danger>
                <h3 class="flex items-center gap-2 font-semibold text-rose-800 dark:text-rose-300"><x-icon name="triangle-alert" :size="18" /><span>Turn off or delete</span></h3>
                <p class="mt-1 text-sm text-slate-600">A turned-off schedule keeps its settings and history but does nothing. Deleting removes the schedule and its history.</p>
                <div class="mt-3 flex flex-wrap items-end gap-3">
                    <form method="post" action="{{ route('admin.power.toggle', ['scheduleId' => $schedule->id]) }}" class="flex flex-wrap items-end gap-3">@csrf
                        @unless ($schedule->enabled)<x-ui.confirm-password />@endunless
                        <button class="ds-btn ds-btn--sm" type="submit" data-toggle><x-icon name="power" :size="16" /> <span>{{ $schedule->enabled ? 'Turn off' : 'Turn on' }}</span></button>
                    </form>
                    <form method="post" action="{{ route('admin.power.delete', ['scheduleId' => $schedule->id]) }}" onsubmit="return confirm('Delete this power schedule and its history?')">@csrf
                        <button class="ds-btn ds-btn--danger ds-btn--sm" type="submit" data-delete><x-icon name="trash-2" :size="16" /> <span>Delete</span></button>
                    </form>
                </div>
            </section>
        @endif
    </div>
</x-admin-layout>

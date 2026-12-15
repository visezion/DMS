<x-admin-layout title="Power schedule" heading="Power schedule">
    @php
        $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $zone = \App\Services\Power\PowerScheduleTimes::zone($schedule);
        $titleHtml = new \Illuminate\Support\HtmlString('<span translate="no">'.e($schedule->name).'</span>');
        $outcomes = [
            'sent' => ['Waiting for the PC', 'neutral'], 'confirmed' => ['Done', 'success'], 'skipped_signed_in' => ['Left on: someone is signed in', 'warning'],
            'skipped_busy' => ['Left alone: busy', 'warning'], 'kept_on_relay' => ['Kept on as wake relay', 'info'], 'woke' => ['Woke up', 'success'], 'did_not_wake' => ['Did not wake up', 'danger'], 'offline' => ['Already off', 'neutral'], 'already_on' => ['Already on', 'neutral'], 'failed' => ['Failed', 'danger'],
        ];
    @endphp
    <div class="space-y-5" data-power-show>
        <x-ui.page-header :title="$titleHtml" description="Power schedule" icon="power">
            <x-ui.button :href="route('admin.power.index')">All power schedules</x-ui.button>
            @if ($can['manage'])<x-ui.button icon="pencil" :href="route('admin.power.edit', ['scheduleId' => $schedule->id])">Edit</x-ui.button>@endif
        </x-ui.page-header>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-center gap-2"><x-ui.badge :tone="$schedule->enabled ? 'success' : 'neutral'" :label="$schedule->enabled ? 'Turned on' : 'Turned off'" /></div>
            <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                <div><dt class="text-xs font-medium text-slate-500">Days</dt><dd>@foreach ($schedule->dayList() as $d)<span>{{ $dayNames[$d] ?? '' }}</span>@if (! $loop->last), @endif @endforeach</dd></div>
                <div><dt class="text-xs font-medium text-slate-500">Time zone</dt><dd translate="no">{{ $zone }}</dd></div>
                <div><dt class="text-xs font-medium text-slate-500">Wake</dt><dd translate="no">{{ $schedule->wake_at ?? '-' }}</dd></div>
                <div><dt class="text-xs font-medium text-slate-500">Shut down</dt><dd translate="no">{{ $schedule->shutdown_at ?? '-' }}</dd></div>
                <div><dt class="text-xs font-medium text-slate-500">PCs covered</dt><dd translate="no">{{ $reach }}</dd></div>
                <div><dt class="text-xs font-medium text-slate-500">Warning before shutdown</dt><dd><span translate="no">{{ $schedule->warn_minutes }}</span> <span>minutes</span></dd></div>
                <div class="sm:col-span-2"><dt class="text-xs font-medium text-slate-500">Someone is signed in</dt><dd>{{ $schedule->skip_if_signed_in ? 'The PC is left on.' : 'The user gets the warning and is signed out by the shutdown.' }}</dd></div>
                <div class="sm:col-span-2"><dt class="text-xs font-medium text-slate-500">Wake relay</dt><dd>{{ $schedule->keep_relay ? 'One PC stays on in each network to send the wake-up signal.' : 'No PC is kept on by this schedule.' }}</dd></div>
                <div class="sm:col-span-2"><dt class="text-xs font-medium text-slate-500">Rooms (groups)</dt><dd>@forelse ($groupNames as $gid => $gname)<a class="underline" href="{{ route('admin.groups.show', ['groupId' => $gid]) }}" translate="no">{{ $gname }}</a>@if (! $loop->last), @endif @empty <span class="text-slate-500">None</span>@endforelse</dd></div>
                <div class="sm:col-span-2"><dt class="text-xs font-medium text-slate-500">Single PCs</dt><dd translate="no">{{ $deviceNames->isEmpty() ? '-' : $deviceNames->implode(', ') }}</dd></div>
                @if ($schedule->excludedDates() !== [])<div class="sm:col-span-2"><dt class="text-xs font-medium text-slate-500">Holidays</dt><dd translate="no">{{ implode(', ', $schedule->excludedDates()) }}</dd></div>@endif
                <div class="sm:col-span-2"><dt class="text-xs font-medium text-slate-500">Next action</dt><dd>@if ($next && $schedule->enabled)<span>{{ $next['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span> <span translate="no">{{ $next['at']->setTimezone($zone)->format('D Y-m-d H:i') }}</span>@else <span class="text-slate-500">Nothing is planned while the schedule is turned off.</span>@endif</dd></div>
            </dl>
            @if ($overlap !== [])
                <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950" data-power-overlap>
                    <p>Some PCs of this schedule are also in other power schedules. Each schedule acts at its own time.</p>
                    <ul class="mt-1 list-disc pl-5">@foreach ($overlap as $o)<li><a class="underline" href="{{ route('admin.power.show', ['scheduleId' => $o['schedule']->id]) }}" translate="no">{{ $o['schedule']->name }}</a>: <span translate="no">{{ $o['count'] }}</span> <span>shared PCs</span></li>@endforeach</ul>
                </div>
            @endif
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-relays>
            <h3 class="font-semibold text-slate-900">Wake relay per network</h3>
            <p class="mt-1 text-sm text-slate-600">Wake-on-LAN needs a PC that is on in the same network to send the wake-up signal.@if ($schedule->keep_relay) This schedule keeps one PC on in each network where the shutdown would otherwise turn off every PC, a PC marked as wake relay first.@else This schedule does not keep a PC on: an always-on PC in each network has to do it.@endif</p>
            @if ($relayRows === [])
                <p class="mt-2 text-sm text-slate-500">DMS does not know the network addresses of these PCs yet.</p>
            @else
                <ul class="mt-2 space-y-1 text-sm">
                    @foreach ($relayRows as $row)
                        <li data-relay-row="{{ $row['segment'] }}"><span translate="no">{{ $row['segment'] }}</span> (<span translate="no">{{ $row['pcs'] }}</span> <span>PCs</span>):
                            @if ($row['relay'] === null)
                                <span class="font-medium text-rose-700">No relay: wake-up will fail for these PCs.</span>
                            @else
                                <span>Relay:</span> <span translate="no">{{ $row['relay'] }}</span> <span class="text-slate-500">{{ ['marked' => '(marked)', 'recent' => '(most recently seen)', 'outside' => '(another PC that stays on)'][$row['kind']] ?? '' }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-readiness>
            <h3 class="font-semibold text-slate-900">Wake-up readiness</h3>
            <p class="mt-1 text-sm text-slate-600">DMS wakes PCs with Wake-on-LAN. Check reads the PCs and changes nothing. Prepare switches on what Windows needs (the network card, Fast Startup off) and, if you tick the box, Wake-on-LAN in the BIOS of Dell, HP and Lenovo business PCs. PCs with another BIOS need Wake-on-LAN switched on in the BIOS once by hand; this table shows which ones. Undo puts back what Prepare changed. Verified appears only after a PC really woke up by itself.</p>
            @if ($can['manage'])
                <form method="post" class="mt-3 space-y-3" data-readiness-form>@csrf
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="bios" value="1" data-readiness-bios> <span>Also switch on Wake-on-LAN in the BIOS (Dell, HP and Lenovo business PCs)</span></label>
                    @if ($biosPasswordSet)<p class="text-xs text-slate-500">The saved BIOS password is used if the BIOS has one.</p>@endif
                    <div class="flex flex-wrap items-end gap-3">
                        <button class="ds-btn ds-btn--sm" type="submit" formaction="{{ route('admin.power.readiness', ['scheduleId' => $schedule->id, 'mode' => 'check']) }}" formnovalidate data-readiness-check>Check</button>
                        <x-ui.confirm-password />
                        <button class="ds-btn ds-btn--sm" type="submit" formaction="{{ route('admin.power.readiness', ['scheduleId' => $schedule->id, 'mode' => 'apply']) }}" data-readiness-apply>Prepare</button>
                        <button class="ds-btn ds-btn--sm" type="submit" formaction="{{ route('admin.power.readiness', ['scheduleId' => $schedule->id, 'mode' => 'undo']) }}" data-readiness-undo>Undo</button>
                    </div>
                </form>
            @endif
            @if ($targetDevices === [])
                <p class="mt-3 text-sm text-slate-500">This schedule covers no PCs.</p>
            @else
                <div class="mt-3 overflow-x-auto"><table class="min-w-full text-xs">
                    <thead><tr class="text-left uppercase text-slate-500"><th class="py-1 pr-3">PC</th><th class="py-1 pr-3">Network card</th><th class="py-1 pr-3">Fast Startup</th><th class="py-1 pr-3">BIOS</th><th class="py-1 pr-3">Wake-on-LAN</th><th class="py-1 pr-3">Last verified wake</th></tr></thead>
                    <tbody>
                    @foreach ($targetDevices as $d)
                        @php $r = $readiness->get($d->id); @endphp
                        <tr class="border-t border-slate-100" data-readiness-row="{{ $d->id }}">
                            <td class="py-1 pr-3"><a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $d->id]) }}" translate="no">{{ $d->hostname }}</a>@if ($d->wake_relay) <x-ui.badge tone="info" label="Wake relay" />@endif</td>
                            <td class="py-1 pr-3"><x-ui.badge :tone="\App\Services\Power\PowerReadinessView::nic($r)[1]" :label="\App\Services\Power\PowerReadinessView::nic($r)[0]" /></td>
                            <td class="py-1 pr-3"><x-ui.badge :tone="\App\Services\Power\PowerReadinessView::fastStartup($r)[1]" :label="\App\Services\Power\PowerReadinessView::fastStartup($r)[0]" /></td>
                            <td class="py-1 pr-3"><x-ui.badge :tone="\App\Services\Power\PowerReadinessView::bios($r)[1]" :label="\App\Services\Power\PowerReadinessView::bios($r)[0]" /></td>
                            <td class="py-1 pr-3"><x-ui.badge :tone="\App\Services\Power\PowerReadinessView::wol($r, $d)[1]" :label="\App\Services\Power\PowerReadinessView::wol($r, $d)[0]" /></td>
                            <td class="py-1 pr-3" translate="no">{{ $r?->verified_wake_at ? $r->verified_wake_at->setTimezone($zone)->format('Y-m-d H:i') : '-' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </section>

        @if ($can['manage'])
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-bios>
                <h3 class="font-semibold text-slate-900">BIOS administrator password</h3>
                <p class="mt-1 text-sm text-slate-600">Only needed if the BIOS of your Dell, HP or Lenovo PCs has an administrator password and you want DMS to switch Wake-on-LAN on in the BIOS. DMS stores it encrypted, never shows it again, and sends it to each PC sealed so that only that PC can open it. Leave it empty if your BIOS has no password.</p>
                <p class="mt-2 text-sm"><x-ui.badge :tone="$biosPasswordSet ? 'success' : 'neutral'" :label="$biosPasswordSet ? 'A BIOS password is set' : 'No BIOS password is set'" /></p>
                <form method="post" action="{{ route('admin.power.bios-password') }}" class="mt-3 flex flex-wrap items-end gap-3 text-sm" autocomplete="off">@csrf
                    <label class="block"><span class="block text-xs font-medium text-slate-700">{{ $biosPasswordSet ? 'Replace the BIOS password' : 'BIOS password' }}</span><input type="password" name="bios_password" maxlength="64" required autocomplete="new-password" class="w-56 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                    <x-ui.confirm-password />
                    <x-ui.button size="sm" type="submit">Save the BIOS password</x-ui.button>
                </form>
                @if ($biosPasswordSet)
                    <form method="post" action="{{ route('admin.power.bios-password-clear') }}" class="mt-3 flex flex-wrap items-end gap-3 text-sm">@csrf
                        <x-ui.confirm-password />
                        <button class="ds-btn ds-btn--danger ds-btn--sm" type="submit" data-bios-clear>Remove the BIOS password</button>
                    </form>
                @endif
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-actions>
                <h3 class="font-semibold text-slate-900">Test it now</h3>
                <p class="mt-1 text-sm text-slate-600">Run one action on this schedule's PCs right away, with the same safeguards: PCs with someone signed in (when that box is ticked), a running room session, a maintenance window or an update run are left alone. Both buttons need your password.</p>
                <form method="post" class="mt-3 flex flex-wrap items-end gap-3">@csrf
                    <x-ui.confirm-password />
                    <button class="ds-btn ds-btn--danger ds-btn--sm" type="submit" formaction="{{ route('admin.power.run', ['scheduleId' => $schedule->id, 'action' => 'shutdown']) }}" data-run-shutdown>Run shutdown now</button>
                    <button class="ds-btn ds-btn--sm" type="submit" formaction="{{ route('admin.power.run', ['scheduleId' => $schedule->id, 'action' => 'wake']) }}" data-run-wake>Wake now</button>
                </form>
                <div class="mt-4 flex flex-wrap items-end gap-3 border-t border-slate-100 pt-3">
                    <form method="post" action="{{ route('admin.power.toggle', ['scheduleId' => $schedule->id]) }}" class="flex flex-wrap items-end gap-3">@csrf
                        @unless ($schedule->enabled)<x-ui.confirm-password />@endunless
                        <button class="ds-btn ds-btn--sm" type="submit" data-toggle>{{ $schedule->enabled ? 'Turn off' : 'Turn on' }}</button>
                    </form>
                    <form method="post" action="{{ route('admin.power.delete', ['scheduleId' => $schedule->id]) }}" onsubmit="return confirm('Delete this power schedule and its history?')">@csrf
                        <button class="ds-btn ds-btn--danger ds-btn--sm" type="submit" data-delete>Delete</button>
                    </form>
                </div>
            </section>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-runs>
            <h3 class="font-semibold text-slate-900">Run history</h3>
            @if ($runs->isEmpty())
                <p class="mt-2 text-sm text-slate-600">Nothing has run yet.</p>
            @else
                <div class="mt-3 space-y-2">
                    @foreach ($runs as $r)
                        <details class="rounded-xl border border-slate-200 p-3 text-sm" data-run="{{ $r->id }}">
                            <summary class="cursor-pointer">
                                <span class="font-medium">{{ $r->action === 'wake' ? 'Wake' : 'Shutdown' }}</span>
                                <span translate="no">{{ $r->scheduled_for->setTimezone($zone)->format('Y-m-d H:i') }}</span>
                                @if ($r->trigger === 'manual')<span class="text-xs text-slate-500">(started by hand)</span>@endif
                                <span class="text-slate-600">: <span translate="no">{{ $r->sent }}</span> <span>sent</span>@if ($r->skipped_signed_in) , <span translate="no">{{ $r->skipped_signed_in }}</span> <span>signed in</span>@endif @if ($r->skipped_busy), <span translate="no">{{ $r->skipped_busy }}</span> <span>busy</span>@endif @if ($r->offline), <span translate="no">{{ $r->offline }}</span> <span>already off</span>@endif @if ($r->already_on), <span translate="no">{{ $r->already_on }}</span> <span>already on</span>@endif @if ($r->failed), <span translate="no">{{ $r->failed }}</span> <span>failed</span>@endif</span>
                            </summary>
                            @if (! empty($r->error))<p class="mt-2 rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-800" data-run-error><span>This run failed:</span> <span translate="no">{{ $r->error }}</span></p>@endif
                            <div class="mt-2 overflow-x-auto"><table class="min-w-full text-xs">
                                <thead><tr class="text-left uppercase text-slate-500"><th class="py-1 pr-3">PC</th><th class="py-1 pr-3">Result</th><th class="py-1 pr-3">Details</th></tr></thead>
                                <tbody>
                                @foreach ($r->entries() as $deviceId => $e)
                                    @php $o = $outcomes[$e['outcome'] ?? 'failed'] ?? $outcomes['failed']; @endphp
                                    <tr class="border-t border-slate-100" data-entry="{{ $deviceId }}">
                                        <td class="py-1 pr-3"><a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $deviceId]) }}" translate="no">{{ $e['hostname'] ?? $deviceId }}</a></td>
                                        <td class="py-1 pr-3"><x-ui.badge :tone="$o[1]" :label="$o[0]" /></td>
                                        <td class="py-1 pr-3">{{ $e['reason'] ?? '' }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        </details>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
</x-admin-layout>

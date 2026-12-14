<x-admin-layout title="Power schedule" heading="Power schedule">
    @php
        $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $zone = \App\Services\Power\PowerScheduleTimes::zone($schedule);
        $titleHtml = new \Illuminate\Support\HtmlString('<span translate="no">'.e($schedule->name).'</span>');
        $outcomes = [
            'sent' => ['Waiting for the PC', 'neutral'], 'confirmed' => ['Done', 'success'], 'skipped_signed_in' => ['Left on: someone is signed in', 'warning'],
            'skipped_busy' => ['Left alone: busy', 'warning'], 'offline' => ['Already off', 'neutral'], 'already_on' => ['Already on', 'neutral'], 'failed' => ['Failed', 'danger'],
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

        @if ($can['manage'])
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-actions>
                <h3 class="font-semibold text-slate-900">Test it now</h3>
                <p class="mt-1 text-sm text-slate-600">Run one action on this schedule's PCs right away, with the same safeguards: PCs with someone signed in (when that box is ticked), a class, a maintenance window or an update run are left alone. Both buttons need your password.</p>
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

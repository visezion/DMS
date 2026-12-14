<x-admin-layout title="Power schedules" heading="Power schedules">
    @php
        $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    @endphp
    <div class="space-y-5" data-power-page>
        <x-ui.page-header title="Power schedules" description="Wake lab PCs before the first class and shut them down after the last" icon="power">
            @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.power.create')">New power schedule</x-ui.button>@endif
        </x-ui.page-header>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-power-energy>
            <h3 class="font-semibold text-slate-900">Estimated energy saved (last 30 days)</h3>
            <p class="mt-2 text-lg font-semibold text-slate-900">
                <span translate="no">{{ number_format($energy['kwh'], 1) }}</span> <span>kWh</span>
                @if ($energy['cost'] !== null)<span class="font-normal text-slate-600">&asymp; <span translate="no">{{ number_format($energy['cost'], 2) }} {{ $energy['currency'] }}</span></span>@endif
            </p>
            <p class="mt-1 text-sm text-slate-600" data-power-energy-note>This is an estimate, not a measurement. DMS counts the hours each PC was off after a shutdown that the PC confirmed (until the next scheduled wake-up, until it was seen online again, or at most 24 hours) and multiplies them by <span translate="no">{{ $energy['watts'] }}</span> <span>watts per PC, which is your own assumption.</span>@if ($energy['cost'] === null) <span>Set a price per kWh below to see a cost.</span>@endif</p>
            <p class="mt-1 text-xs text-slate-500"><span translate="no">{{ $energy['shutdowns'] }}</span> <span>confirmed shutdowns</span>, <span translate="no">{{ $energy['pc_hours'] }}</span> <span>PC hours off.</span></p>
            @if ($can['manage'])
                <form method="post" action="{{ route('admin.power.settings') }}" class="mt-3 flex flex-wrap items-end gap-3 text-sm" data-power-settings>@csrf
                    <label class="block"><span class="block text-xs font-medium text-slate-700">Watts per PC</span><input type="number" name="watts_per_pc" min="1" max="2000" value="{{ old('watts_per_pc', $settings['watts']) }}" class="w-28 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                    <label class="block"><span class="block text-xs font-medium text-slate-700">Price per kWh (optional)</span><input type="number" step="0.0001" min="0" name="price_per_kwh" value="{{ old('price_per_kwh', $settings['price']) }}" class="w-32 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                    <label class="block"><span class="block text-xs font-medium text-slate-700">Currency label (optional)</span><input type="text" name="currency" maxlength="12" value="{{ old('currency', $settings['currency']) }}" class="w-28 rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                    <x-ui.button size="sm" type="submit">Save</x-ui.button>
                </form>
            @endif
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="font-semibold text-slate-900">All power schedules</h3>
            <p class="mt-1 text-sm text-slate-600">A power schedule wakes its PCs before the first class and shuts them down after the last one, on the weekdays you choose. A PC that someone is signed in on is never shut down unless you chose otherwise. Power schedules are the better replacement for the blunt Recurring power schedule policy preset, which shuts PCs down at a fixed time even when someone is working.</p>
            @if ($schedules->isEmpty())
                <div class="mt-4 rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-600" data-no-schedules>
                    <p class="font-medium text-slate-800">No power schedules yet.</p>
                    <p class="mt-1">Pick a room (group), the weekdays, a wake time and a shutdown time. Nothing happens until you save it with your password.</p>
                </div>
            @else
                <div class="mt-4 overflow-x-auto"><table class="min-w-full text-sm">
                    <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Name</th><th class="py-2 pr-3">PCs</th><th class="py-2 pr-3">Days</th><th class="py-2 pr-3">Wake</th><th class="py-2 pr-3">Shut down</th><th class="py-2 pr-3">Next action</th><th class="py-2 pr-3">Last results</th><th class="py-2 pr-3">State</th></tr></thead>
                    <tbody>
                    @foreach ($schedules as $s)
                        @php $n = $next[$s->id] ?? null; $lr = $lastRuns[$s->id] ?? []; @endphp
                        <tr class="border-t border-slate-100" data-schedule="{{ $s->id }}">
                            <td class="py-2 pr-3 font-medium"><a class="underline" href="{{ route('admin.power.show', ['scheduleId' => $s->id]) }}" translate="no">{{ $s->name }}</a></td>
                            <td class="py-2 pr-3" translate="no">{{ $reach[$s->id] ?? 0 }}</td>
                            <td class="py-2 pr-3">@foreach ($s->dayList() as $d)<span>{{ $dayNames[$d] ?? '' }}</span>@if (! $loop->last), @endif @endforeach</td>
                            <td class="py-2 pr-3" translate="no">{{ $s->wake_at ?? '-' }}</td>
                            <td class="py-2 pr-3" translate="no">{{ $s->shutdown_at ?? '-' }}</td>
                            <td class="py-2 pr-3">@if ($n)<span>{{ $n['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span> <span translate="no">{{ $n['at']->setTimezone(\App\Services\Power\PowerScheduleTimes::zone($s))->format('D Y-m-d H:i') }}</span>@else <span class="text-slate-500">-</span>@endif</td>
                            <td class="py-2 pr-3 text-xs">
                                @foreach (['wake' => 'Wake', 'shutdown' => 'Shutdown'] as $a => $label)
                                    @if (isset($lr[$a]))<div><span>{{ $label }}:</span> <span translate="no">{{ $lr[$a]->scheduled_for->setTimezone(\App\Services\Power\PowerScheduleTimes::zone($s))->format('m-d H:i') }}</span>, <span translate="no">{{ $lr[$a]->sent }}</span> <span>sent</span>@if ($lr[$a]->skipped_signed_in + $lr[$a]->skipped_busy > 0), <span translate="no">{{ $lr[$a]->skipped_signed_in + $lr[$a]->skipped_busy }}</span> <span>skipped</span>@endif @if ($lr[$a]->failed > 0), <span translate="no">{{ $lr[$a]->failed }}</span> <span>failed</span>@endif</div>@endif
                                @endforeach
                                @if ($lr === [])<span class="text-slate-500">Nothing has run yet</span>@endif
                            </td>
                            <td class="py-2 pr-3"><x-ui.badge :tone="$s->enabled ? 'success' : 'neutral'" :label="$s->enabled ? 'Turned on' : 'Turned off'" /></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </section>

        @if ($overlaps !== [])
            <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" data-power-overlaps>
                <p class="font-semibold">Some PCs are in more than one power schedule</p>
                <p class="mt-1">Each schedule acts at its own time. A PC in two schedules is woken and shut down by both, so check that the times do not fight each other.</p>
                <ul class="mt-2 list-disc pl-5">
                    @foreach ($overlaps as $deviceId => $names)
                        <li><span translate="no">{{ $overlapNames[$deviceId] ?? $deviceId }}</span>: <span translate="no">{{ implode(', ', $names) }}</span></li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
</x-admin-layout>

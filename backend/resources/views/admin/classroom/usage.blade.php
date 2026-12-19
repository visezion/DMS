<x-classroom.page title="Usage" description="How busy each room was" help="How busy each room was, from the sign-ins the PCs reported while sessions were running. Sign-in records name users and are deleted after {{ $retention }} days.">
    {{-- Modern view only: the heat floor (partials/modern-desk/classroom-usage); it hides the classic number cards, table and session list. --}}
    @include('partials.modern-desk.classroom-usage')
    <section class="ds-stats" data-usage-summary>
        <x-ui.stat label="Rooms" :value="count($occupancy)" icon="graduation-cap" no-translate />
        <x-ui.stat label="Sign-ins" :value="collect($occupancy)->sum('signins')" icon="users" no-translate />
        <x-ui.stat label="Recent sessions" :value="$runs->count()" icon="history" no-translate />
    </section>
    <x-ui.card title="Busiest PCs in use, by hour of the day (last {{ $days }} days)" icon="chart-no-axes-column" data-occupancy>
        <x-slot:actions>
            <form method="get" class="flex items-center gap-2 text-xs text-slate-600">Days <select name="days" class="pr-field" onchange="this.form.submit()">@foreach ([7, 14, 30, 90] as $d)<option value="{{ $d }}" @selected($days === $d)>{{ $d }}</option>@endforeach</select></form>
        </x-slot:actions>
        <div class="overflow-x-auto">
            <table class="min-w-full text-xs">
                <thead><tr class="text-left text-slate-500"><th class="py-1 pr-3">Room</th><th class="pr-3">PCs</th><th class="pr-3">Sign-ins</th>@for ($h = 6; $h <= 22; $h++)<th class="px-1 text-center">{{ $h }}</th>@endfor</tr></thead>
                <tbody>
                    @foreach ($occupancy as $row)
                        <tr class="border-t border-slate-100" data-occupancy-row data-room-name="{{ $row['room']->name }}">
                            <td class="py-1 pr-3 font-medium text-slate-800" translate="no">{{ $row['room']->name }}</td><td class="pr-3">{{ $row['pcs'] }}</td><td class="pr-3">{{ $row['signins'] }}</td>
                            @for ($h = 6; $h <= 22; $h++)
                                @php $v = $row['hours'][$h]; $pct = $row['pcs'] > 0 ? min(100, (int) round($v * 100 / $row['pcs'])) : 0; @endphp
                                <td class="px-1 text-center" title="{{ $v }} of {{ $row['pcs'] }} PCs"><span class="inline-block min-w-[1.6rem] rounded px-1 {{ $v === 0 ? 'text-slate-300' : ($pct >= 70 ? 'bg-emerald-200 text-emerald-900' : 'bg-sky-100 text-sky-900') }}">{{ $v }}</span></td>
                            @endfor
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-ui.card>
    <x-ui.card title="Recent sessions" icon="history" data-run-usage>
        <p class="text-xs text-slate-500">@if ($orgTz)<span>Times are shown in the time zone</span> <span translate="no">{{ $tz }}</span>@else<span>Times are shown in the time zone of your browser:</span> <span translate="no" data-browser-zone>{{ $tz }}</span>@endif</p>
        <ul class="mt-2 divide-y divide-slate-100 text-sm">
            @forelse ($runs as $run)
                <li class="py-2" data-run-usage-row><span translate="no" data-utc="{{ $run->starts_at->utc()->toIso8601String() }}" data-fmt="datetime">{{ $run->starts_at->timezone($tz)->format('Y-m-d H:i') }}</span> &middot; <strong translate="no">{{ $run->title }}</strong> <span translate="no">{{ $rooms[$run->room_id]->name ?? '' }}</span>: <span>{{ $summary[$run->id]['students'] ?? 0 }} user(s) on {{ $summary[$run->id]['pcs'] ?? 0 }} PC(s)</span></li>
            @empty
                <li class="py-2"><x-ui.empty icon="history" title="No sessions have run yet" /></li>
            @endforelse
        </ul>
    </x-ui.card>
@unless ($orgTz)
    <script>
        (function () {
            var zone = ''; try { zone = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
            if (!zone) { return; }
            document.querySelectorAll('[data-browser-zone]').forEach(function (n) { n.textContent = zone; });
            function p(v) { return (v < 10 ? '0' : '') + v; }
            document.querySelectorAll('[data-utc]').forEach(function (n) {
                var d = new Date(n.getAttribute('data-utc')); if (isNaN(d)) { return; }
                n.textContent = d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
            });
        })();
    </script>
    @endunless
</x-classroom.page>

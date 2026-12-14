@php
    $cost = fn ($v) => number_format((float) $v, 2).($currency !== '' ? ' '.$currency : '');
    $partial = $coverage['reporting'] < $coverage['enrolled'];
@endphp
<x-software-usage.page title="Software usage" description="Which licensed programs are really used" :days="$days">
    <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-coverage>
        <x-ui.stat label="PCs reporting usage" :value="$coverage['reporting']" icon="monitor" hint="PCs that sent program usage in this period" />
        <x-ui.stat label="Enrolled PCs" :value="$coverage['enrolled']" icon="monitor" hint="All PCs enrolled in DMS" />
        <x-ui.stat label="Licensed programs watched" :value="count($rows)" icon="package" />
    </section>
    <section class="rounded-2xl border {{ $partial ? 'border-amber-200 bg-amber-50 text-amber-950' : 'border-sky-200 bg-sky-50 text-sky-950' }} p-4 text-sm" data-coverage-note>
        <p>Only PCs with agent 1.14.0 or newer report program usage. Older agents report nothing, so their PCs do not count as users and are never listed as "installed but unused".</p>
        @if ($partial)<p class="mt-1 font-medium">Not every PC reports yet, so the numbers below are lower than the real use. Suggested seats are scaled up by the share of PCs that report.</p>@endif
        <p class="mt-1">No user names are collected: only which program ran on which PC on which day, and for how many minutes.</p>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="font-semibold text-slate-900">Licensed programs</h3>
                <p class="mt-1 text-sm text-slate-600">The programs you pay for. Add a program, say how it is recognized (its file name, such as stats.exe) and how many seats you own. DMS then shows how many PCs really use it.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <x-ui.button size="sm" icon="download" :href="route('admin.software-usage.export', ['days' => $days])">Export CSV</x-ui.button>
                @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.software-usage.create')">Add a licensed program</x-ui.button>@endif
            </div>
        </div>

        @if ($rows === [])
            <div class="mt-4 rounded-xl border border-dashed border-slate-300 p-4 text-sm text-slate-600" data-no-programs>
                <p class="font-medium text-slate-800">No licensed programs yet.</p>
                <p class="mt-1">Open the All programs tab to see what is used most, then choose Track as a licensed program on the ones you pay for.</p>
            </div>
        @else
            <div class="mt-4 overflow-x-auto"><table class="min-w-full text-sm" data-programs-table>
                <thead><tr class="text-left text-xs uppercase text-slate-500">
                    <th class="py-2 pr-3">Program</th><th class="py-2 pr-3">Seats owned</th><th class="py-2 pr-3">Installed on</th><th class="py-2 pr-3">Used on</th>
                    <th class="py-2 pr-3">Total hours</th><th class="py-2 pr-3">Peak PCs on one day</th><th class="py-2 pr-3">Installed but unused</th>
                    <th class="py-2 pr-3">Suggested seats</th><th class="py-2 pr-3">Possible saving</th>
                </tr></thead>
                <tbody>
                @foreach ($rows as $r)
                    @php $p = $r['program']; @endphp
                    <tr class="border-t border-slate-100" data-program="{{ $p->id }}">
                        <td class="py-2 pr-3 font-medium"><a class="underline" translate="no" href="{{ route('admin.software-usage.show', ['programId' => $p->id, 'days' => $days]) }}">{{ $p->name }}</a></td>
                        <td class="py-2 pr-3" data-col="seats">@if ($r['seats_owned'] !== null)<span translate="no">{{ $r['seats_owned'] }}</span>@else<span class="text-slate-500">Not set</span>@endif</td>
                        <td class="py-2 pr-3" data-col="installed">@if ($r['installed_pcs'] !== null)<span translate="no">{{ $r['installed_pcs'] }}</span>@else<span class="text-slate-500" title="Give the installed software name of this program to count installations.">Unknown</span>@endif</td>
                        <td class="py-2 pr-3" data-col="used"><span translate="no">{{ $r['used_pcs'] }}</span></td>
                        <td class="py-2 pr-3" data-col="hours"><span translate="no">{{ number_format($r['total_hours'], 1) }}</span></td>
                        <td class="py-2 pr-3" data-col="peak"><span translate="no">{{ $r['peak_pcs'] }}</span></td>
                        <td class="py-2 pr-3" data-col="unused">@if ($r['unused_installed_pcs'] !== null)<span translate="no">{{ $r['unused_installed_pcs'] }}</span>@else<span class="text-slate-500">Unknown</span>@endif</td>
                        <td class="py-2 pr-3" data-col="suggested">@if ($r['suggested_seats'] !== null)<span translate="no">{{ $r['suggested_seats'] }}</span>@else<span class="text-slate-500">Not enough data</span>@endif</td>
                        <td class="py-2 pr-3" data-col="saving">
                            @if ($r['possible_saving'] !== null)<strong translate="no">{{ $cost($r['possible_saving']) }}</strong>
                            @elseif ($r['spare_seats'] !== null && $r['spare_seats'] > 0)<span><span translate="no">{{ $r['spare_seats'] }}</span> <span>spare seats, no cost set</span></span>
                            @else<span class="text-slate-500">None</span>@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <p class="mt-3 text-xs text-slate-500">Used means the program ran for at least one minute on the PC in the period. Suggested seats are the most PCs that used the program on one day, scaled up when only some PCs report. Installed counts come from the software inventory and need the installed software name of the program; without it they show Unknown.</p>
        @endif
    </section>

    @if ($can['manage'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-currency>
            <h3 class="font-semibold text-slate-900">Currency label</h3>
            <p class="mt-1 text-sm text-slate-600">Free text shown next to costs, for example a currency code or symbol. Nothing is assumed when it is empty.</p>
            <form method="post" action="{{ route('admin.software-usage.settings') }}" class="mt-3 flex flex-wrap items-end gap-2">@csrf
                <input type="hidden" name="days" value="{{ $days }}">
                <label class="text-xs">Currency label<input name="currency" value="{{ old('currency', $currency) }}" maxlength="20" class="mt-1 block w-32 rounded border-slate-300 text-sm"></label>
                <x-ui.button size="sm" type="submit">Save</x-ui.button>
            </form>
        </section>
    @endif
</x-software-usage.page>

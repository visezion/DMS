@php
    $cost = fn ($v) => number_format((float) $v, 2).($currency !== '' ? ' '.$currency : '');
    $partial = $coverage['reporting'] < $coverage['enrolled'];
@endphp
<x-software-usage.page title="Software usage" description="Which licensed programs are really used" :days="$days">
    {{-- Modern view only: the seat rail (partials/modern-desk/software-usage-index); it hides the classic blocks marked data-suidx-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.software-usage-index')
    <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-coverage data-suidx-classic>
        <x-ui.stat label="PCs reporting usage" :value="$coverage['reporting']" icon="monitor" hint="PCs that sent program usage in this period" />
        <x-ui.stat label="Enrolled PCs" :value="$coverage['enrolled']" icon="monitor" hint="All PCs enrolled in DMS" />
        <x-ui.stat label="Licensed programs watched" :value="count($rows)" icon="package" />
    </section>
    <x-ui.alert :tone="$partial ? 'warning' : 'info'" data-coverage-note data-suidx-classic>
        <p>Only PCs with agent 1.14.0 or newer report program usage. Older agents report nothing, so their PCs do not count as users and are never listed as "installed but unused".</p>
        @if ($partial)<p class="mt-1 font-medium">Not every PC reports yet, so the numbers below are lower than the real use. Suggested seats are scaled up by the share of PCs that report.</p>@endif
        <p class="mt-1">No user names are collected: only which program ran on which PC on which day, and for how many minutes.</p>
    </x-ui.alert>

    <x-ui.card title="Licensed programs" description="The programs you pay for. Add a program, say how it is recognized (its file name, such as stats.exe) and how many seats you own. DMS then shows how many PCs really use it." icon="package" data-suidx-classic>
        <x-slot:actions>
            <x-ui.button size="sm" icon="download" :href="route('admin.software-usage.export', ['days' => $days])">Export CSV</x-ui.button>
            @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.software-usage.create')">Add a licensed program</x-ui.button>@endif
        </x-slot:actions>

        @if ($rows === [])
            <x-ui.empty icon="package" title="No licensed programs yet." text="Open the All programs tab to see what is used most, then choose Track as a licensed program on the ones you pay for." data-no-programs>
                <x-ui.button size="sm" icon="activity" :href="route('admin.software-usage.all', ['days' => $days])">All programs</x-ui.button>
                @if ($can['manage'])<x-ui.button variant="primary" size="sm" icon="plus" :href="route('admin.software-usage.create')">Add a licensed program</x-ui.button>@endif
            </x-ui.empty>
        @else
            <div class="ds-table-wrap"><table class="ds-table" data-programs-table>
                <thead><tr>
                    <th>Program</th><th>Seats owned</th><th>Installed on</th><th>Used on</th>
                    <th>Total hours</th><th>Peak PCs on one day</th><th>Installed but unused</th>
                    <th>Suggested seats</th><th>Possible saving</th>
                </tr></thead>
                <tbody>
                @foreach ($rows as $r)
                    @php $p = $r['program']; @endphp
                    <tr data-program="{{ $p->id }}">
                        <td class="font-medium"><a class="underline" translate="no" href="{{ route('admin.software-usage.show', ['programId' => $p->id, 'days' => $days]) }}">{{ $p->name }}</a></td>
                        <td data-col="seats">@if ($r['seats_owned'] !== null)<span translate="no">{{ $r['seats_owned'] }}</span>@else<span class="text-slate-500">Not set</span>@endif</td>
                        <td data-col="installed">@if ($r['installed_pcs'] !== null)<span translate="no">{{ $r['installed_pcs'] }}</span>@else<span class="text-slate-500" title="Give the installed software name of this program to count installations.">Unknown</span>@endif</td>
                        <td data-col="used"><span translate="no">{{ $r['used_pcs'] }}</span></td>
                        <td data-col="hours"><span translate="no">{{ number_format($r['total_hours'], 1) }}</span></td>
                        <td data-col="peak"><span translate="no">{{ $r['peak_pcs'] }}</span></td>
                        <td data-col="unused">@if ($r['unused_installed_pcs'] !== null)<span translate="no">{{ $r['unused_installed_pcs'] }}</span>@else<span class="text-slate-500">Unknown</span>@endif</td>
                        <td data-col="suggested">@if ($r['suggested_seats'] !== null)<span translate="no">{{ $r['suggested_seats'] }}</span>@else<span class="text-slate-500">Not enough data</span>@endif</td>
                        <td data-col="saving">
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
    </x-ui.card>

    @if ($can['manage'])
        <x-ui.card title="Currency label" description="Free text shown next to costs, for example a currency code or symbol. Nothing is assumed when it is empty." icon="settings" data-currency data-suidx-classic>
            <form method="post" action="{{ route('admin.software-usage.settings') }}" class="flex flex-wrap items-end gap-2">@csrf
                <input type="hidden" name="days" value="{{ $days }}">
                <label class="text-xs">Currency label<input name="currency" value="{{ old('currency', $currency) }}" maxlength="20" class="ds-input mt-1 block w-32"></label>
                <x-ui.button size="sm" type="submit">Save</x-ui.button>
            </form>
        </x-ui.card>
    @endif
</x-software-usage.page>

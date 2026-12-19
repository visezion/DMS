@php
    $cost = fn ($v) => number_format((float) $v, 2).($currency !== '' ? ' '.$currency : '');
    $maxPcs = max(1, (int) ($s['per_day']->max('pcs') ?? 1));
    $maxMinutes = max(1, (int) ($s['per_day']->max('minutes') ?? 1));
    $perPc = $s['per_pc']->sortByDesc(fn ($r) => (int) $r->minutes)->values();
    $unused = $s['unused_installed_ids'];
@endphp
<x-software-usage.page :title="$program->name" docTitle="Licensed program" :dataTitle="true" description="Use of this licensed program on your PCs" :days="$days" periodRoute="admin.software-usage.show" :periodParams="['programId' => $program->id]">
    {{-- Modern view only: the usage timeline (partials/modern-desk/software-usage-show); it hides the classic blocks marked data-sushow-classic. --}}
    @include('partials.modern-desk.assets-kit')
    @include('partials.modern-desk.software-usage-show')
    <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-program-stats data-sushow-classic>
        <x-ui.stat label="Seats owned" :value="$s['seats_owned'] ?? '-'" icon="package" noTranslate />
        <x-ui.stat label="Used on PCs" :value="$s['used_pcs']" icon="monitor" noTranslate />
        <x-ui.stat label="Total hours" :value="number_format($s['total_hours'], 1)" icon="clock" noTranslate />
        <x-ui.stat label="Peak PCs on one day" :value="$s['peak_pcs']" icon="activity" noTranslate />
        <x-ui.stat label="Installed on PCs" :value="$s['installed_pcs'] ?? 'Unknown'" icon="monitor" :hint="$s['installed_pcs'] === null ? 'Give the installed software name of this program to count installations.' : null" :noTranslate="$s['installed_pcs'] !== null" />
        <x-ui.stat label="Installed but unused" :value="$s['unused_installed_pcs'] ?? 'Unknown'" icon="monitor" :noTranslate="$s['unused_installed_pcs'] !== null" />
        <x-ui.stat label="Suggested seats" :value="$s['suggested_seats'] ?? 'Not enough data'" icon="package" :noTranslate="$s['suggested_seats'] !== null" />
        <x-ui.stat label="Possible saving" :value="$s['possible_saving'] !== null ? $cost($s['possible_saving']) : 'None'" icon="activity" :noTranslate="$s['possible_saving'] !== null" />
    </section>
    @if ($coverage['reporting'] < $coverage['enrolled'])
        <x-ui.alert tone="warning" data-coverage-note data-sushow-classic>
            <span>PCs reporting usage:</span> <strong translate="no">{{ $coverage['reporting'] }}</strong> <span>of</span> <strong translate="no">{{ $coverage['enrolled'] }}</strong>.
            <span>Only PCs with agent 1.14.0 or newer report usage. The suggested seats are scaled up by this share.</span>
        </x-ui.alert>
    @endif

    <x-ui.card title="How it is recognized" icon="search" data-sushow-classic>
        <x-slot:actions>
            @if ($can['manage'])<x-ui.button size="sm" icon="pencil" :href="route('admin.software-usage.edit', ['programId' => $program->id])">Edit</x-ui.button>@endif
        </x-slot:actions>
        <div>
            <div>
                <p class="text-sm text-slate-600"><span>Program files:</span> <span class="font-mono" translate="no">{{ implode(', ', $program->exeNames()) }}</span>
                    @if ($program->match_path_contains)<br><span>Path contains:</span> <span class="font-mono" translate="no">{{ $program->match_path_contains }}</span>@endif
                    @if ($program->match_name_contains)<br><span>Installed software name contains:</span> <span translate="no">{{ $program->match_name_contains }}</span>@endif
                    @if ($program->cost_per_seat !== null)<br><span>Cost per seat:</span> <span translate="no">{{ $cost($program->cost_per_seat) }}</span>@endif
                </p>
                @if ($program->notes)<p class="mt-1 text-sm text-slate-600" translate="no">{{ $program->notes }}</p>@endif
            </div>
        </div>
    </x-ui.card>

    <x-ui.card title="PCs and hours per day" icon="activity" data-per-day data-sushow-classic>
        @if ($s['per_day']->isEmpty())
            <x-ui.empty icon="activity" title="No use of this program was reported in this period." data-no-usage />
        @else
            <div class="ds-table-wrap max-h-96 overflow-auto"><table class="ds-table">
                <thead><tr><th>Day</th><th>PCs</th><th></th><th>Hours</th><th></th></tr></thead>
                <tbody>
                @foreach ($s['per_day']->sortByDesc('day') as $d)
                    <tr data-day="{{ substr((string) $d->day, 0, 10) }}">
                        <td translate="no">{{ substr((string) $d->day, 0, 10) }}</td>
                        <td translate="no">{{ (int) $d->pcs }}</td>
                        <td class="w-40"><div class="h-2 rounded bg-sky-600" style="width: {{ round(100 * (int) $d->pcs / $maxPcs) }}%"></div></td>
                        <td translate="no">{{ number_format(((int) $d->minutes) / 60, 1) }}</td>
                        <td class="w-40"><div class="h-2 rounded bg-emerald-600" style="width: {{ round(100 * (int) $d->minutes / $maxMinutes) }}%"></div></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-ui.card>

    <x-ui.card title="PCs that used it" icon="monitor" data-using-pcs data-sushow-classic>
        @if ($perPc->isEmpty())
            <x-ui.empty icon="monitor" title="No PC used this program in this period." />
        @else
            <div class="ds-table-wrap max-h-96 overflow-auto"><table class="ds-table">
                <thead><tr><th>PC</th><th>Hours</th><th>Launches</th><th>Last used</th></tr></thead>
                <tbody>
                @foreach ($perPc as $r)
                    <tr data-pc="{{ $r->device_id }}">
                        <td><a class="underline" translate="no" href="{{ route('admin.devices.show', ['deviceId' => $r->device_id]) }}">{{ $hosts[$r->device_id] ?? $r->device_id }}</a></td>
                        <td translate="no">{{ number_format(((int) $r->minutes) / 60, 1) }}</td>
                        <td translate="no">{{ (int) $r->launches }}</td>
                        <td translate="no">{{ substr((string) $r->last_day, 0, 10) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-ui.card>

    <x-ui.card title="PCs that have it installed but did not use it" icon="triangle-alert" data-unused-pcs data-sushow-classic>
        @if ($unused === null)
            <x-ui.alert tone="info" data-unused-unknown>This cannot be known yet. Edit the program and give the installed software name (as Windows lists it), and make sure the PCs have a software inventory.</x-ui.alert>
        @elseif ($unused === [])
            <x-ui.empty icon="circle-check" title="Every PC that reports usage and has the program installed used it in this period." />
        @else
            <p class="text-sm text-slate-600">Only PCs that report usage are listed. DMS never removes a program by itself: open a PC to decide.</p>
            <ul class="mt-3 columns-2 text-sm md:columns-3">
                @foreach ($unused as $deviceId)
                    <li data-unused-pc="{{ $deviceId }}"><a class="underline" translate="no" href="{{ route('admin.devices.show', ['deviceId' => $deviceId]) }}">{{ $hosts[$deviceId] ?? $deviceId }}</a></li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>
</x-software-usage.page>

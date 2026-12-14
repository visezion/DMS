@php
    $cost = fn ($v) => number_format((float) $v, 2).($currency !== '' ? ' '.$currency : '');
    $maxPcs = max(1, (int) ($s['per_day']->max('pcs') ?? 1));
    $maxMinutes = max(1, (int) ($s['per_day']->max('minutes') ?? 1));
    $perPc = $s['per_pc']->sortByDesc(fn ($r) => (int) $r->minutes)->values();
    $unused = $s['unused_installed_ids'];
@endphp
<x-software-usage.page :title="$program->name" docTitle="Licensed program" :dataTitle="true" description="Use of this licensed program on your PCs" :days="$days" periodRoute="admin.software-usage.show" :periodParams="['programId' => $program->id]">
    <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-program-stats>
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
        <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" data-coverage-note>
            <span>PCs reporting usage:</span> <strong translate="no">{{ $coverage['reporting'] }}</strong> <span>of</span> <strong translate="no">{{ $coverage['enrolled'] }}</strong>.
            <span>Only PCs with agent 1.14.0 or newer report usage. The suggested seats are scaled up by this share.</span>
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h3 class="font-semibold text-slate-900">How it is recognized</h3>
                <p class="mt-1 text-sm text-slate-600"><span>Program files:</span> <span class="font-mono" translate="no">{{ implode(', ', $program->exeNames()) }}</span>
                    @if ($program->match_path_contains)<br><span>Path contains:</span> <span class="font-mono" translate="no">{{ $program->match_path_contains }}</span>@endif
                    @if ($program->match_name_contains)<br><span>Installed software name contains:</span> <span translate="no">{{ $program->match_name_contains }}</span>@endif
                    @if ($program->cost_per_seat !== null)<br><span>Cost per seat:</span> <span translate="no">{{ $cost($program->cost_per_seat) }}</span>@endif
                </p>
                @if ($program->notes)<p class="mt-1 text-sm text-slate-600" translate="no">{{ $program->notes }}</p>@endif
            </div>
            @if ($can['manage'])<x-ui.button size="sm" icon="pencil" :href="route('admin.software-usage.edit', ['programId' => $program->id])">Edit</x-ui.button>@endif
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-per-day>
        <h3 class="font-semibold text-slate-900">PCs and hours per day</h3>
        @if ($s['per_day']->isEmpty())
            <p class="mt-2 text-sm text-slate-600" data-no-usage>No use of this program was reported in this period.</p>
        @else
            <div class="mt-3 max-h-96 overflow-auto"><table class="min-w-full text-sm">
                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">Day</th><th class="py-2 pr-3">PCs</th><th class="py-2 pr-3"></th><th class="py-2 pr-3">Hours</th><th class="py-2 pr-3"></th></tr></thead>
                <tbody>
                @foreach ($s['per_day']->sortByDesc('day') as $d)
                    <tr class="border-t border-slate-100" data-day="{{ substr((string) $d->day, 0, 10) }}">
                        <td class="py-1 pr-3" translate="no">{{ substr((string) $d->day, 0, 10) }}</td>
                        <td class="py-1 pr-3" translate="no">{{ (int) $d->pcs }}</td>
                        <td class="py-1 pr-3 w-40"><div class="h-2 rounded bg-sky-600" style="width: {{ round(100 * (int) $d->pcs / $maxPcs) }}%"></div></td>
                        <td class="py-1 pr-3" translate="no">{{ number_format(((int) $d->minutes) / 60, 1) }}</td>
                        <td class="py-1 pr-3 w-40"><div class="h-2 rounded bg-emerald-600" style="width: {{ round(100 * (int) $d->minutes / $maxMinutes) }}%"></div></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-using-pcs>
        <h3 class="font-semibold text-slate-900">PCs that used it</h3>
        @if ($perPc->isEmpty())
            <p class="mt-2 text-sm text-slate-600">No PC used this program in this period.</p>
        @else
            <div class="mt-3 max-h-96 overflow-auto"><table class="min-w-full text-sm">
                <thead><tr class="text-left text-xs uppercase text-slate-500"><th class="py-2 pr-3">PC</th><th class="py-2 pr-3">Hours</th><th class="py-2 pr-3">Launches</th><th class="py-2 pr-3">Last used</th></tr></thead>
                <tbody>
                @foreach ($perPc as $r)
                    <tr class="border-t border-slate-100" data-pc="{{ $r->device_id }}">
                        <td class="py-1 pr-3"><a class="underline" translate="no" href="{{ route('admin.devices.show', ['deviceId' => $r->device_id]) }}">{{ $hosts[$r->device_id] ?? $r->device_id }}</a></td>
                        <td class="py-1 pr-3" translate="no">{{ number_format(((int) $r->minutes) / 60, 1) }}</td>
                        <td class="py-1 pr-3" translate="no">{{ (int) $r->launches }}</td>
                        <td class="py-1 pr-3" translate="no">{{ substr((string) $r->last_day, 0, 10) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-unused-pcs>
        <h3 class="font-semibold text-slate-900">PCs that have it installed but did not use it</h3>
        @if ($unused === null)
            <p class="mt-2 text-sm text-slate-600" data-unused-unknown>This cannot be known yet. Edit the program and give the installed software name (as Windows lists it), and make sure the PCs have a software inventory.</p>
        @elseif ($unused === [])
            <p class="mt-2 text-sm text-slate-600">Every PC that reports usage and has the program installed used it in this period.</p>
        @else
            <p class="mt-1 text-sm text-slate-600">Only PCs that report usage are listed. DMS never removes a program by itself: open a PC to decide.</p>
            <ul class="mt-3 columns-2 text-sm md:columns-3">
                @foreach ($unused as $deviceId)
                    <li data-unused-pc="{{ $deviceId }}"><a class="underline" translate="no" href="{{ route('admin.devices.show', ['deviceId' => $deviceId]) }}">{{ $hosts[$deviceId] ?? $deviceId }}</a></li>
                @endforeach
            </ul>
        @endif
    </section>
</x-software-usage.page>

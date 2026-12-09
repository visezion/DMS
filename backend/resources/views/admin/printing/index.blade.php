<x-printing.page title="Printing" description="Printers on your PCs, in one place">
    @unless ($summary['enabled'])
        <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" data-printing-off>
            Printing is turned off. No printer is sent to any PC.
            @if ($can['manage']) <a class="underline" href="{{ route('admin.printing.settings') }}">Turn it on in Settings</a>. @endif
        </section>
    @endunless
    @if ($summary['authority'] === 'papercut_print_deploy')
        <section class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950">PaperCut Print Deploy manages the printers. DMS only sends the PaperCut client settings and never adds or removes a printer.</section>
    @endif
    <section class="grid gap-3 sm:grid-cols-4">
        <x-ui.stat label="Printers" :value="$summary['printers']" :href="route('admin.printing.printers.index')" icon="printer" />
        <x-ui.stat label="Turned on" :value="$summary['printers_enabled']" icon="circle-check" />
        <x-ui.stat label="Assignments" :value="$summary['assignments']" icon="users" />
        <x-ui.stat label="PCs refused" :value="($summary['by_status']['refused'] ?? 0)" :tone="($summary['by_status']['refused'] ?? 0) > 0 ? 'warning' : null" icon="triangle-alert" />
    </section>
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-sync-status>
        <h3 class="font-semibold text-slate-900">PCs by printer sync status</h3>
        @php $labels = ['idle' => 'Waiting', 'queued' => 'Sent to the PC', 'applied' => 'Done', 'partial' => 'Partly done', 'failed' => 'Failed', 'refused' => 'Refused']; @endphp
        @if (array_sum($summary['by_status']) === 0)
            <p class="mt-2 text-sm text-slate-600">No PC has been given a printer yet.</p>
        @else
            <ul class="mt-2 grid gap-2 text-sm sm:grid-cols-3">
                @foreach ($labels as $key => $label)
                    <li class="flex justify-between rounded-lg border border-slate-200 px-3 py-2"><span>{{ $label }}</span><strong>{{ $summary['by_status'][$key] ?? 0 }}</strong></li>
                @endforeach
            </ul>
        @endif
    </section>
    @if ($summary['refused'] !== [])
        <section class="rounded-2xl border border-amber-200 bg-amber-50 p-5 shadow-sm" data-refusals>
            <h3 class="font-semibold text-amber-950">PCs that cannot get printers</h3>
            <ul class="mt-2 space-y-1 text-sm text-amber-950">
                @foreach ($summary['refused'] as $r)
                    <li><a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $r['device_id']]) }}">{{ $r['hostname'] }}</a>: {{ $r['reason'] }}</li>
                @endforeach
            </ul>
        </section>
    @endif
    @if (class_exists(\App\Services\Printing\PaperCutStatus::class))
        @includeIf('admin.printing.partials.papercut')
    @endif
</x-printing.page>

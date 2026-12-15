<x-printing.page title="Printing" description="Printers on your PCs, in one place">
    @php
        $allDone = $setupSummary['done'] === $setupSummary['total'];
        $heroTone = ! $summary['enabled'] ? 'warning' : ((($summary['by_status']['refused'] ?? 0) + ($summary['by_status']['failed'] ?? 0)) > 0 ? 'warning' : ($allDone ? 'success' : 'accent'));
    @endphp
    <x-ui.hero :tone="$heroTone" icon="printer" :title="$summary['enabled'] ? 'Printing is on' : 'Printing is off'" :text="$allDone ? 'Printing is set up.' : 'Finish the steps below to give printers to your PCs.'" data-printing-hero>
        <div class="flex flex-wrap items-center gap-2">
            <x-ui.badge :tone="$summary['enabled'] ? 'success' : 'warning'" :label="$summary['enabled'] ? 'Turned on' : 'Turned off'" />
            @if ($can['manage'] && ! $summary['enabled'])<x-ui.button variant="primary" size="sm" icon="power" :href="route('admin.printing.settings')">Turn it on in Settings</x-ui.button>@endif
            @if ($can['manage'] && $summary['authority'] !== 'papercut_print_deploy')<x-ui.button size="sm" icon="plus" :href="route('admin.printing.printers.create')">Add a printer</x-ui.button>@endif
        </div>
        <x-slot:aside>
            <x-ui.progress :ring="true" :size="96" :value="$setupSummary['done']" :max="max(1, $setupSummary['total'])" label="Setup steps done" :tone="$allDone ? 'success' : null" />
        </x-slot:aside>
    </x-ui.hero>
    <x-ui.card title="Set up printing" icon="list-checks" data-printing-setup>
        <details @if (! $allDone) open @endif>
            <summary class="cursor-pointer text-sm">
                <strong>{{ $setupSummary['done'] }} of {{ $setupSummary['total'] }} steps done.</strong>
                @if ($setupSummary['next'])
                    <span>Next step:</span> <span>{{ $setupSummary['next']['todo'] }}</span>
                @else
                    Printing is set up. The optional step below is for PaperCut.
                @endif
            </summary>
            <ol class="mt-3 space-y-2" data-printing-setup-steps>
                @foreach ($setup as $step)
                    <li class="flex items-start gap-3 rounded-xl border p-3 {{ $step['done'] ? 'border-emerald-200 bg-emerald-50/50' : (($setupSummary['next']['key'] ?? null) === $step['key'] ? 'border-sky-300 bg-sky-50' : 'border-slate-200') }}" data-printing-setup-step="{{ $step['key'] }}" data-done="{{ $step['done'] ? '1' : '0' }}">
                        <x-icon :name="$step['done'] ? 'circle-check' : ($step['optional'] ? 'circle-dashed' : 'circle-x')" :size="20" class="{{ $step['done'] ? 'text-emerald-600' : 'text-slate-400' }} mt-0.5 shrink-0" />
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium">{{ $step['title'] }}@if ($step['optional']) <span class="text-xs font-normal text-slate-500">(optional)</span>@endif</p>
                            <p class="text-xs text-slate-600">{{ $step['detail'] }}</p>
                            @if (! empty($step['items']))<ul class="mt-1 list-disc pl-5 text-xs text-slate-600">@foreach ($step['items'] as $item)<li>{{ $item }}</li>@endforeach</ul>@endif
                            @if ($step['key'] === 'server' && ! $step['done'] && $can['manage'])
                                <form method="post" action="{{ route('admin.printing.servers.no-server') }}" class="mt-2">@csrf<input type="hidden" name="value" value="1"><button type="submit" class="text-xs underline" data-no-server>I only use direct network printers</button></form>
                            @endif
                            @if ($step['key'] === 'server' && $noServer && $can['manage'])
                                <form method="post" action="{{ route('admin.printing.servers.no-server') }}" class="mt-2">@csrf<input type="hidden" name="value" value="0"><button type="submit" class="text-xs underline">I use a print server after all</button></form>
                            @endif
                        </div>
                        @if (! $step['done'] && $step['url'])
                            <x-ui.button :href="$step['url']" size="sm" class="shrink-0">{{ $step['action'] }}</x-ui.button>
                        @endif
                    </li>
                @endforeach
            </ol>
        </details>
    </x-ui.card>
    @unless ($summary['enabled'])
        <x-ui.alert tone="warning" data-printing-off>
            Printing is turned off. No printer is sent to any PC.
            @if ($can['manage']) <a class="underline" href="{{ route('admin.printing.settings') }}">Turn it on in Settings</a>. @endif
        </x-ui.alert>
    @endunless
    @if ($summary['authority'] === 'papercut_print_deploy')
        <x-ui.alert tone="info">PaperCut Print Deploy manages the printers. DMS only sends the PaperCut client settings and never adds or removes a printer.</x-ui.alert>
    @endif
    @if ($summary['authority'] !== 'papercut_print_deploy')
    <section class="ds-stats">
        <x-ui.stat label="Printers" :value="$summary['printers']" :href="route('admin.printing.printers.index')" icon="printer" />
        <x-ui.stat label="Turned on" :value="$summary['printers_enabled']" icon="circle-check" />
        <x-ui.stat label="Print profiles" :value="$summary['profiles'] ?? 0" :href="route('admin.printing.profiles.index')" icon="sliders-horizontal" />
        <x-ui.stat label="Assignments" :value="$summary['assignments'] + ($summary['profile_assignments'] ?? 0)" icon="users" />
        <x-ui.stat label="PCs refused" :value="($summary['by_status']['refused'] ?? 0)" :href="route('admin.printing.pcs', ['status' => 'refused'])" :tone="($summary['by_status']['refused'] ?? 0) > 0 ? 'warning' : null" icon="triangle-alert" />
    </section>
    @endif
    <x-ui.card title="PCs by printer sync status" icon="refresh-cw" data-sync-status>
        @php $labels = ['idle' => 'Waiting', 'queued' => 'Sent to the PC', 'applied' => 'Done', 'partial' => 'Partly done', 'failed' => 'Failed', 'refused' => 'Refused']; @endphp
        @if (array_sum($summary['by_status']) === 0)
            <x-ui.empty icon="monitor" title="No PC has been given a printer yet." />
        @else
            <ul class="grid gap-2 text-sm sm:grid-cols-3">
                @foreach ($labels as $key => $label)
                    <li><a href="{{ route('admin.printing.pcs', ['status' => $key]) }}" class="flex justify-between rounded-lg border px-3 py-2 hover:bg-slate-50 {{ in_array($key, ['failed', 'partial'], true) && ($summary['by_status'][$key] ?? 0) > 0 ? 'border-rose-200 bg-rose-50/50' : 'border-slate-200' }}" data-sync-status-link="{{ $key }}"><span>{{ $label }}</span><strong>{{ $summary['by_status'][$key] ?? 0 }}</strong></a></li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>
    @if ($summary['refused'] !== [])
        <x-ui.card id="refusals" title="PCs that cannot get printers" icon="triangle-alert" data-refusals style="border-color: var(--ds-warning-bd)">
            <ul class="space-y-1 text-sm">
                @foreach ($summary['refused'] as $r)
                    <li><a class="underline" href="{{ route('admin.devices.show', ['deviceId' => $r['device_id']]) }}" translate="no">{{ $r['hostname'] }}</a><span>:</span> <span>{{ $r['reason'] }}</span>@if ($r['agent_old']) <a class="underline" href="{{ route('admin.agent') }}">Update the agent</a>@endif</li>
                @endforeach
            </ul>
            @if ($summary['refused_total'] > count($summary['refused']))
                <p class="mt-2 text-xs text-slate-600">Only the first {{ count($summary['refused']) }} of {{ $summary['refused_total'] }} PCs are listed.</p>
            @endif
        </x-ui.card>
    @else
        <x-ui.card id="refusals" title="PCs that cannot get printers" icon="circle-check">
            <p class="text-sm text-slate-600">No PC has been refused.</p>
        </x-ui.card>
    @endif
    @if (($summary['agent_old_waiting'] ?? 0) > 0)
        <p class="text-sm text-slate-600" data-agent-old-waiting><strong>{{ $summary['agent_old_waiting'] }}</strong> @if ($summary['refused_total'] > 0)<span>other PC(s) need agent</span>@else<span>PC(s) need agent</span>@endif <span translate="no">{{ $summary['min_agent'] }}</span> <span>before they can get printers.</span> @if (($summary['authority'] ?? 'dms') === 'papercut_print_deploy')<span>DMS has nothing to send them yet (the PaperCut connector is off or no client package is chosen), so they are not refused.</span>@else<span>No printer is assigned to these PCs, nor to a group they are in, so they are not refused.</span>@endif <a class="underline" href="{{ route('admin.agent') }}">Update the agent</a></p>
    @endif
    @if (class_exists(\App\Services\Printing\PaperCutStatus::class))
        @includeIf('admin.printing.partials.papercut')
    @endif
</x-printing.page>

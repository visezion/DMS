@php
    $canView = auth()->user()?->hasPermission('printing.view');
    $info = $canView ? app(\App\Services\Printing\PrintingOverview::class)->forGroup($group) : null;
@endphp
@if ($info)
<section class="group-detail-panel rounded-2xl border border-slate-200 bg-white p-4 mb-4" data-group-printing>
    <h3 class="font-semibold text-slate-900">Printers of this group</h3>
    @if (! $info['enabled'])<p class="mt-1 text-xs text-slate-500">Printing is turned off for this organization.</p>@endif
    @forelse ($info['printers'] as $p)
        <p class="mt-1 text-sm"><a class="underline" href="{{ auth()->user()?->hasPermission('printing.manage') ? route('admin.printing.printers.edit', ['printerId' => $p->id]) : route('admin.printing.printers.index') }}"><span translate="no">{{ $p->name }}</span></a> (<span>{{ \App\Services\Printing\PrintStatusText::kind($p->kind) }}</span>)</p>
    @empty
        <p class="mt-1 text-sm text-slate-600">No printers are assigned to this group.</p>
    @endforelse
    @if ($info['printers']->isNotEmpty())
        <p class="mt-2 text-xs text-slate-500"><span>Each printer reaches the PCs of this group. Assign printers on the printer's page.</span> <span>PCs in this group:</span> <strong>{{ $info['members'] }}</strong>@if ($info['blocked'] > 0)<span>, of which</span> <strong>{{ $info['blocked'] }}</strong> <span>cannot get printers yet (agent too old or not Windows).</span>@endif</p>
    @else
        <p class="mt-2 text-xs text-slate-500">Assign printers on the printer's page.</p>
    @endif
    @if ($info['authority'] === 'papercut_print_deploy')
        <p class="mt-2 text-xs text-sky-900">PaperCut Print Deploy manages the printers. DMS only sends the PaperCut client settings and never adds or removes a printer.</p>
    @endif
</section>
@endif

@php
    $canView = auth()->user()?->hasPermission('printing.view');
    $info = $canView ? app(\App\Services\Printing\PrintingOverview::class)->forGroup($group) : null;
@endphp
@if ($info)
<section class="group-detail-panel rounded-2xl border border-slate-200 bg-white p-4 mb-4" data-group-printing>
    <h3 class="font-semibold text-slate-900">Printers of this group</h3>
    @if (! $info['enabled'])<p class="mt-1 text-xs text-slate-500">Printing is turned off for this organization.</p>@endif
    @forelse ($info['printers'] as $p)
        <p class="mt-1 text-sm"><a class="underline" href="{{ auth()->user()?->hasPermission('printing.manage') ? route('admin.printing.printers.edit', ['printerId' => $p->id]) : route('admin.printing.printers.index') }}">{{ $p->name }}</a> ({{ strtoupper($p->kind) }})</p>
    @empty
        <p class="mt-1 text-sm text-slate-600">No printers are assigned to this group.</p>
    @endforelse
    <p class="mt-2 text-xs text-slate-500">Each printer reaches the {{ $info['members'] }} PC(s) in this group. Assign printers on the printer's page.</p>
</section>
@endif

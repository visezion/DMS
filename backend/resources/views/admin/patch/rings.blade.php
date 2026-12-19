@php
    $kinds = ['pilot' => 'Pilot (first, small group)', 'broad' => 'Broad (most PCs)', 'late' => 'Late (critical or fragile PCs)'];
    $sevs = ['critical', 'important', 'moderate', 'low'];
    $classes = ['security' => 'Security', 'critical' => 'Critical', 'rollup' => 'Rollups', 'update' => 'Other updates', 'definition' => 'Definitions'];
@endphp
<x-patch.page title="Rings" description="Roll updates out in steps" help="Rings roll updates out in steps: a pilot group first, then everyone, then the PCs that must not break. Each ring has its own Windows Update settings and approval rule.">
    @include('partials.modern-desk.ops-patch-rings')
    @foreach ($rings as $ring)
        @php $rule = $ring->auto_approve ?? []; @endphp
        <x-ui.card data-ring-row data-ring-id="{{ $ring->id }}" data-ring-name="{{ $ring->name }}">
            <div class="flex flex-wrap items-center justify-between gap-2" data-ring-head>
                <h3 class="ds-card__title"><x-icon name="layers" :size="16" /><span translate="no">{{ $ring->name }}</span></h3>
                <span class="flex flex-wrap gap-1">
                    <x-ui.badge tone="info" icon="layers">{{ ['pilot' => 'Pilot', 'broad' => 'Broad', 'late' => 'Late'][$ring->kind] ?? $ring->kind }}</x-ui.badge>
                    <x-ui.badge tone="neutral" icon="monitor">{{ $ringDevices[$ring->id] ?? 0 }} {{ ($ringDevices[$ring->id] ?? 0) === 1 ? 'PC' : 'PCs' }}</x-ui.badge>
                    <x-ui.badge :tone="$ring->requires_approval ? 'warning' : 'danger'">{{ $ring->requires_approval ? 'needs approval' : 'installs everything not declined' }}</x-ui.badge>
                </span>
            </div>
            @if ($can['approve'])
                @include('admin.patch.partials.ring-form', ['ring' => $ring, 'groups' => $groups, 'kinds' => $kinds, 'sevs' => $sevs, 'classes' => $classes, 'rule' => $rule, 'action' => route('admin.patch.rings.update', ['ringId' => $ring->id])])
                <form method="post" action="{{ route('admin.patch.rings.delete', ['ringId' => $ring->id]) }}" class="mt-3 border-t border-slate-200 pt-3" onsubmit="return confirm('Delete this ring?');">@csrf<x-ui.button variant="danger" size="sm" icon="trash-2" type="submit">Delete this ring</x-ui.button></form>
            @else
                <p class="mt-2 text-sm text-slate-600">Quality updates wait {{ $ring->quality_deferral_days }} day(s), feature updates {{ $ring->feature_deferral_days }} day(s).</p>
            @endif
        </x-ui.card>
    @endforeach
    @if ($can['approve'])
        <x-ui.card title="Add a ring" icon="plus" data-new-ring>
            @include('admin.patch.partials.ring-form', ['ring' => null, 'groups' => $groups, 'kinds' => $kinds, 'sevs' => $sevs, 'classes' => $classes, 'rule' => [], 'action' => route('admin.patch.rings.store')])
        </x-ui.card>
    @endif
</x-patch.page>

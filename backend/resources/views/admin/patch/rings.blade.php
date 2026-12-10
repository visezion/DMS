@php
    $kinds = ['pilot' => 'Pilot (first, small group)', 'broad' => 'Broad (most PCs)', 'late' => 'Late (critical or fragile PCs)'];
    $sevs = ['critical', 'important', 'moderate', 'low'];
    $classes = ['security' => 'Security', 'critical' => 'Critical', 'rollup' => 'Rollups', 'update' => 'Other updates', 'definition' => 'Definitions'];
@endphp
<x-patch.page title="Rings" description="Roll updates out in steps" help="Rings roll updates out in steps: a pilot group first, then everyone, then the PCs that must not break. Each ring has its own Windows Update settings and approval rule.">
    @foreach ($rings as $ring)
        @php $rule = $ring->auto_approve ?? []; @endphp
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-ring-row data-ring-name="{{ $ring->name }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-lg font-semibold text-slate-900" translate="no">{{ $ring->name }}</h3>
                <span class="flex flex-wrap gap-1">
                    <x-protection.badge tone="sky">{{ ['pilot' => 'Pilot', 'broad' => 'Broad', 'late' => 'Late'][$ring->kind] ?? $ring->kind }}</x-protection.badge>
                    <x-protection.badge tone="slate">{{ $ringDevices[$ring->id] ?? 0 }} PC(s)</x-protection.badge>
                    <x-protection.badge :tone="$ring->requires_approval ? 'amber' : 'rose'">{{ $ring->requires_approval ? 'needs approval' : 'installs everything not declined' }}</x-protection.badge>
                </span>
            </div>
            @if ($can['approve'])
                @include('admin.patch.partials.ring-form', ['ring' => $ring, 'groups' => $groups, 'kinds' => $kinds, 'sevs' => $sevs, 'classes' => $classes, 'rule' => $rule, 'action' => route('admin.patch.rings.update', ['ringId' => $ring->id])])
                <form method="post" action="{{ route('admin.patch.rings.delete', ['ringId' => $ring->id]) }}" class="mt-2" onsubmit="return confirm('Delete this ring?');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Delete this ring</button></form>
            @else
                <p class="mt-2 text-sm text-slate-600">Quality updates wait {{ $ring->quality_deferral_days }} day(s), feature updates {{ $ring->feature_deferral_days }} day(s).</p>
            @endif
        </section>
    @endforeach
    @if ($can['approve'])
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-new-ring>
            <h3 class="text-lg font-semibold text-slate-900">Add a ring</h3>
            @include('admin.patch.partials.ring-form', ['ring' => null, 'groups' => $groups, 'kinds' => $kinds, 'sevs' => $sevs, 'classes' => $classes, 'rule' => [], 'action' => route('admin.patch.rings.store')])
        </section>
    @endif
</x-patch.page>

@php
    use App\Services\Protection\ProtectionStatus;
    use App\Support\Protection\ProtectionFormat;

    $activeStatus = $filters['status'] ?? [];
    $totalAll = array_sum($statusCounts);
    $query = request()->query();
    unset($query['page']);
    $tabUrl = fn (?string $status) => route('admin.protection.groups.show', ['groupId' => $group->id] + array_filter(array_merge($query, ['status' => $status]), fn ($v) => $v !== null && $v !== ''));
    $bulkFilters = ['group_id' => $group->id] + $filters;
@endphp
<x-protection.page :title="$group->name" description="Members and their status" help="Members of this group with their protection status. Choose an action for selected members, or for every member of the group.">
    <x-slot:actions>
        <a href="{{ route('admin.protection.groups') }}" class="pr-btn pr-btn-secondary">All groups</a>
        @if ($can['groups_read'])
            <a href="{{ route('admin.groups.show', ['groupId' => $group->id]) }}" class="pr-btn pr-btn-secondary">Group page</a>
        @endif
    </x-slot:actions>

    @include('partials.modern-desk.protection-group-detail', ['totalAll' => $totalAll, 'activeStatus' => $activeStatus, 'tabUrl' => $tabUrl])

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <nav class="flex flex-wrap gap-2" aria-label="Filter members by status" data-x-classic-gd>
            <a href="{{ $tabUrl(null) }}" class="pr-tab {{ $activeStatus === [] ? 'is-active' : '' }}">All <span class="text-slate-500">{{ number_format($totalAll) }}</span></a>
            @foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey)
                <a href="{{ $tabUrl($statusKey) }}" class="pr-tab {{ $activeStatus === [$statusKey] ? 'is-active' : '' }}">{{ ProtectionFormat::statusLabel($statusKey) }} <span class="text-slate-500">{{ number_format($statusCounts[$statusKey] ?? 0) }}</span></a>
            @endforeach
        </nav>
        <form method="GET" action="{{ route('admin.protection.groups.show', ['groupId' => $group->id]) }}" class="mt-4 flex flex-wrap items-end gap-3">
            @if ($activeStatus !== [])<input type="hidden" name="status" value="{{ implode(',', $activeStatus) }}">@endif
            <div class="min-w-[14rem] flex-1">
                <label for="gm-search" class="pr-label">Search members</label>
                <input id="gm-search" type="text" name="search" value="{{ $filters['search'] ?? '' }}" maxlength="100" placeholder="hostname, serial number or OS" class="pr-field">
            </div>
            <button type="submit" class="pr-btn pr-btn-primary">Search</button>
            <a href="{{ route('admin.protection.groups.show', ['groupId' => $group->id]) }}" class="pr-btn pr-btn-secondary">Clear</a>
        </form>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <x-ui.section title="Members" icon="users" />
            <p class="text-xs text-slate-500">@if ($members->total() > 0)Showing {{ $members->firstItem() }}-{{ $members->lastItem() }} of {{ number_format($members->total()) }}@else No members to show @endif</p>
        </div>
        @if ($members->total() === 0)
            <x-protection.empty title="{{ $filters === [] ? 'This group has no devices' : 'No member matches these filters' }}">
                @if ($filters === [])Add devices to the group on the Groups page.@else Clear the filters or choose another status tab.@endif
            </x-protection.empty>
        @else
            <form method="POST" action="{{ route('admin.protection.actions.start') }}" id="bulk-members" class="space-y-3">
                @include('admin.protection.partials.action-bar', ['formId' => 'bulk-members', 'bulkFilters' => $bulkFilters, 'bulkTotal' => $members->total(), 'bulkLabel' => $filters === [] ? 'Apply to every member of this group, not only the selected rows' : 'Apply to every member matching the current filters, not only the selected rows'])
                @include('admin.protection.partials.device-table', ['devices' => $members, 'selectable' => ! empty($ops)])
            </form>
            <div class="mt-4">{{ $members->links('admin.protection.partials.pagination') }}</div>
        @endif
    </section>
</x-protection.page>

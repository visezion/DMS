@php
    use App\Services\Protection\ProtectionStatus;
    use App\Support\Protection\ProtectionFormat;

    $statusColors = [
        'protected' => '#10b981', 'unprotected' => '#f97316', 'maintenance' => '#0ea5e9', 'pending_restart' => '#f59e0b',
        'offline' => '#94a3b8', 'unsupported' => '#8b5cf6', 'error' => '#f43f5e', 'unknown' => '#cbd5e1',
    ];
@endphp
<x-protection.page title="Rooms and groups" description="Status per room or group" help="Protection status per room or group. Open one to act on all of its PCs at once.">
    @php
        $muRows = collect($groups->items());
        $muComputers = (int) $muRows->sum('device_count');
        $muAttention = $muRows->filter(fn ($g) => ((int) ($g['by_status']['unprotected'] ?? 0) + (int) ($g['by_status']['pending_restart'] ?? 0) + (int) ($g['by_status']['error'] ?? 0)) > 0)->count();
        $muFull = $muRows->filter(fn ($g) => (int) $g['device_count'] > 0 && (float) ($g['protected_percent'] ?? 0) >= 100)->count();
    @endphp
    @include('partials.modern-desk.protection-admin-strip', ['stats' => [
        ['label' => 'Rooms and groups', 'value' => number_format($groups->total())],
        ['label' => 'Computers', 'value' => number_format($muComputers), 'hint' => 'On this page'],
        ['label' => 'Fully protected', 'value' => number_format($muFull), 'tone' => $muFull > 0 ? 'ok' : null, 'hint' => 'On this page'],
        ['label' => 'Needs attention', 'value' => number_format($muAttention), 'tone' => $muAttention > 0 ? 'warn' : 'ok', 'hint' => 'On this page'],
    ]])
    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <form method="GET" action="{{ route('admin.protection.groups') }}" class="flex flex-wrap items-end gap-3">
            <div class="min-w-[14rem] flex-1">
                <label for="g-search" class="pr-label">Search groups</label>
                <input id="g-search" type="text" name="search" value="{{ $search }}" maxlength="100" placeholder="group name" class="pr-field">
            </div>
            <button type="submit" class="pr-btn pr-btn-primary">Search</button>
            @if ($search !== '')<a href="{{ route('admin.protection.groups') }}" class="pr-btn pr-btn-secondary">Clear</a>@endif
        </form>
    </section>

    @include('partials.modern-desk.protection-groups')

    <section class="space-y-3" data-x-classic-groups>
        @forelse ($groups as $group)
            @php $count = (int) $group['device_count']; @endphp
            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-group-row="{{ $group['group_id'] ?? 'ungrouped' }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h3 class="text-lg font-semibold text-slate-900">
                            @if ($group['group_id'])<a href="{{ route('admin.protection.groups.show', ['groupId' => $group['group_id']]) }}" class="hover:underline">{{ $group['name'] }}</a>@else{{ $group['name'] }}@endif
                        </h3>
                        @if ($group['description'])<p class="text-sm text-slate-600">{{ $group['description'] }}</p>@endif
                        <p class="mt-1 text-xs text-slate-500">{{ number_format($count) }} {{ \Illuminate\Support\Str::plural('device', $count) }}@if ($group['protected_percent'] !== null) · {{ ProtectionFormat::percent($group['protected_percent']) }} confirmed protected @endif</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @if ($group['group_id'])
                            <a href="{{ route('admin.protection.groups.show', ['groupId' => $group['group_id']]) }}" class="pr-btn pr-btn-primary pr-btn-sm">Members and actions</a>
                            <a href="{{ route('admin.protection.devices', ['group_id' => $group['group_id']]) }}" class="pr-btn pr-btn-secondary pr-btn-sm">Open as device list</a>
                        @elseif ($can['groups_read'])
                            <a href="{{ route('admin.groups') }}" class="pr-btn pr-btn-secondary pr-btn-sm">Manage groups</a>
                        @endif
                    </div>
                </div>

                @if ($count > 0)
                    <div class="mt-4 flex h-3 w-full overflow-hidden rounded-full bg-slate-200" role="img" aria-label="{{ $group['name'] }}: {{ \App\Support\Admin\UiText::t('status of '.$count.' devices') }}">
                        @foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey)
                            @if (($group['by_status'][$statusKey] ?? 0) > 0)
                                <div style="width: {{ $group['by_status'][$statusKey] / $count * 100 }}%; background: {{ $statusColors[$statusKey] }}" title="{{ ProtectionFormat::statusLabel($statusKey) }}: {{ $group['by_status'][$statusKey] }}"></div>
                            @endif
                        @endforeach
                    </div>
                    <ul class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600">
                        @foreach (ProtectionStatus::DISPLAY_STATUSES as $statusKey)
                            @if (($group['by_status'][$statusKey] ?? 0) > 0)
                                <li class="flex items-center gap-1.5"><span class="h-2 w-2 rounded-full" style="background: {{ $statusColors[$statusKey] }}"></span>{{ ProtectionFormat::statusLabel($statusKey) }} {{ $group['by_status'][$statusKey] }}</li>
                            @endif
                        @endforeach
                    </ul>
                @else
                    <p class="mt-3 text-xs text-slate-500">{{ $group['group_id'] ? 'This group has no devices.' : 'Every device belongs to at least one group.' }}</p>
                @endif
            </article>
        @empty
            <x-protection.empty title="{{ $search !== '' ? 'No group matches that search' : 'There are no device groups yet' }}">
                @if ($can['groups_read'])Create groups on the <a href="{{ route('admin.groups') }}" class="underline">Groups page</a> and add devices to them.@endif
            </x-protection.empty>
        @endforelse
    </section>

    <div>{{ $groups->links('admin.protection.partials.pagination') }}</div>
</x-protection.page>

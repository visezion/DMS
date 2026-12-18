@php $sevTone = ['critical' => 'danger', 'important' => 'warning', 'moderate' => 'info', 'low' => 'neutral']; $maxMissing = max(1, (int) collect($missing)->max()); @endphp
<x-patch.page title="Updates" description="Approve missing updates" help="The updates PCs are missing. Approve what should be installed. Declined updates are never installed.">
    <x-ui.card title="Updates" icon="list-checks" data-ops-triage>
        <nav class="flex flex-wrap gap-2 text-sm" aria-label="Filter">
            @foreach (['pending' => 'Waiting for a decision', 'approved' => 'Approved', 'declined' => 'Declined', 'all' => 'All'] as $key => $label)
                <a href="{{ route('admin.patch.updates', ['filter' => $key]) }}" class="pr-tab {{ $filter === $key ? 'is-active' : '' }}"><span>{{ $label }}</span></a>
            @endforeach
        </nav>
        @if ($updates->isEmpty())
            <x-ui.empty class="mt-4" icon="list-checks" title="No updates in this list" text="Updates appear after the first PC scan." data-empty-state />
        @else
            <ul class="mt-4 space-y-3">
                @foreach ($updates as $u)
                    <li class="rounded-xl border border-slate-200 p-3" data-update-row data-kb="{{ $u->kb }}" data-sev="{{ $u->severity }}" style="--i: {{ min($loop->index, 14) }}">
                        <span class="mu-only ops-spine" aria-hidden="true"></span>
                        <span class="mu-only ops-meter" aria-hidden="true" style="--w: {{ number_format(($missing[$u->id] ?? 0) / $maxMissing * 100, 1, '.', '') }}%"><i></i></span>
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-medium text-slate-900 break-words">{{ $u->title }}</p>
                                <p class="text-xs text-slate-500">{{ $u->kb ?? 'No KB number' }} &middot; {{ str_replace('_', ' ', $u->classification) }} &middot; {{ number_format($u->size_bytes / 1048576, 0) }} MB &middot; @if ($u->release_date) released {{ $u->release_date->format('Y-m-d') }} @else release date unknown @endif &middot; restart: {{ str_replace('_', ' ', $u->reboot_behavior ?? 'unknown') }}</p>
                            </div>
                            <div class="flex flex-wrap gap-1">
                                @if ($u->severity)<x-ui.badge :tone="$sevTone[$u->severity] ?? 'neutral'">{{ $u->severity }}</x-ui.badge>@endif
                                <x-ui.badge tone="info" icon="monitor">missing on {{ $missing[$u->id] ?? 0 }} PC(s)</x-ui.badge>
                                <x-ui.badge :tone="$u->status === 'approved' ? 'success' : ($u->status === 'declined' ? 'danger' : 'warning')" data-status>{{ $u->status === 'pending' ? 'waiting for a decision' : $u->status }}</x-ui.badge>
                            </div>
                        </div>
                        @if (isset($ringApprovals[$u->id]))
                            <p class="mt-1 text-xs text-slate-500">Ring decisions: @foreach ($ringApprovals[$u->id] as $a)<span translate="no">{{ ($rings->firstWhere('id', $a->ring_id)?->name ?? 'ring') }}</span>: {{ $a->decision }}{{ $a->automatic ? ' (automatic)' : '' }}@if (! $loop->last), @endif @endforeach</p>
                        @endif
                        @if ($can['approve'])
                            <form method="post" action="{{ route('admin.patch.updates.decide', ['updateId' => $u->id]) }}" class="mt-3 flex flex-wrap items-end gap-2">
                                @csrf
                                <label class="text-xs text-slate-600">For
                                    <select name="ring_id" class="pr-field"><option value="">Every ring</option>@foreach ($rings as $ring)<option value="{{ $ring->id }}">{{ $ring->name }}</option>@endforeach</select>
                                </label>
                                <x-ui.button variant="primary" size="sm" icon="check" type="submit" name="decision" value="approved" data-approve>Approve</x-ui.button>
                                <x-ui.button size="sm" icon="ban" type="submit" name="decision" value="declined" data-decline>Decline</x-ui.button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>
</x-patch.page>

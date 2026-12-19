@php $sevTone = ['critical' => 'danger', 'important' => 'warning', 'moderate' => 'info', 'low' => 'neutral']; $maxMissing = max(1, (int) collect($missing)->max()); $classWords = ['security' => 'Security update', 'critical' => 'Critical update', 'rollup' => 'Rollup', 'update' => 'Other update', 'definition' => 'Definition update', 'other' => 'Other update']; $rebootWords = ['never' => 'never restarts', 'always' => 'always restarts', 'can_request' => 'can request a restart', 'can_request_reboot' => 'can request a restart']; @endphp
<x-patch.page title="Updates" description="Approve missing updates" help="The updates PCs are missing. Approve what should be installed. Declined updates are never installed.">
    <x-ui.card title="Updates" icon="list-checks" data-ops-triage>
        <nav class="flex flex-wrap gap-2 text-sm" aria-label="Filter">
            @foreach (['pending' => 'Waiting for a decision', 'approved' => 'Approved', 'declined' => 'Declined', 'all' => 'All'] as $key => $label)
                <a href="{{ route('admin.patch.updates', ['filter' => $key]) }}" class="pr-tab {{ $filter === $key ? 'is-active' : '' }}"><span>{{ $label }}</span></a>
            @endforeach
        </nav>
        @if ($updates->isEmpty())
            @php
                $emptyTexts = [
                    'pending' => ['Nothing is waiting for a decision', 'Every update that PCs are missing has been approved or declined.'],
                    'approved' => ['No approved updates are missing', 'No PC is missing an update that you approved.'],
                    'declined' => ['No declined updates are missing', 'No PC is missing an update that you declined.'],
                ];
                [$emptyTitle, $emptyText] = $emptyTexts[$filter] ?? ['No updates in this list', 'Updates appear after the first PC scan.'];
            @endphp
            <x-ui.empty class="mt-4" icon="list-checks" :title="$emptyTitle" :text="$emptyText" data-empty-state />
        @else
            <ul class="mt-4 space-y-3">
                @foreach ($updates as $u)
                    <li class="rounded-xl border border-slate-200 p-3" data-update-row data-kb="{{ $u->kb }}" data-sev="{{ $u->severity }}" style="--i: {{ min($loop->index, 14) }}">
                        <span class="mu-only ops-spine" aria-hidden="true"></span>
                        <span class="mu-only ops-meter" aria-hidden="true" style="--w: {{ number_format(($missing[$u->id] ?? 0) / $maxMissing * 100, 1, '.', '') }}%"><i></i></span>
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-medium text-slate-900 break-words">{{ $u->title }}</p>
                                <p class="text-xs text-slate-500">@if ($u->kb)<span translate="no">{{ $u->kb }}</span>@else<span>No KB number</span>@endif &middot; <span>{{ $classWords[$u->classification] ?? str_replace('_', ' ', (string) $u->classification) }}</span> &middot; <span translate="no">{{ number_format($u->size_bytes / 1048576, 0) }} MB</span> &middot; @if ($u->release_date)<span>released</span> <span translate="no">{{ $u->release_date->format('Y-m-d') }}</span>@else<span>release date unknown</span>@endif &middot; <span>restart:</span> <span>{{ $rebootWords[$u->reboot_behavior ?? 'unknown'] ?? str_replace('_', ' ', $u->reboot_behavior ?? 'unknown') }}</span></p>
                            </div>
                            <div class="flex flex-wrap gap-1">
                                @if ($u->severity)<x-ui.badge :tone="$sevTone[$u->severity] ?? 'neutral'">{{ $u->severity }}</x-ui.badge>@endif
                                <x-ui.badge tone="info" icon="monitor">missing on {{ $missing[$u->id] ?? 0 }} {{ ($missing[$u->id] ?? 0) === 1 ? 'PC' : 'PCs' }}</x-ui.badge>
                                <x-ui.badge :tone="$u->status === 'approved' ? 'success' : ($u->status === 'declined' ? 'danger' : 'warning')" data-status>{{ $u->status === 'pending' ? 'waiting for a decision' : $u->status }}</x-ui.badge>
                            </div>
                        </div>
                        @if (isset($ringApprovals[$u->id]))
                            <p class="mt-1 text-xs text-slate-500">Ring decisions: @foreach ($ringApprovals[$u->id] as $a)<span translate="no">{{ ($rings->firstWhere('id', $a->ring_id)?->name ?? 'ring') }}</span>: {{ $a->decision }}{{ $a->automatic ? ' (automatic)' : '' }}@if (! $loop->last), @endif @endforeach</p>
                        @endif
                        @if ($can['approve'])
                            {{-- Already approved (or declined) for every ring: that button does nothing until a single ring is picked. --}}
                            <form method="post" action="{{ route('admin.patch.updates.decide', ['updateId' => $u->id]) }}" class="mt-3 flex flex-wrap items-end gap-2" data-current="{{ $u->status }}">
                                @csrf
                                <label class="text-xs text-slate-600"><span>For</span>
                                    <select name="ring_id" class="pr-field" onchange="var f=this.form,all=this.value==='';f.querySelector('[data-approve]').disabled=all&&f.dataset.current==='approved';f.querySelector('[data-decline]').disabled=all&&f.dataset.current==='declined';"><option value="">Every ring</option>@foreach ($rings as $ring)<option value="{{ $ring->id }}">{{ $ring->name }}</option>@endforeach</select>
                                </label>
                                <x-ui.button variant="primary" size="sm" icon="check" type="submit" name="decision" value="approved" data-approve :disabled="$u->status === 'approved'">Approve</x-ui.button>
                                <x-ui.button size="sm" icon="ban" type="submit" name="decision" value="declined" data-decline :disabled="$u->status === 'declined'">Decline</x-ui.button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>
</x-patch.page>

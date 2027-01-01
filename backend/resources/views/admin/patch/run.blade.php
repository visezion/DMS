@php
    $tone = ['awaiting_approval' => 'amber', 'scheduled' => 'sky', 'running' => 'sky', 'needs_attention' => 'rose', 'completed' => 'emerald', 'cancelled' => 'slate', 'rejected' => 'slate'];
    $stateText = [
        'queued' => 'Waiting', 'prescan' => 'Checking updates', 'thawing' => 'Unfreezing (restart)', 'applying_policy' => 'Applying settings', 'installing' => 'Installing',
        'rebooting' => 'Restarting', 'verifying' => 'Checking the result', 'refreezing' => 'Freezing again (restart)', 'done' => 'Done', 'failed' => 'Failed',
        'attention' => 'Needs you: left unfrozen', 'skipped' => 'Skipped', 'deferred' => 'Deferred',
    ];
    $stateTone = ['done' => 'emerald', 'failed' => 'rose', 'attention' => 'rose', 'skipped' => 'slate', 'deferred' => 'amber', 'queued' => 'slate'];
    $open = in_array($run->status, ['scheduled', 'running', 'awaiting_approval'], true);
@endphp
<x-patch.page :title="$run->name" description="Live progress per PC" help="Live progress per PC. This page refreshes itself while the run is open.">
    @if ($open)<meta http-equiv="refresh" content="30">@endif
    @php
        $statusTone = ['amber' => 'warning', 'sky' => 'info', 'rose' => 'danger', 'emerald' => 'success', 'slate' => 'neutral'][$tone[$run->status] ?? 'slate'];
        $stateBadge = ['emerald' => 'success', 'rose' => 'danger', 'slate' => 'neutral', 'amber' => 'warning', 'sky' => 'info'];
        $heroTone = ['warning' => 'warning', 'info' => 'accent', 'danger' => 'danger', 'success' => 'success', 'neutral' => 'neutral'][$statusTone];
    @endphp
    @include('partials.modern-desk.ops-patch-run')
    <x-ui.hero :tone="$heroTone" data-run-summary>
        <div class="flex flex-wrap items-center justify-between gap-2">
            {{-- One sentence per span and the ring name marked as data, so each part is translated on its own. --}}
            <p class="text-sm text-slate-600"><span>Window {{ $run->window_start?->format('Y-m-d H:i') }} to {{ $run->window_end?->format($run->window_end?->isSameDay($run->window_start) ? 'H:i' : 'Y-m-d H:i') }}.</span> @if ($ring)<span>Ring:</span> <span translate="no">{{ $ring->name }}</span>. @endif
                <span>If a PC fails the check: {{ $run->on_failure === 'refreeze_anyway' ? 'freeze it anyway and alert' : 'keep it unfrozen and alert' }}.</span></p>
            <x-ui.badge :tone="$statusTone" data-run-status>{{ str_replace('_', ' ', $run->status) }}</x-ui.badge>
        </div>
        @if ($run->status === 'awaiting_approval')
            <x-ui.alert tone="warning" class="mt-3">This run thaws and restarts protected PCs. Confirm with your password to approve it.</x-ui.alert>
            @if ($can['approve'])
                <div class="mt-3 flex flex-wrap items-end gap-2">
                    <form method="post" action="{{ route('admin.patch.runs.approve', ['runId' => $run->id]) }}" class="flex flex-wrap items-end gap-2">@csrf<x-ui.confirm-password /><x-ui.button variant="primary" size="sm" icon="check" type="submit" data-approve-run>Approve this run</x-ui.button></form>
                    <form method="post" action="{{ route('admin.patch.runs.reject', ['runId' => $run->id]) }}">@csrf<x-ui.button size="sm" icon="x" type="submit">Reject</x-ui.button></form>
                </div>
            @endif
        @endif
        @if ($can['run'] && in_array($run->status, ['awaiting_approval', 'scheduled', 'running'], true))
            <form method="post" action="{{ route('admin.patch.runs.cancel', ['runId' => $run->id]) }}" class="mt-3" onsubmit="return confirm('Cancel this run? PCs that already started are taken to a safe end first.');">@csrf<x-ui.button variant="danger" size="sm" icon="ban" type="submit">Cancel the run</x-ui.button></form>
        @endif
    </x-ui.hero>

    <x-ui.card title="PCs" icon="monitor" data-run-devices>
        <ul class="space-y-3">
            @foreach ($devices as $rd)
                @php
                    $opsSteps = ['queued', 'prescan', 'thawing', 'applying_policy', 'installing', 'rebooting', 'verifying', 'refreezing', 'done'];
                    $opsAt = $rd->state === 'done' ? 9 : (['failed' => 6, 'attention' => 6, 'skipped' => 0, 'deferred' => 0][$rd->state] ?? (array_search($rd->state, $opsSteps, true) ?: 0));
                @endphp
                <li class="rounded-xl border border-slate-200 p-3" data-run-device data-state="{{ $rd->state }}" style="--i: {{ min($loop->index, 14) }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <a class="font-medium text-slate-900 underline" translate="no" href="{{ route('admin.patch.devices.show', ['deviceId' => $rd->device_id]) }}">{{ $hostnames[$rd->device_id] ?? $rd->device_id }}</a>
                        <span class="flex flex-wrap gap-1">
                            @if ($rd->protected)<x-ui.badge tone="info" icon="lock">Protected PC</x-ui.badge>@endif
                            <x-ui.badge :tone="$stateBadge[$stateTone[$rd->state] ?? 'sky']">{{ $stateText[$rd->state] ?? $rd->state }}</x-ui.badge>
                        </span>
                    </div>
                    <div class="mu-only ops-pipe" aria-hidden="true">@foreach ($opsSteps as $k => $st)<i class="{{ $k < $opsAt ? 'is-done' : ($k === $opsAt ? 'is-now' : '') }}"></i>@endforeach</div>
                    @if ($rd->error)<p class="mt-1 text-sm font-medium text-rose-800" data-device-error>{{ $rd->error }}</p>@endif
                    <p class="mt-1 text-xs text-slate-500">Installed {{ count($rd->installed ?? []) }}, failed {{ count($rd->failed ?? []) }}, restarts {{ $rd->reboot_cycles }}.</p>
                    <details class="mt-1 text-xs text-slate-600"><summary class="cursor-pointer">Timeline</summary>
                        <ol class="ds-timeline mt-2">@foreach ($rd->timeline ?? [] as $t)<x-ui.timeline-item><span translate="no">{{ \Illuminate\Support\Carbon::parse($t['at'])->format('H:i:s') }}</span> {{ $t['text'] }}</x-ui.timeline-item>@endforeach</ol>
                    </details>
                    @if ($rd->state === 'attention' && $can['run'])
                        <div class="mt-2 flex flex-wrap gap-2" data-attention-actions>
                            <form method="post" action="{{ route('admin.patch.runs.devices.recheck', ['runId' => $run->id, 'rdId' => $rd->id]) }}">@csrf<button class="pr-btn pr-btn-primary pr-btn-sm" type="submit">Check again</button></form>
                            @if ($can['protection'])
                                <form method="post" action="{{ route('admin.patch.runs.devices.refreeze', ['runId' => $run->id, 'rdId' => $rd->id]) }}" onsubmit="return confirm('Freeze this PC in its current state? The problem stays on record.');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Freeze it as it is</button></form>
                            @endif
                            @if (auth()->user()?->hasPermission('protection.manage'))
                                <form method="post" action="{{ route('admin.protection.actions.start') }}" data-discard-changes>@csrf
                                    <input type="hidden" name="return_to" value="{{ url()->full() }}"><input type="hidden" name="device_ids[]" value="{{ $rd->device_id }}"><input type="hidden" name="op" value="discard_maintenance">
                                    <button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit" title="Throws away the updates and every other change made while the PC was unfrozen. Needs a reason and an approval.">Discard the changes</button>
                                </form>
                            @endif
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    </x-ui.card>
</x-patch.page>

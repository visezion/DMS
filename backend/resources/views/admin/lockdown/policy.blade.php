@php
    use App\Services\Lockdown\LockdownText;
    $pending = $approvals->firstWhere('status', 'pending');
    $readyToAsk = $mode === 'audit' && $gate['ready'] && ! ($pending && $pending->expires_at?->isFuture());
    $heroTone = $mode === 'enforce' ? 'success' : ($mode === 'audit' ? 'accent' : 'neutral');
    $heroIcon = $mode === 'enforce' ? 'shield-check' : ($mode === 'audit' ? 'eye' : 'app-window');
@endphp
<x-lockdown.page :title="$policy->name" description="Mode, audit and approvals" help="Mode, audit evidence, who approved what, and the buttons to go forward or back.">
    @include('partials.modern-desk.lockdown-policy')
    <div class="space-y-5" data-gl-classic>
    <x-ui.hero :tone="$heroTone" :icon="$heroIcon" :title="LockdownText::mode($mode)" :text="LockdownText::MODE_HINTS[$mode].'.'" data-policy-summary>
        <div class="flex flex-wrap items-center gap-2">
            <x-lockdown.mode-badge :mode="$mode" data-policy-mode="{{ $mode }}" />
            <span class="text-sm" style="color: var(--ds-text-2)">Revision {{ $revision }}, audit of {{ $required_hours }} hours required, {{ count((array) ($config['allow_hashes'] ?? [])) }} apps and {{ count((array) ($config['allow_paths'] ?? [])) }} folders allowed.</span>
        </div>
        <p class="mt-2 text-sm" style="color: var(--ds-text-2)">{{ LockdownText::MODE_HINTS[$mode] }}.</p>
        @if ($can['killswitch'] && $mode === 'enforce')
            <form method="post" action="{{ route('admin.lockdown.policies.back-to-audit', ['policyId' => $policy->id]) }}" class="mt-3 flex flex-wrap items-center gap-2">@csrf
                <input type="hidden" name="reason" value="Back to audit from the policy page">
                <button type="submit" class="ds-btn ds-btn--danger" data-back-to-audit><x-icon name="undo-2" :size="16" /><span>Back to audit for every PC</span></button>
                <span class="text-xs" style="color: var(--ds-muted)">One click, no approval. Nothing is blocked in audit mode.</span>
            </form>
        @endif
    </x-ui.hero>

    <x-ui.card title="Is every PC ready to enforce?" :description="$gate['ready_count'].' of '.$gate['total'].' PCs passed.'" icon="list-checks" flush id="gate" data-gate>
        @if ($gate['total'] > 0)
            <div class="px-5 pt-1 pb-3"><x-ui.progress :value="$gate['ready_count']" :max="$gate['total']" label="PCs ready" :tone="$gate['ready_count'] === $gate['total'] ? 'success' : null" /></div>
        @endif
        @if ($gate['total'] === 0)
            <x-ui.empty icon="monitor" title="No PC reached by this policy" text="Assign it to a room or a PC first." />
        @else
            <div class="ds-table-wrap overflow-x-auto">
                <table class="ds-table pr-table min-w-[26rem]">
                    <thead><tr><th>Computer</th><th>Audit</th><th>Result</th></tr></thead>
                    <tbody>
                        @foreach ($gate['devices'] as $d)
                            <tr data-gate-row="{{ $d['device_id'] }}" data-ready="{{ $d['ready'] ? '1' : '0' }}">
                                <td><a class="underline-offset-2 hover:underline" translate="no" href="{{ route('admin.lockdown.devices.show', ['deviceId' => $d['device_id']]) }}">{{ $d['hostname'] }}</a></td>
                                <td class="text-xs">{{ $d['audit_hours'] ?? 0 }} / {{ $d['required_hours'] }} hours</td>
                                <td class="text-xs">@if ($d['ready'])<x-lockdown.badge tone="emerald">Ready</x-lockdown.badge>@else<x-lockdown.badge tone="amber">Not ready</x-lockdown.badge> {{ $d['reason'] }}@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>

    @include('admin.lockdown.partials.approvals', ['approvals' => $approvals->where('status', 'pending')->where('expires_at', '>', now()), 'can' => $can, 'userId' => $userId])

    <x-ui.card title="History" description="Every published change, with the approval that allowed it." icon="history" data-revisions>
        <ol class="ds-timeline">
            @foreach ($revisions as $rev)
                <x-ui.timeline-item :tone="LockdownText::MODE_TONES[$rev->mode] === 'emerald' ? 'success' : (LockdownText::MODE_TONES[$rev->mode] === 'sky' ? 'info' : 'neutral')" data-revision="{{ $rev->revision }}">
                    <span class="font-medium">Revision {{ $rev->revision }}</span>
                    <x-lockdown.mode-badge :mode="$rev->mode" />
                    <span class="text-xs" style="color: var(--ds-muted)">{{ $rev->created_at?->diffForHumans() }} ({{ $rev->change_kind }})</span>
                    @if ($rev->change_note)<p class="text-xs" style="color: var(--ds-text-2)">{{ $rev->change_note }}</p>@endif
                </x-ui.timeline-item>
            @endforeach
        </ol>
        @if ($approvals->isNotEmpty())
            <h4 class="mt-4 text-sm font-semibold">Approvals</h4>
            <ul class="mt-2 space-y-1 text-xs" style="color: var(--ds-text-2)">
                @foreach ($approvals as $a)
                    <li data-approval-history="{{ $a->display_id }}"><span class="pr-mono">{{ $a->display_id }}</span> {{ $a->status }}: asked by {{ $a->requested_by_label }}@if ($a->approved_by_label), decided by {{ $a->approved_by_label }}@endif</li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>

    <x-ui.card title="Change or remove this policy" icon="info" data-policy-change-note>
        <ul class="list-disc space-y-1 pl-5 text-sm" style="color: var(--ds-text-2)">
            <li>The list of allowed apps only grows: allow a program or folder from the <a class="underline" href="{{ route('admin.lockdown.index') }}">Application control overview</a> (blocked programs list). Every change appears as a new revision in the history above.</li>
            <li>To loosen or stop blocking, use "Back to audit" above. Nothing is blocked in audit mode.</li>
            <li>To take application control off a PC, open the PC from the table above and use "Remove application control from this PC". A policy cannot be deleted here, because deleting it would leave the PCs with rules that DMS can no longer change.</li>
        </ul>
    </x-ui.card>

    @include('admin.lockdown.partials.notes')

    @if ($mode === 'audit' && $can['enforce'])
        <x-ui.card title="Switch to blocking (enforce)" icon="shield-alert" id="enforce" data-enforce-section style="border-color: var(--ds-danger-bd)">
            <ul class="list-disc space-y-1 pl-5 text-sm" style="color: var(--ds-text-2)">
                <li>Programs that are not Windows, not signed by Microsoft and not allowed by you will not start.</li>
                <li>PowerShell runs in a restricted mode for scripts you have not approved.</li>
                <li>New software and updates appear as blocked until you allow them.</li>
                <li>{{ LockdownText::UNSIGNED_NOTE }}</li>
                <li>{{ LockdownText::ADMIN_NOTE }}</li>
            </ul>
            @if ($pending && $pending->expires_at?->isFuture())
                <x-ui.alert tone="warning" class="mt-3"><span class="font-medium">Request {{ $pending->display_id }} is waiting for approval (older request). Decide it below.</span></x-ui.alert>
            @elseif (! $readyToAsk)
                <x-ui.alert tone="warning" class="mt-3"><span class="font-medium">Not available yet: not every PC passed the audit (see above).</span></x-ui.alert>
            @else
                <form method="post" action="{{ route('admin.lockdown.policies.request-enforce', ['policyId' => $policy->id]) }}" class="mt-3 space-y-2">@csrf
                    <label class="block text-xs">Why now? (optional)<input type="text" name="reason" maxlength="300" class="pr-field mt-1 w-full"></label>
                    <label class="block text-xs">Type ENFORCE to confirm<input type="text" name="confirm" autocomplete="off" class="pr-field mt-1 w-full max-w-xs" required></label>
                    <x-ui.confirm-password class="max-w-xs" />
                    <button type="submit" class="ds-btn ds-btn--danger" data-request-enforce><x-icon name="shield-check" :size="16" /><span>Enforce</span></button>
                </form>
            @endif
        </x-ui.card>
    @endif
    </div>
</x-lockdown.page>

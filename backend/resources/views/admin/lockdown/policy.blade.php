@php
    use App\Services\Lockdown\LockdownText;
    $pending = $approvals->firstWhere('status', 'pending');
    $readyToAsk = $mode === 'audit' && $gate['ready'] && ! ($pending && $pending->expires_at?->isFuture());
@endphp
<x-lockdown.page :title="$policy->name" description="Mode, audit and approvals" help="Mode, audit evidence, who approved what, and the buttons to go forward or back.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-policy-summary>
        <div class="flex flex-wrap items-center gap-2">
            <x-protection.badge :tone="LockdownText::MODE_TONES[$mode]" data-policy-mode="{{ $mode }}">{{ LockdownText::mode($mode) }}</x-protection.badge>
            <span class="text-sm text-slate-600">Revision {{ $revision }}, audit of {{ $required_hours }} hours required, {{ count((array) ($config['allow_hashes'] ?? [])) }} apps and {{ count((array) ($config['allow_paths'] ?? [])) }} folders allowed.</span>
        </div>
        <p class="mt-2 text-sm text-slate-600">{{ LockdownText::MODE_HINTS[$mode] }}.</p>
        @if ($can['killswitch'] && $mode === 'enforce')
            <form method="post" action="{{ route('admin.lockdown.policies.back-to-audit', ['policyId' => $policy->id]) }}" class="mt-3">@csrf
                <input type="hidden" name="reason" value="Back to audit from the policy page">
                <button type="submit" class="pr-btn pr-btn-danger" data-back-to-audit>Back to audit for every PC</button>
                <span class="ml-2 text-xs text-slate-500">One click, no approval. Nothing is blocked in audit mode.</span>
            </form>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" id="gate" data-gate>
        <h3 class="text-lg font-semibold text-slate-900">Is every PC ready to enforce?</h3>
        <p class="mt-1 text-sm text-slate-600">{{ $gate['ready_count'] }} of {{ $gate['total'] }} PCs passed.</p>
        @if ($gate['total'] === 0)
            <x-protection.empty class="mt-3" title="No PC reached by this policy">Assign it to a room or a PC first.</x-protection.empty>
        @else
            <div class="mt-3 overflow-x-auto">
                <table class="pr-table min-w-[26rem]">
                    <thead><tr><th>Computer</th><th>Audit</th><th>Result</th></tr></thead>
                    <tbody>
                        @foreach ($gate['devices'] as $d)
                            <tr data-gate-row="{{ $d['device_id'] }}" data-ready="{{ $d['ready'] ? '1' : '0' }}">
                                <td><a class="underline-offset-2 hover:underline" translate="no" href="{{ route('admin.lockdown.devices.show', ['deviceId' => $d['device_id']]) }}">{{ $d['hostname'] }}</a></td>
                                <td class="text-xs">{{ $d['audit_hours'] ?? 0 }} / {{ $d['required_hours'] }} hours</td>
                                <td class="text-xs">@if ($d['ready'])<x-protection.badge tone="emerald">Ready</x-protection.badge>@else<x-protection.badge tone="amber">Not ready</x-protection.badge> {{ $d['reason'] }}@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    @if ($mode === 'audit' && $can['enforce'])
        <section class="rounded-2xl border border-rose-200 bg-rose-50 p-5 text-sm text-rose-950" id="enforce" data-enforce-section>
            <h3 class="text-lg font-semibold">Switch to blocking (enforce)</h3>
            <ul class="mt-2 list-disc space-y-1 pl-5 text-xs">
                <li>Programs that are not Windows, not signed by Microsoft and not allowed by you will not start.</li>
                <li>PowerShell runs in a restricted mode for scripts you have not approved.</li>
                <li>New software and updates appear as blocked until you allow them.</li>
                <li>{{ LockdownText::UNSIGNED_NOTE }}</li>
                <li>{{ LockdownText::ADMIN_NOTE }}</li>
            </ul>
            @if ($pending && $pending->expires_at?->isFuture())
                <p class="mt-3 font-medium">Request {{ $pending->display_id }} is waiting for approval (older request). Decide it below.</p>
            @elseif (! $readyToAsk)
                <p class="mt-3 font-medium">Not available yet: not every PC passed the audit (see above).</p>
            @else
                <form method="post" action="{{ route('admin.lockdown.policies.request-enforce', ['policyId' => $policy->id]) }}" class="mt-3 space-y-2">@csrf
                    <label class="block text-xs">Why now? (optional)<input type="text" name="reason" maxlength="300" class="pr-field mt-1 w-full"></label>
                    <label class="block text-xs">Type ENFORCE to confirm<input type="text" name="confirm" autocomplete="off" class="pr-field mt-1 w-full max-w-xs" required></label>
                    <x-ui.confirm-password class="max-w-xs" />
                    <button type="submit" class="pr-btn pr-btn-danger" data-request-enforce>Enforce</button>
                </form>
            @endif
        </section>
    @endif

    @include('admin.lockdown.partials.approvals', ['approvals' => $approvals->where('status', 'pending')->where('expires_at', '>', now()), 'can' => $can, 'userId' => $userId])

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-revisions>
        <h3 class="text-lg font-semibold text-slate-900">History</h3>
        <p class="mt-1 text-sm text-slate-600">Every published change, with the approval that allowed it.</p>
        <ul class="mt-3 space-y-2 text-sm">
            @foreach ($revisions as $rev)
                <li class="rounded-lg border border-slate-200 p-2" data-revision="{{ $rev->revision }}">
                    <span class="font-medium">Revision {{ $rev->revision }}</span>
                    <x-protection.badge :tone="LockdownText::MODE_TONES[$rev->mode]">{{ LockdownText::mode($rev->mode) }}</x-protection.badge>
                    <span class="text-xs text-slate-500">{{ $rev->created_at?->diffForHumans() }} ({{ $rev->change_kind }})</span>
                    @if ($rev->change_note)<p class="text-xs text-slate-600">{{ $rev->change_note }}</p>@endif
                </li>
            @endforeach
        </ul>
        @if ($approvals->isNotEmpty())
            <h4 class="mt-4 text-sm font-semibold text-slate-900">Approvals</h4>
            <ul class="mt-2 space-y-1 text-xs text-slate-600">
                @foreach ($approvals as $a)
                    <li data-approval-history="{{ $a->display_id }}"><span class="pr-mono">{{ $a->display_id }}</span> {{ $a->status }}: asked by {{ $a->requested_by_label }}@if ($a->approved_by_label), decided by {{ $a->approved_by_label }}@endif</li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 text-sm text-slate-700 shadow-sm" data-policy-change-note>
        <h3 class="text-lg font-semibold text-slate-900">Change or remove this policy</h3>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            <li>The list of allowed apps only grows: allow a program or folder from the <a class="underline" href="{{ route('admin.lockdown.index') }}">Application control overview</a> (blocked programs list). Every change appears as a new revision in the history above.</li>
            <li>To loosen or stop blocking, use "Back to audit" above. Nothing is blocked in audit mode.</li>
            <li>To take application control off a PC, open the PC from the table above and use "Remove application control from this PC". A policy cannot be deleted here, because deleting it would leave the PCs with rules that DMS can no longer change.</li>
        </ul>
    </section>

    @include('admin.lockdown.partials.notes')
</x-lockdown.page>

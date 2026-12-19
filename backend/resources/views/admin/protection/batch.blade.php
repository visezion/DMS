@php
    use App\Support\Protection\ProtectionFormat;

    $permissionFlags = [
        'protection.operate' => $can['operate'], 'protection.manage' => $can['manage'],
        'protection.recovery' => $can['recovery'], 'protection.releases' => $can['releases'],
    ];
    $mayAct = $permissionFlags[$actionPermission] ?? false;
    $mayDecide = $approval !== null && ($permissionFlags[(string) $approval->required_role] ?? false);
    $order = ['pending_approval', 'queued', 'sent', 'acked', 'running', 'succeeded', 'failed', 'expired', 'cancelled', 'rejected'];
@endphp
<x-protection.page :title="ProtectionFormat::actionLabel($action).' batch'" description="What one request created" help="Everything one request created, and what became of each command.">
    <x-slot:actions>
        <a href="{{ route('admin.protection.devices') }}" class="pr-btn pr-btn-secondary">Protected Devices</a>
    </x-slot:actions>

    {{-- Modern view only: the delivery receipt (partials/modern-desk/protection-pc-batch); it replaces the summary card below. --}}
    @include('partials.modern-desk.protection-pc-batch')

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-pd-classic>
        <dl class="grid gap-4 text-sm sm:grid-cols-2 xl:grid-cols-4">
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Action</dt><dd class="font-medium">{{ ProtectionFormat::actionLabel($action) }}</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Requested by</dt><dd class="font-medium">{{ $requestedBy ?? 'System' }}</dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Created</dt><dd><x-protection.time :value="$createdAt" /></dd></div>
            <div><dt class="text-[11px] uppercase tracking-wide text-slate-500">Devices</dt><dd class="font-medium">{{ number_format($total) }}</dd></div>
            @if ($reason)<div class="sm:col-span-2 xl:col-span-4"><dt class="text-[11px] uppercase tracking-wide text-slate-500">Reason</dt><dd class="italic text-slate-700">"{{ $reason }}"</dd></div>@endif
        </dl>
        <p class="mt-4 flex flex-wrap gap-2">
            @foreach ($order as $status)
                @if (($byStatus[$status] ?? 0) > 0)
                    <x-protection.badge :tone="ProtectionFormat::commandTone($status)">{{ ProtectionFormat::commandStatusLabel($status) }}: {{ number_format($byStatus[$status]) }}</x-protection.badge>
                @endif
            @endforeach
        </p>
    </section>

    @if ($approval)
        <section class="rounded-2xl border p-5 text-sm shadow-sm {{ $approval->status === 'pending' ? 'border-amber-300 bg-amber-50 text-amber-950' : 'border-slate-200 bg-white text-slate-800' }}" data-batch-approval="{{ $approval->status }}">
            <p class="font-semibold">Approval: {{ $approval->status }} <x-protection.badge :tone="$approval->risk_level === 'critical' ? 'rose' : 'amber'">{{ $approval->risk_level }} risk</x-protection.badge></p>
            <p class="mt-1 text-xs">{{ $approval->reason }}</p>
            @if ($approval->status === 'pending')
                <p class="mt-2 text-xs">No job exists until this is approved with an admin's password. It expires {{ ProtectionFormat::ago($approval->expires_at) ?? 'in 24 hours' }}. Deciding it needs the <span class="pr-mono">{{ $approval->required_role }}</span> permission.</p>
                @if ($mayDecide)
                    <div class="mt-3 flex flex-wrap items-end gap-2">
                        <form method="POST" action="{{ route('admin.protection.approvals.approve', ['approvalId' => $approval->id]) }}" class="flex flex-wrap items-end gap-2" onsubmit="return confirm('Approve this request for {{ $total }} device(s)?');">
                            @csrf
                            <input type="text" name="note" maxlength="500" placeholder="Note (optional)" aria-label="Decision note" class="pr-field w-52">
                            <x-ui.confirm-password />
                            <button class="pr-btn pr-btn-primary pr-btn-sm">Approve</button>
                        </form>
                        <form method="POST" action="{{ route('admin.protection.approvals.reject', ['approvalId' => $approval->id]) }}" onsubmit="return confirm('Reject this request?');">@csrf<button class="pr-btn pr-btn-danger pr-btn-sm">Reject</button></form>
                    </div>
                @endif
            @elseif ($approval->decision_note)
                <p class="mt-2 text-xs">Decision note: {{ $approval->decision_note }}</p>
            @endif
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="mb-3 flex items-center justify-between gap-2">
            <x-ui.section title="Commands" icon="list-checks" />
            <p class="text-xs text-slate-500">Showing {{ $commands->firstItem() }}-{{ $commands->lastItem() }} of {{ number_format($commands->total()) }}</p>
        </div>
        <div class="overflow-x-auto">
            <table class="pr-table min-w-[46rem]">
                <thead><tr><th>Device</th><th>Status</th><th>Details</th><th>Created</th><th></th></tr></thead>
                <tbody>
                    @foreach ($commands as $command)
                        @php
                            $message = data_get($command['result_summary'], 'message');
                            $cancellable = $mayAct && in_array($command['status'], ['pending_approval', 'queued', 'sent'], true);
                        @endphp
                        <tr data-command-row="{{ $command['id'] }}">
                            <td><a href="{{ route('admin.protection.devices.show', ['deviceId' => $command['device_id']]) }}" class="font-medium hover:underline">{{ $command['hostname'] ?? $command['device_id'] }}</a></td>
                            <td><x-protection.command-badge :command="$command" /></td>
                            <td class="text-xs text-slate-600">
                                {{ ProtectionFormat::paramSummary($command['action'], $command['params']) }}
                                @if ($command['error_code'])<p><span class="pr-mono">{{ $command['error_code'] }}</span> {{ ProtectionFormat::errorHint($command['error_code']) }}</p>@endif
                                @if (data_get($command['result_summary'], 'reason'))<p><span class="pr-mono">{{ data_get($command['result_summary'], 'reason') }}</span> {{ ProtectionFormat::reasonHint(data_get($command['result_summary'], 'reason')) }}</p>@endif
                                @if ($message)<p class="text-slate-500">{{ $message }}</p>@endif
                                @include('admin.protection.partials.restart-notice', ['summary' => $command['result_summary'], 'offerRestart' => $mayAct, 'deviceId' => $command['device_id'], 'ops' => $ops ?? []])
                            </td>
                            <td><x-protection.time :value="$command['created_at']" /></td>
                            <td>
                                @if ($cancellable)
                                    <form method="POST" action="{{ route('admin.protection.commands.cancel', ['commandId' => $command['id']]) }}" onsubmit="return confirm('Cancel this command? A command the device already received may still run.');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm">Cancel</button></form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $commands->links('admin.protection.partials.pagination') }}</div>
    </section>
</x-protection.page>

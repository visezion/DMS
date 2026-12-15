<x-admin-layout title="Approval Center" heading="Approval Center">
    @php
        $pendingCount = (int) ($metrics['pending'] ?? 0);
        $waitingLong = (int) ($metrics['waiting_over_30_min'] ?? 0);
    @endphp
    <div class="endpoint-intelligence-shell space-y-5">
    <x-ui.page-header title="Approval Center" description="Approve higher-impact actions" help="The human checkpoint before higher-impact response actions are allowed to run. Review each request and approve or reject it." icon="user-check" />

    <x-ui.hero :tone="$waitingLong > 0 ? 'danger' : ($pendingCount > 0 ? 'warning' : 'success')" icon="user-check" title="The human checkpoint before higher-impact response actions are allowed to run" text="Review each request and approve or reject it.">
        <div class="flex flex-wrap items-center gap-2">
            @if ($waitingLong > 0)
                <x-ui.badge tone="danger" label="Requests are waiting a long time" />
            @elseif ($pendingCount > 0)
                <x-ui.badge tone="warning" label="Requests are waiting for a decision" />
            @else
                <x-ui.badge tone="success" label="Nothing is waiting for a decision" />
            @endif
        </div>
    </x-ui.hero>

    @include('admin.endpoint-intelligence.partials.smart-nav')
    @include('admin.endpoint-intelligence.partials.metric-cards', [
        'metrics' => $metrics,
        'icons' => ['pending' => 'clock', 'expired' => 'ban', 'waiting_over_30_min' => 'triangle-alert', 'approved_today' => 'circle-check'],
        'tones' => ['pending' => $pendingCount > 0 ? 'warning' : null, 'waiting_over_30_min' => $waitingLong > 0 ? 'danger' : null, 'approved_today' => 'success'],
    ])

    <x-ui.card title="The latest 40 requests, waiting ones first" description="Approval requests" icon="user-check" flush>
        @if ($approvals->isEmpty())
            <x-ui.empty title="No approval requests yet." text="Requests appear here when a response action needs a person to decide." icon="user-check">
                <x-ui.button variant="secondary" :href="route('admin.intelligence.remediation')">Open Remediation</x-ui.button>
            </x-ui.empty>
        @else
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead>
                        <tr>
                            <th>Request</th>
                            <th>Risk</th>
                            <th>Status</th>
                            <th>Expires</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($approvals as $approval)
                            @php
                                // Types with their own decision flow (permission, password, release of the work) are decided there, never here.
                                $decidedElsewhere = \App\Services\Protection\ProtectionApprovalGuard::OWN_FLOWS[$approval->request_type]
                                    ?? (in_array($approval->request_type, \App\Services\Protection\ProtectionApprovalGuard::REQUEST_TYPES, true) ? 'Workstation Protection' : null);
                            @endphp
                            <tr>
                                <td>
                                    <span class="font-medium">{{ ucfirst(str_replace('_', ' ', (string) $approval->request_type)) }}</span>
                                    @if ($approval->reason)
                                        <span class="block text-xs" style="color:var(--ds-muted)">{{ \Illuminate\Support\Str::limit((string) $approval->reason, 120) }}</span>
                                    @endif
                                </td>
                                <td><x-intelligence.level :value="$approval->risk_level" /></td>
                                <td><x-intelligence.level :value="$approval->status" /></td>
                                <td>{{ optional($approval->expires_at)->diffForHumans() ?? 'none' }}</td>
                                <td>
                                    @if ($approval->status === 'pending' && $decidedElsewhere !== null)
                                        @if ($approval->request_type === 'change_request' && $approval->request_ref_id)
                                            <x-ui.button variant="secondary" size="sm" :href="route('admin.helpdesk.show', $approval->request_ref_id)">Decide on the change ticket</x-ui.button>
                                        @else
                                            <span class="text-xs" style="color:var(--ds-muted)"><span>Decided in:</span> <span>{{ $decidedElsewhere }}</span></span>
                                        @endif
                                    @elseif ($approval->status === 'pending')
                                        <div class="flex gap-2">
                                            <button type="button" class="ds-btn ds-btn--primary ds-btn--sm" onclick="approvalPost('{{ route('admin.intelligence.approvals.approve', $approval->id) }}')"><x-icon name="check" :size="16" /><span>Approve</span></button>
                                            <button type="button" class="ds-btn ds-btn--danger ds-btn--sm" onclick="approvalPost('{{ route('admin.intelligence.approvals.reject', $approval->id) }}', { note: 'Rejected from approval center.' })"><x-icon name="x" :size="16" /><span>Reject</span></button>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <p id="approval-output" class="mx-4 mb-4 hidden rounded-xl border px-4 py-3 text-sm" role="status"></p>
    </x-ui.card>
    </div>

    <script>
        function approvalMessage(text, ok) {
            const output = document.getElementById('approval-output');
            output.textContent = text;
            output.className = 'mx-4 mb-4 mt-4 rounded-xl border px-4 py-3 text-sm ' + (ok ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800');
        }

        async function approvalPost(url, payload = {}) {
            approvalMessage('Saving the decision...', true);
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    },
                    body: JSON.stringify(payload),
                });
                let json = {};
                try { json = await response.json(); } catch (e) { json = {}; }

                if (!response.ok) {
                    approvalMessage(json.message || 'The decision could not be saved.', false);
                    return;
                }

                approvalMessage(json.status === 'rejected' ? 'Rejected.' : 'Approved.', true);
                setTimeout(() => window.location.reload(), 800);
            } catch (error) {
                approvalMessage('The decision could not be saved: the server did not answer.', false);
            }
        }
    </script>
</x-admin-layout>

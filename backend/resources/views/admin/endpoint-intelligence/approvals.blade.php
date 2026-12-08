<x-admin-layout title="Approval Center" heading="Approval Center">
    <div class="endpoint-intelligence-shell space-y-5">
    <x-ui.page-header title="Approval Center" description="Approve higher-impact actions" help="The human checkpoint before higher-impact response actions are allowed to run. Review each request and approve or reject it." icon="user-check" />
    @include('admin.endpoint-intelligence.partials.smart-nav')
    @include('admin.endpoint-intelligence.partials.metric-cards', ['metrics' => $metrics])

    <section class="mt-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Approval requests</p>
                <h3 class="mt-1 text-lg font-semibold text-slate-900">The latest 40 requests, waiting ones first</h3>
            </div>
        </div>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="pb-2">Request</th>
                        <th class="pb-2">Risk</th>
                        <th class="pb-2">Status</th>
                        <th class="pb-2">Expires</th>
                        <th class="pb-2">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($approvals as $approval)
                        @php
                            // Types with their own decision flow (permission, password, release of the work) are decided there, never here.
                            $decidedElsewhere = \App\Services\Protection\ProtectionApprovalGuard::OWN_FLOWS[$approval->request_type]
                                ?? (in_array($approval->request_type, \App\Services\Protection\ProtectionApprovalGuard::REQUEST_TYPES, true) ? 'Workstation Protection' : null);
                        @endphp
                        <tr>
                            <td class="py-2 pr-3">
                                <span class="font-medium text-slate-800">{{ ucfirst(str_replace('_', ' ', (string) $approval->request_type)) }}</span>
                                @if ($approval->reason)
                                    <span class="block text-xs text-slate-500">{{ \Illuminate\Support\Str::limit((string) $approval->reason, 120) }}</span>
                                @endif
                            </td>
                            <td class="py-2 pr-3 capitalize">{{ $approval->risk_level }}</td>
                            <td class="py-2 pr-3 capitalize">{{ $approval->status }}</td>
                            <td class="py-2 pr-3">{{ optional($approval->expires_at)->diffForHumans() ?? 'none' }}</td>
                            <td class="py-2">
                                @if ($approval->status === 'pending' && $decidedElsewhere !== null)
                                    @if ($approval->request_type === 'change_request' && $approval->request_ref_id)
                                        <a href="{{ route('admin.helpdesk.show', $approval->request_ref_id) }}" class="text-xs font-medium text-sky-700 hover:underline">Decide on the change ticket</a>
                                    @else
                                        <span class="text-xs text-slate-500"><span>Decided in:</span> <span>{{ $decidedElsewhere }}</span></span>
                                    @endif
                                @elseif ($approval->status === 'pending')
                                    <div class="flex gap-2">
                                        <button class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs text-slate-700" onclick="approvalPost('{{ route('admin.intelligence.approvals.approve', $approval->id) }}')">Approve</button>
                                        <button class="ei-button-accent rounded-lg border px-3 py-1.5 text-xs" onclick="approvalPost('{{ route('admin.intelligence.approvals.reject', $approval->id) }}', { note: 'Rejected from approval center.' })">Reject</button>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p id="approval-output" class="mt-4 hidden rounded-xl border px-4 py-3 text-sm" role="status"></p>
    </section>
    </div>

    <script>
        function approvalMessage(text, ok) {
            const output = document.getElementById('approval-output');
            output.textContent = text;
            output.className = 'mt-4 rounded-xl border px-4 py-3 text-sm ' + (ok ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800');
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

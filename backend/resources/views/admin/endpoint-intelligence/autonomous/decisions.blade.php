<x-admin-layout title="Autonomous Decisions" heading="Endpoint Intelligence">
    @include('admin.endpoint-intelligence.autonomous.partials.subnav', [
        'title' => 'Autonomous Decisions Dashboard',
        'short' => 'Pending and executed decisions',
        'help' => 'Review pending approvals, auto-executed actions, failures, and rollback-ready responses.',
    ])

    <section class="ds-stats">
        <x-ui.stat label="Pending Approval" :value="$metrics['pending_approval']" tone="warning" icon="clock" />
        <x-ui.stat label="Auto Executed 24h" :value="$metrics['auto_executed_24h']" icon="circle-check" />
        <x-ui.stat label="Failed 24h" :value="$metrics['failed_24h']" tone="danger" icon="circle-x" />
        <x-ui.stat label="Rolled Back 7d" :value="$metrics['rolled_back_7d']" icon="rotate-ccw" />
    </section>

    <section class="mt-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Trigger</th>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Action</th>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Confidence</th>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Mode</th>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Status</th>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 bg-white">
                    @forelse($decisions as $decision)
                        <tr class="align-top">
                            <td class="px-4 py-3">
                                <a href="{{ route('admin.intelligence.autonomous.decisions.show', $decision->id) }}" class="font-medium text-slate-900 hover:text-skyline">
                                    {{ \App\Support\EnumLabel::words($decision->trigger_source) }}
                                </a>
                                <p class="mt-1 text-xs text-slate-500">@if(data_get($decision->input_context, 'device.hostname'))<span translate="no">{{ data_get($decision->input_context, 'device.hostname') }}</span>@elseif($decision->device_id)<span translate="no">{{ $decision->device_id }}</span>@else<span>fleet</span>@endif</p>
                            </td>
                            <td class="px-4 py-3 text-slate-700">{{ \App\Support\EnumLabel::action($decision->recommended_action, 'manual_review') }}</td>
                            <td class="px-4 py-3 font-medium text-slate-900">{{ \App\Support\LocaleNumber::format((float) $decision->confidence_score,2) }}</td>
                            <td class="px-4 py-3 text-slate-600">{{ \Illuminate\Support\Str::headline(str_replace('_', ' ', $decision->decision_mode)) }}</td>
                            <td class="px-4 py-3">
                                <span class="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs text-slate-700">{{ \App\Support\AutonomyLabels::status($decision->status) }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap gap-2">
                                    @if($decision->status === 'pending_approval')
                                        <form method="POST" action="{{ route('admin.intelligence.autonomous.decisions.approve', $decision->id) }}">
                                            @csrf
                                            <button class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-medium text-white">Approve</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.intelligence.autonomous.decisions.reject', $decision->id) }}">
                                            @csrf
                                            <button class="rounded-lg border border-rose-300 px-3 py-1.5 text-xs font-medium text-rose-700">Reject</button>
                                        </form>
                                    @endif
                                    @if($decision->status === 'generated' && $decision->decision_mode === 'recommend_only')
                                        <span class="text-xs text-slate-500" data-recommend-only>Recommendation only: nothing is run automatically.</span>
                                    @elseif(in_array($decision->status, ['approved', 'generated'], true))
                                        <form method="POST" action="{{ route('admin.intelligence.autonomous.decisions.execute', $decision->id) }}">
                                            @csrf
                                            <button class="rounded-lg border border-sky-300 px-3 py-1.5 text-xs font-medium text-sky-700">Execute</button>
                                        </form>
                                    @endif
                                    @if(!empty($decision->execution_reference) && in_array($decision->status, ['executed', 'failed'], true))
                                        <form method="POST" action="{{ route('admin.intelligence.autonomous.decisions.rollback', $decision->id) }}">
                                            @csrf
                                            <button class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700">Rollback</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-12 text-center text-sm text-slate-500">No autonomous decisions yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">
            {{ $decisions->links() }}
        </div>
    </section>
</x-admin-layout>

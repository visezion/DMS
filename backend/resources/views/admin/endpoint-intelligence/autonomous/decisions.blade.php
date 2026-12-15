<x-admin-layout title="Autonomous Decisions" heading="Endpoint Intelligence">
    @include('admin.endpoint-intelligence.autonomous.partials.subnav', [
        'title' => 'Autonomous Decisions Dashboard',
        'short' => 'Pending and executed decisions',
        'help' => 'Review pending approvals, auto-executed actions, failures, and rollback-ready responses.',
    ])

    <section class="ds-stats">
        <x-ui.stat label="Pending Approval" :value="$metrics['pending_approval']" :tone="$metrics['pending_approval'] > 0 ? 'warning' : null" icon="clock" />
        <x-ui.stat label="Auto Executed 24h" :value="$metrics['auto_executed_24h']" tone="success" icon="circle-check" />
        <x-ui.stat label="Failed 24h" :value="$metrics['failed_24h']" :tone="$metrics['failed_24h'] > 0 ? 'danger' : null" icon="circle-x" />
        <x-ui.stat label="Rolled Back 7d" :value="$metrics['rolled_back_7d']" icon="rotate-ccw" />
    </section>

    <x-ui.card title="Decisions" description="Newest first. Open a decision to see its rationale and evidence." icon="gavel" flush>
        @if ($decisions->isEmpty())
            <x-ui.empty title="No autonomous decisions yet." text="Decisions appear when a trigger is evaluated. Try the simulation to see how a policy would decide." icon="gavel">
                <x-ui.button variant="secondary" :href="route('admin.intelligence.autonomous.simulate')">Simulation</x-ui.button>
            </x-ui.empty>
        @else
        <div class="ds-table-wrap">
            <table class="ds-table">
                <thead>
                    <tr>
                        <th>Trigger</th>
                        <th>Action</th>
                        <th>Confidence</th>
                        <th>Mode</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($decisions as $decision)
                        <tr class="align-top">
                            <td>
                                <a href="{{ route('admin.intelligence.autonomous.decisions.show', $decision->id) }}" class="font-medium">
                                    {{ \App\Support\EnumLabel::words($decision->trigger_source) }}
                                </a>
                                <p class="mt-1 text-xs" style="color:var(--ds-muted)">@if(data_get($decision->input_context, 'device.hostname'))<span translate="no">{{ data_get($decision->input_context, 'device.hostname') }}</span>@elseif($decision->device_id)<span translate="no">{{ $decision->device_id }}</span>@else<span>fleet</span>@endif</p>
                            </td>
                            <td>{{ \App\Support\EnumLabel::action($decision->recommended_action, 'manual_review') }}</td>
                            <td class="font-medium">{{ \App\Support\LocaleNumber::format((float) $decision->confidence_score,2) }}</td>
                            <td>{{ \Illuminate\Support\Str::headline(str_replace('_', ' ', $decision->decision_mode)) }}</td>
                            <td><x-intelligence.level :value="$decision->status" :label="\App\Support\AutonomyLabels::status($decision->status)" /></td>
                            <td>
                                <div class="flex flex-wrap items-center gap-2">
                                    @if($decision->status === 'pending_approval')
                                        <form method="POST" action="{{ route('admin.intelligence.autonomous.decisions.approve', $decision->id) }}">
                                            @csrf
                                            <button class="ds-btn ds-btn--primary ds-btn--sm">Approve</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.intelligence.autonomous.decisions.reject', $decision->id) }}">
                                            @csrf
                                            <button class="ds-btn ds-btn--danger ds-btn--sm">Reject</button>
                                        </form>
                                    @endif
                                    @if($decision->status === 'generated' && $decision->decision_mode === 'recommend_only')
                                        <span class="text-xs" style="color:var(--ds-muted)" data-recommend-only>Recommendation only: nothing is run automatically.</span>
                                    @elseif(in_array($decision->status, ['approved', 'generated'], true))
                                        <form method="POST" action="{{ route('admin.intelligence.autonomous.decisions.execute', $decision->id) }}">
                                            @csrf
                                            <button class="ds-btn ds-btn--secondary ds-btn--sm">Execute</button>
                                        </form>
                                    @endif
                                    @if(!empty($decision->execution_reference) && in_array($decision->status, ['executed', 'failed'], true))
                                        <form method="POST" action="{{ route('admin.intelligence.autonomous.decisions.rollback', $decision->id) }}">
                                            @csrf
                                            <button class="ds-btn ds-btn--secondary ds-btn--sm">Rollback</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="p-4">
            {{ $decisions->links() }}
        </div>
        @endif
    </x-ui.card>
</x-admin-layout>

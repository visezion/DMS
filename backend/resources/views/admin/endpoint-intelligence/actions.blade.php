<x-admin-layout title="Action History" heading="Action History">
    @php
        $completedActions = (int) ($metrics['completed_actions'] ?? 0);
        $failedActions = (int) ($metrics['failed_actions'] ?? 0);
        $rollbackRecords = (int) ($metrics['rollback_records'] ?? 0);
        $successResults = (int) ($metrics['success_results'] ?? 0);
        $heroActions = [
            ['href' => route('admin.intelligence.remediation'), 'label' => 'Open Remediation'],
            ['href' => route('admin.intelligence.approvals'), 'label' => 'Open Approvals'],
            ['href' => route('admin.intelligence.risk'), 'label' => 'Open Risk'],
            ['href' => route('admin.intelligence.incidents'), 'label' => 'Open Incidents'],
        ];
        $summaryCards = [
            ['label' => 'Completed Actions', 'value' => $completedActions, 'icon' => 'circle-check', 'tone' => 'success', 'description' => 'Actions marked completed in the remediation flow.'],
            ['label' => 'Failed Actions', 'value' => $failedActions, 'icon' => 'circle-x', 'tone' => $failedActions > 0 ? 'danger' : null, 'description' => 'Failures that may need manual review or rollback.'],
            ['label' => 'Rollback Records', 'value' => $rollbackRecords, 'icon' => 'undo-2', 'description' => 'Stored rollback entries for reversible actions.'],
            ['label' => 'Successful Results', 'value' => $successResults, 'icon' => 'check', 'tone' => 'info', 'description' => 'Recorded results that completed successfully.'],
        ];
        if ($failedActions > 0) {
            $heroTone = 'danger';
            $heroState = ['tone' => 'danger', 'label' => 'Some actions failed'];
        } elseif ($completedActions > 0) {
            $heroTone = 'success';
            $heroState = ['tone' => 'success', 'label' => 'No failed actions'];
        } else {
            $heroTone = 'neutral';
            $heroState = ['tone' => 'neutral', 'label' => 'No actions have run yet'];
        }
    @endphp

    <div class="endpoint-intelligence-shell space-y-5">
        @include('admin.endpoint-intelligence.partials.overview-hero', [
            'heroIcon' => 'history',
            'heroTone' => $heroTone,
            'heroState' => $heroState,
            'eyebrow' => 'Action History',
            'title' => 'Review what ran, what failed, and what was rolled back',
            'short' => 'History of response actions',
            'description' => 'This page is the audit-style history for remediation outcomes. Use it to confirm results, spot failures, and inspect rollback records.',
            'actions' => $heroActions,
        ])
        @include('admin.endpoint-intelligence.partials.smart-nav')

        @include('admin.endpoint-intelligence.partials.overview-stats', [
            'cards' => $summaryCards,
        ])

        <section class="grid gap-5 xl:grid-cols-[1.1fr,0.9fr]">
            <x-ui.card title="Latest action outcomes" description="Execution Results" icon="history">
                @if ($results->isEmpty())
                    <x-ui.empty title="No execution results yet." text="Results appear here after a remediation plan has been executed." icon="history">
                        <x-ui.button variant="secondary" :href="route('admin.intelligence.remediation')">Open Remediation</x-ui.button>
                    </x-ui.empty>
                @else
                    <ol class="ds-timeline">
                        @foreach ($results as $result)
                            <x-ui.timeline-item :tone="in_array(strtolower((string) $result->status), ['failed', 'error'], true) ? 'danger' : (in_array(strtolower((string) $result->status), ['success', 'completed', 'succeeded'], true) ? 'success' : 'neutral')">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="font-semibold">Action {{ $result->action_id }}</p>
                                    <x-intelligence.level :value="$result->status" />
                                </div>
                                <p class="mt-1 text-xs" style="color:var(--ds-muted)">
                                    Job {{ $result->job_id ?? 'n/a' }} | Exit {{ $result->exit_code ?? 'n/a' }} | Finished {{ optional($result->finished_at)->diffForHumans() }}
                                </p>
                                @if (!empty($result->evidence))
                                    <details class="mt-2">
                                        <summary class="cursor-pointer text-xs font-medium">View evidence</summary>
                                        <pre class="mt-2 whitespace-pre-wrap break-all text-xs" style="color:var(--ds-text-2)">{{ json_encode($result->evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                                    </details>
                                @endif
                            </x-ui.timeline-item>
                        @endforeach
                    </ol>
                @endif
            </x-ui.card>

            <x-ui.card title="Reversal history" description="Rollback Records" icon="undo-2">
                @if ($rollbacks->isEmpty())
                    <x-ui.empty title="No rollback records yet." text="Reversible actions store a rollback entry here." icon="undo-2" />
                @else
                    <ol class="ds-timeline">
                        @foreach ($rollbacks as $rollback)
                            <x-ui.timeline-item tone="info" icon="undo-2">
                                <p class="font-semibold">{{ $rollback->rollback_action_type }}</p>
                                <p class="mt-1 text-xs" style="color:var(--ds-muted)">
                                    Result {{ $rollback->action_result_id }} | {{ $rollback->status }} | {{ optional($rollback->created_at)->diffForHumans() }}
                                </p>
                                <pre class="mt-2 whitespace-pre-wrap break-all text-xs" style="color:var(--ds-text-2)">{{ json_encode($rollback->rollback_args, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                            </x-ui.timeline-item>
                        @endforeach
                    </ol>
                @endif
            </x-ui.card>
        </section>
    </div>
</x-admin-layout>

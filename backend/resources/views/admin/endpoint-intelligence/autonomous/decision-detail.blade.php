<x-admin-layout title="Autonomous Decision Detail" heading="Endpoint Intelligence">
    @include('admin.endpoint-intelligence.autonomous.partials.subnav', [
        'title' => 'Decision Detail',
        'short' => 'One autonomous decision',
        'help' => 'Rationale, confidence evidence, and execution history for a single autonomous decision.',
    ])

    <section class="grid gap-5 xl:grid-cols-[0.95fr,1.05fr]">
        <x-ui.card :title="\App\Support\EnumLabel::action($decision->recommended_action, 'manual_review')" icon="gavel">
            <x-slot:actions>
                <x-intelligence.level :value="$decision->status" :label="\App\Support\AutonomyLabels::status($decision->status)" />
                <span class="ds-chip">{{ \App\Support\LocaleNumber::format((float) $decision->confidence_score,2) }} confidence</span>
            </x-slot:actions>
            <p class="text-sm" style="color:var(--ds-muted)"><span>{{ \App\Support\EnumLabel::words($decision->trigger_source) }}</span> · <span>{{ \App\Support\AutonomyLabels::status($decision->status) }}</span></p>
            <div class="ds-stat mt-4">
                <p class="ds-stat__label"><span>Rationale</span></p>
                @include('admin.endpoint-intelligence.autonomous.partials.rationale', ['text' => (string) $decision->rationale])
            </div>
            <div class="ds-stat mt-4">
                <p class="ds-stat__label"><span>Execution Context</span></p>
                <pre class="mt-2 overflow-x-auto text-xs" style="color:var(--ds-text-2)">{{ json_encode($decision->input_context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
            </div>
        </x-ui.card>
        <div class="space-y-5">
            <x-ui.card title="Confidence Evidence" icon="target">
                @if ($decision->confidenceEvidence->isEmpty())
                    <x-ui.empty title="No evidence factors recorded." icon="clipboard-list" />
                @else
                <div class="space-y-3">
                    @foreach($decision->confidenceEvidence as $evidence)
                        <div class="ds-stat">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <p class="text-sm font-medium">{{ $evidence->factor_name }}</p>
                                <span class="text-xs" style="color:var(--ds-muted)">weight {{ \App\Support\LocaleNumber::format((float) $evidence->factor_weight, 2) }} · value {{ \App\Support\LocaleNumber::format((float) $evidence->factor_value, 1) }}</span>
                            </div>
                            @if(!empty($evidence->notes))
                                <pre class="mt-2 overflow-x-auto text-xs" style="color:var(--ds-text-2)">{{ json_encode($evidence->notes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                            @endif
                        </div>
                    @endforeach
                </div>
                @endif
            </x-ui.card>

            <x-ui.card title="Execution Results" icon="history">
                @if ($decision->executionResults->isEmpty())
                    <x-ui.empty title="No execution records yet." icon="history" />
                @else
                <ol class="ds-timeline">
                    @foreach($decision->executionResults as $result)
                        <x-ui.timeline-item :tone="in_array(strtolower((string) $result->execution_status), ['failed', 'error'], true) ? 'danger' : (in_array(strtolower((string) $result->execution_status), ['executed', 'success', 'completed', 'succeeded'], true) ? 'success' : 'neutral')">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <p class="text-sm font-medium">{{ \App\Support\EnumLabel::action($result->action_name) }}</p>
                                <x-intelligence.level :value="$result->execution_status" :label="\App\Support\EnumLabel::words($result->execution_status)" />
                            </div>
                            @if(!empty($result->command_payload))
                                <pre class="mt-2 overflow-x-auto text-xs" style="color:var(--ds-text-2)">{{ json_encode($result->command_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                            @endif
                        </x-ui.timeline-item>
                    @endforeach
                </ol>
                @endif
            </x-ui.card>
        </div>
    </section>
</x-admin-layout>

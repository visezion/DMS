<x-admin-layout title="Correlated Incident Explorer" heading="Correlated Incident Explorer">
    @php
        $openIncidents = (int) ($metrics['open_incidents'] ?? 0);
        $criticalIncidents = (int) ($metrics['critical_incidents'] ?? 0);
        $timelinesBuilt = (int) ($metrics['timelines_built'] ?? 0);
        $openFindings = (int) ($metrics['open_findings'] ?? 0);
        $heroActions = [
            ['href' => route('admin.intelligence.remediation'), 'label' => 'Open Remediation'],
            ['href' => route('admin.intelligence.risk'), 'label' => 'Open Risk'],
            ['href' => route('admin.intelligence.health'), 'label' => 'Open Health'],
            ['href' => route('admin.intelligence.approvals'), 'label' => 'Open Approvals'],
        ];
        $summaryCards = [
            ['label' => 'Open Incidents', 'value' => $openIncidents, 'icon' => 'siren', 'tone' => $openIncidents > 0 ? 'warning' : null, 'description' => 'Incidents that still need investigation or action.'],
            ['label' => 'Critical', 'value' => $criticalIncidents, 'icon' => 'shield-alert', 'tone' => $criticalIncidents > 0 ? 'danger' : null, 'description' => 'Highest-severity incidents requiring immediate attention.'],
            ['label' => 'Timelines Built', 'value' => $timelinesBuilt, 'icon' => 'history', 'description' => 'Tracked timeline events across incident investigations.'],
            ['label' => 'Open Findings', 'value' => $openFindings, 'icon' => 'clipboard-list', 'tone' => $openFindings > 0 ? 'warning' : null, 'description' => 'Signals that may feed new or existing incidents.'],
        ];
        if ($criticalIncidents > 0) {
            $heroTone = 'danger';
            $heroState = ['tone' => 'danger', 'label' => 'Critical incidents are open'];
        } elseif ($openIncidents > 0) {
            $heroTone = 'warning';
            $heroState = ['tone' => 'warning', 'label' => 'Incidents are open'];
        } else {
            $heroTone = 'success';
            $heroState = ['tone' => 'success', 'label' => 'No open incidents'];
        }
    @endphp

    <div class="endpoint-intelligence-shell space-y-5">
        @include('admin.endpoint-intelligence.partials.overview-hero', [
            'heroIcon' => 'siren',
            'heroTone' => $heroTone,
            'heroState' => $heroState,
            'eyebrow' => 'Incidents',
            'title' => 'Understand related security events in one place',
            'short' => 'Related security events',
            'description' => 'Incidents group related findings into one investigation view so admins can follow the story of an event instead of reviewing isolated alerts one by one.',
            'actions' => $heroActions,
        ])
        @include('admin.endpoint-intelligence.partials.smart-nav')

        @include('admin.endpoint-intelligence.partials.overview-stats', [
            'cards' => $summaryCards,
        ])

        <section class="grid gap-5 xl:grid-cols-[0.85fr,1.15fr]">
            <x-ui.card data-ei-classic title="Simple incident workflow" description="How To Use This Page" icon="list-checks">
                <ol class="ds-steps">
                    <x-ui.step number="1" state="current" title="Start with critical incidents">Those incidents usually represent the fastest path to real risk or production impact.</x-ui.step>
                    <x-ui.step number="2" title="Read the summary first">The summary explains the event in plain language before you open the full timeline.</x-ui.step>
                    <x-ui.step number="3" title="Open the timeline">Use the timeline to understand sequence, evidence, and whether the event is still active.</x-ui.step>
                    <x-ui.step number="4" title="Move to remediation if needed">Use approvals or remediation when the investigation leads to a response action.</x-ui.step>
                </ol>
            </x-ui.card>

            <x-ui.card title="Current investigations" description="Open the timeline to review what happened and in what order." icon="siren">
                @if ($incidents->isEmpty())
                    <x-ui.empty title="No correlated incidents yet." text="Incidents are created when related findings are grouped. Check the risk queue for open findings." icon="shield-check">
                        <x-ui.button variant="secondary" :href="route('admin.intelligence.risk')">Open Risk</x-ui.button>
                    </x-ui.empty>
                @else
                    <div class="space-y-3">
                        @foreach ($incidents as $incident)
                            <div class="ds-stat">
                                <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <p class="font-semibold">{{ $incident->title }}</p>
                                            <x-intelligence.level :value="$incident->severity" />
                                            <x-intelligence.level :value="$incident->status" />
                                        </div>
                                        <p class="mt-2 text-sm">{{ $incident->summary ?: 'No summary available for this incident yet.' }}</p>
                                        <div class="mt-3 flex flex-wrap gap-2">
                                            <span class="ds-chip">Confidence {{ $incident->confidence }}</span>
                                            <span class="ds-chip">Opened {{ optional($incident->opened_at ?? $incident->created_at)->diffForHumans() }}</span>
                                        </div>
                                    </div>
                                    <div class="flex shrink-0 flex-wrap gap-2">
                                        <x-ui.button variant="secondary" size="sm" icon="history" :href="route('admin.intelligence.incidents.timeline', $incident->id)">Open timeline</x-ui.button>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-ui.card>
        </section>
    </div>
</x-admin-layout>

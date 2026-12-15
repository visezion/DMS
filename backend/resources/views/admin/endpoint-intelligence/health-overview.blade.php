<x-admin-layout title="Fleet Health Overview" heading="Fleet Health Overview">
    @php
        $healthyCount = (int) ($bandCounts['healthy'] ?? 0);
        $warningCount = (int) ($bandCounts['warning'] ?? 0);
        $degradedCount = (int) ($bandCounts['degraded'] ?? 0);
        $criticalCount = (int) ($bandCounts['critical'] ?? 0);
        $needsAttentionCount = $warningCount + $degradedCount + $criticalCount;
        $scoredCount = $healthyCount + $needsAttentionCount;
        $pendingWorkCount = $flowCards[2]['count'] ?? 0;
        $healthFreshness = data_get($freshness, 'health_latest.age_human', 'No data yet');
        $riskFreshness = data_get($freshness, 'risk_latest.age_human', 'No data yet');
        $findingFreshness = data_get($freshness, 'finding_latest.age_human', 'No active findings');
        $staleThresholdMinutes = (int) data_get($freshness, 'stale_after_minutes', 120);
        $staleHealthDevices = (int) data_get($freshness, 'stale_health_devices', 0);
        $missingHealthDevices = (int) data_get($freshness, 'health_missing_devices', 0);
        $fleetAverage = isset($metrics['fleet_average']) ? \App\Support\LocaleNumber::format((float) $metrics['fleet_average'], 1) : 'N/A';
        $heroBadges = [
            ['class' => 'ei-chip ei-chip-primary', 'label' => 'Average score: '.$fleetAverage],
            ['class' => 'ei-chip', 'label' => 'Devices needing attention: '.$needsAttentionCount],
            ['class' => 'ei-chip', 'label' => 'Stale threshold: '.$staleThresholdMinutes.' min'],
        ];
        $heroActions = [
            ['href' => route('admin.intelligence.risk'), 'label' => 'Open Risk Dashboard'],
            ['href' => route('admin.intelligence.approvals'), 'label' => 'Open Approvals'],
            ['href' => route('admin.intelligence.remediation'), 'label' => 'Open Remediation'],
            ['href' => route('admin.intelligence.assistant'), 'label' => 'Ask AI Assistant'],
        ];
        if ($scoredCount === 0) {
            $heroTone = 'neutral';
            $heroState = ['tone' => 'neutral', 'label' => 'No health scores yet'];
        } elseif ($criticalCount > 0) {
            $heroTone = 'danger';
            $heroState = ['tone' => 'danger', 'label' => 'Critical devices need review'];
        } elseif ($needsAttentionCount > 0) {
            $heroTone = 'warning';
            $heroState = ['tone' => 'warning', 'label' => 'Some devices need review'];
        } else {
            $heroTone = 'success';
            $heroState = ['tone' => 'success', 'label' => 'All scored devices are healthy'];
        }
        $summaryCards = [
            ['label' => 'Healthy Devices', 'value' => $healthyCount, 'icon' => 'heart-pulse', 'tone' => 'success', 'description' => 'Devices currently in the healthy band.'],
            ['label' => 'Needs Review', 'value' => $needsAttentionCount, 'icon' => 'triangle-alert', 'tone' => $needsAttentionCount > 0 ? 'warning' : null, 'description' => 'Warning, degraded, and critical devices combined.'],
            ['label' => 'Critical Devices', 'value' => $criticalCount, 'icon' => 'siren', 'tone' => $criticalCount > 0 ? 'danger' : null, 'description' => 'Highest-priority health issues to review first.'],
            ['label' => 'Pending Actions', 'value' => $pendingWorkCount, 'icon' => 'clock', 'description' => 'Approvals and remediation plans waiting for action.'],
        ];
        $bands = [
            ['key' => 'healthy', 'label' => 'Healthy', 'text' => 'No immediate action needed.', 'count' => $healthyCount, 'tone' => 'success'],
            ['key' => 'warning', 'label' => 'Warning', 'text' => 'Watch closely before the condition worsens.', 'count' => $warningCount, 'tone' => 'warning'],
            ['key' => 'degraded', 'label' => 'Degraded', 'text' => 'Needs operator review and likely action.', 'count' => $degradedCount, 'tone' => 'warning'],
            ['key' => 'critical', 'label' => 'Critical', 'text' => 'Review these first and escalate if needed.', 'count' => $criticalCount, 'tone' => 'danger'],
        ];
    @endphp

    <div class="endpoint-intelligence-shell space-y-5">
        @include('admin.endpoint-intelligence.partials.overview-hero', [
            'heroIcon' => 'heart-pulse',
            'heroTone' => $heroTone,
            'heroState' => $heroState,
            'eyebrow' => 'Fleet Health',
            'title' => 'Simple view of what needs attention now',
            'short' => 'What needs attention now',
            'description' => 'Start with devices in critical or degraded health, then review fresh high-priority findings and pending remediation work.',
            'badges' => $heroBadges,
            'actions' => $heroActions,
        ])
        @include('admin.endpoint-intelligence.partials.smart-nav')

        @include('admin.endpoint-intelligence.partials.overview-stats', [
            'cards' => $summaryCards,
        ])

        <section class="grid gap-5 xl:grid-cols-[0.95fr,1.05fr]">
            <x-ui.card title="Health bands" description="Use this as the first triage split" icon="layers">
                <div class="space-y-4">
                    @foreach ($bands as $band)
                        <div data-band="{{ $band['key'] }}">
                            <div class="flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <x-ui.badge :tone="$band['tone']" :label="$band['label']" />
                                    <p class="ds-section__text">{{ $band['text'] }}</p>
                                </div>
                                <span class="text-2xl font-semibold" translate="no">{{ $band['count'] }}</span>
                            </div>
                            <x-ui.progress class="mt-2" :value="$band['count']" :max="max(1, $scoredCount)" :tone="$band['tone'] === 'success' ? 'success' : $band['tone']" :label="$band['label']" />
                        </div>
                    @endforeach
                </div>
            </x-ui.card>

            <x-ui.card title="How current the intelligence is" description="Data Freshness" icon="clock">
                <div class="grid gap-3 md:grid-cols-3">
                    <div class="ds-stat">
                        <p class="ds-stat__label"><span>Health Scores</span></p>
                        <p class="ds-stat__value" style="font-size:1.05rem">{{ $healthFreshness }}</p>
                        <p class="ds-stat__hint">Stale devices: {{ $staleHealthDevices }} | Missing: {{ $missingHealthDevices }}</p>
                    </div>
                    <div class="ds-stat">
                        <p class="ds-stat__label"><span>Risk Scores</span></p>
                        <p class="ds-stat__value" style="font-size:1.05rem">{{ $riskFreshness }}</p>
                        <p class="ds-stat__hint">Stale devices: {{ data_get($freshness, 'stale_risk_devices', 0) }} | Missing: {{ data_get($freshness, 'risk_missing_devices', 0) }}</p>
                    </div>
                    <div class="ds-stat">
                        <p class="ds-stat__label"><span>Active Findings</span></p>
                        <p class="ds-stat__value" style="font-size:1.05rem">{{ $findingFreshness }}</p>
                        <p class="ds-stat__hint">Shows how recent the evidence is behind current findings.</p>
                    </div>
                </div>
            </x-ui.card>
        </section>

        <x-ui.card title="Devices that need operator attention" description="Start at the top of this list and open the device detail page for investigation." icon="laptop" flush>
            <x-slot:actions>
                <x-ui.button variant="secondary" size="sm" :href="route('admin.intelligence.risk')">Open Risk Dashboard</x-ui.button>
            </x-slot:actions>
            @if ($topUnhealthy->isEmpty())
                <x-ui.empty title="No unhealthy devices found right now." text="Devices appear here when their health score drops into warning, degraded or critical." icon="heart-pulse" />
            @else
                <div class="ds-table-wrap">
                    <table class="ds-table">
                        <thead>
                            <tr>
                                <th>Device</th>
                                <th>Score</th>
                                <th>Status</th>
                                <th>Updated</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($topUnhealthy as $score)
                                <tr>
                                    <td>
                                        <p class="font-medium" translate="no">{{ $topUnhealthyDeviceNames[$score->device_id] ?? $score->device_id }}</p>
                                        <p class="text-xs" style="color:var(--ds-muted)" translate="no">{{ $score->device_id }}</p>
                                    </td>
                                    <td class="font-medium">{{ $score->score }}</td>
                                    <td><x-intelligence.level :value="$score->band" /></td>
                                    <td>{{ optional($score->scored_at)->diffForHumans() }}</td>
                                    <td><x-ui.button variant="ghost" size="sm" icon="arrow-right" :href="route('admin.intelligence.health.device', $score->device_id)">Open device</x-ui.button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="High-priority alerts" description="These are the strongest signals currently driving health and risk concerns." icon="triangle-alert">
            <x-slot:actions>
                <x-ui.button variant="secondary" size="sm" :href="route('admin.intelligence.assistant')">Ask AI Assistant</x-ui.button>
            </x-slot:actions>
            @if ($priorityFindings->isEmpty())
                <x-ui.empty title="No high-priority findings right now." text="Findings show up here when devices report a high or critical signal." icon="circle-check" />
            @else
                <div class="grid gap-3 lg:grid-cols-2">
                    @foreach ($priorityFindings as $finding)
                        <div class="ds-stat">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-semibold capitalize">{{ str_replace('_', ' ', (string) $finding->finding_type) }}</p>
                                    <p class="ds-stat__hint">
                                        @if ($finding->device_id)
                                            <span translate="no">{{ $priorityFindingDeviceNames[$finding->device_id] ?? $finding->device_id }}</span>
                                        @else
                                            Fleet scope
                                        @endif
                                    </p>
                                </div>
                                <x-intelligence.level :value="$finding->severity" />
                            </div>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <span class="ds-chip">Confidence {{ \App\Support\LocaleNumber::format((float) $finding->confidence, 0) }}</span>
                                <span class="ds-chip">Seen {{ optional($finding->last_seen_at)->diffForHumans() }}</span>
                            </div>
                            @if ($finding->device_id)
                                <div class="mt-3">
                                    <x-ui.button variant="ghost" size="sm" icon="arrow-right" :href="route('admin.intelligence.health.device', $finding->device_id)">Open device detail</x-ui.button>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </div>
</x-admin-layout>

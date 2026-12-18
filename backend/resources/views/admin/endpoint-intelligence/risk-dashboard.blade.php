<x-admin-layout title="Risk & Threat Dashboard" heading="Risk & Threat Dashboard">
    @php
        $fleetRiskAverage = isset($metrics['fleet_risk_average']) ? \App\Support\LocaleNumber::format((float) $metrics['fleet_risk_average'], 1) : 'N/A';
        $openFindingsCount = (int) ($metrics['open_findings'] ?? 0);
        $highOrCriticalCount = (int) ($metrics['high_or_critical'] ?? 0);
        $devicesAtRiskCount = (int) ($metrics['devices_at_risk'] ?? 0);
        $staleRiskDevices = (int) data_get($freshness, 'stale_risk_devices', 0);
        $missingRiskScores = (int) data_get($freshness, 'risk_missing_devices', 0);
        $latestRiskUpdate = trim((string) data_get($freshness, 'risk_latest.age_human', '')) ?: 'None yet';
        $staleThresholdMinutes = (int) data_get($freshness, 'stale_after_minutes', 120);
        $heroBadges = [
            ['class' => 'ei-chip ei-chip-primary', 'label' => 'Average risk: '.$fleetRiskAverage],
            ['class' => 'ei-chip', 'label' => 'Latest update: '.$latestRiskUpdate],
            ['class' => 'ei-chip', 'label' => 'Stale threshold: '.$staleThresholdMinutes.' min'],
        ];
        $heroActions = [
            ['href' => route('admin.intelligence.remediation'), 'label' => 'Open Remediation'],
            ['href' => route('admin.intelligence.health'), 'label' => 'Open Health'],
            ['href' => route('admin.intelligence.incidents'), 'label' => 'Open Incidents'],
            ['href' => route('admin.intelligence.approvals'), 'label' => 'Open Approvals'],
        ];
        if ($highOrCriticalCount > 0) {
            $heroTone = 'danger';
            $heroState = ['tone' => 'danger', 'label' => 'High-priority findings are open'];
        } elseif ($openFindingsCount > 0) {
            $heroTone = 'warning';
            $heroState = ['tone' => 'warning', 'label' => 'Open findings to review'];
        } else {
            $heroTone = 'success';
            $heroState = ['tone' => 'success', 'label' => 'No open findings'];
        }
        $summaryCards = [
            ['label' => 'Open Findings', 'value' => $openFindingsCount, 'icon' => 'clipboard-list', 'description' => 'All active risk findings currently in queue.'],
            ['label' => 'High Priority', 'value' => $highOrCriticalCount, 'icon' => 'siren', 'tone' => $highOrCriticalCount > 0 ? 'danger' : null, 'description' => 'High and critical findings that should be reviewed first.'],
            ['label' => 'Devices At Risk', 'value' => $devicesAtRiskCount, 'icon' => 'shield-alert', 'tone' => $devicesAtRiskCount > 0 ? 'warning' : null, 'description' => 'Devices with elevated risk scores.'],
            ['label' => 'Data Gaps', 'value' => $staleRiskDevices + $missingRiskScores, 'icon' => 'database', 'tone' => ($staleRiskDevices + $missingRiskScores) > 0 ? 'warning' : null, 'description' => 'Stale or missing risk scores that can reduce confidence.'],
        ];
    @endphp

    <div class="endpoint-intelligence-shell space-y-5">
        @include('admin.endpoint-intelligence.partials.overview-hero', [
            'heroIcon' => 'shield-alert',
            'heroTone' => $heroTone,
            'heroState' => $heroState,
            'eyebrow' => 'Risk Dashboard',
            'title' => 'See what is risky, why it matters, and what to review first',
            'short' => 'What is risky and why',
            'description' => 'Use this page to identify endpoints with elevated risk, review active findings, and move into approvals or remediation when action is needed.',
            'badges' => $heroBadges,
            'actions' => $heroActions,
        ])
        @include('admin.endpoint-intelligence.partials.smart-nav')

        @include('admin.endpoint-intelligence.partials.overview-stats', [
            'cards' => $summaryCards,
        ])

        <section class="grid gap-5 xl:grid-cols-[0.9fr,1.1fr]">
            <x-ui.card data-ei-classic title="Risk review checklist" description="What To Check" icon="list-checks">
                <ol class="ds-steps">
                    <x-ui.step number="1" state="current" title="Confirm the signal is current">
                        <span>Latest risk update:</span> <span>{{ $latestRiskUpdate }}</span>
                    </x-ui.step>
                    <x-ui.step number="2" title="Start with high and critical findings">
                        {{ $highOrCriticalCount }} findings are already in the priority queue.
                    </x-ui.step>
                    <x-ui.step number="3" title="Open the affected device">
                        Use device detail for operational investigation and executive summary for security context.
                    </x-ui.step>
                    <x-ui.step number="4" title="Move into approvals or remediation">
                        Use those pages when a response action needs review, approval, execution, or rollback.
                    </x-ui.step>
                </ol>
            </x-ui.card>

            <x-ui.card title="How current the scoring is" description="Risk Freshness" icon="clock">
                <div class="grid gap-3 md:grid-cols-3">
                    <div class="ds-stat">
                        <p class="ds-stat__label"><span>Latest Risk Update</span></p>
                        <p class="ds-stat__value" style="font-size:1.05rem">{{ $latestRiskUpdate }}</p>
                        <p class="ds-stat__hint">Most recent risk scoring signal received.</p>
                    </div>
                    <div class="ds-stat" @if ($staleRiskDevices > 0) data-tone="warning" @endif>
                        <p class="ds-stat__label"><span>Stale Risk Devices</span></p>
                        <p class="ds-stat__value" translate="no">{{ $staleRiskDevices }}</p>
                        <p class="ds-stat__hint">Devices whose scores may be too old to trust fully.</p>
                    </div>
                    <div class="ds-stat" @if ($missingRiskScores > 0) data-tone="warning" @endif>
                        <p class="ds-stat__label"><span>Missing Risk Scores</span></p>
                        <p class="ds-stat__value" translate="no">{{ $missingRiskScores }}</p>
                        <p class="ds-stat__hint">Devices without current risk scoring data.</p>
                    </div>
                </div>
            </x-ui.card>
        </section>

        <x-ui.card title="Highest risk devices" description="These are the best starting points when you need to triage current risk quickly." icon="shield-alert">
            @if ($topDevices->isEmpty())
                <x-ui.empty title="No risk scores are available yet." text="Scores appear after devices report telemetry. Open the health page to check data freshness." icon="shield-alert">
                    <x-ui.button variant="secondary" :href="route('admin.intelligence.health')">Open Health</x-ui.button>
                </x-ui.empty>
            @else
                <div class="grid gap-3 lg:grid-cols-2 xl:grid-cols-3">
                    @foreach ($topDevices as $score)
                        @php
                            $deviceId = (string) ($score->device_id ?? '');
                            $deviceName = $deviceNames->get($deviceId);
                        @endphp
                        <div class="ds-stat" @if (! $deviceName) data-tone="warning" @endif>
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-semibold" @if ($deviceName) translate="no" @endif>{{ $deviceName ?: 'Unknown device record' }}</p>
                                    <p class="ds-stat__hint">ID: <span translate="no">{{ $deviceId !== '' ? $deviceId : 'missing' }}</span></p>
                                </div>
                                <x-ui.badge :tone="$deviceName ? 'danger' : 'warning'" :icon="$deviceName ? 'shield-alert' : 'triangle-alert'">Risk {{ $score->score }}</x-ui.badge>
                            </div>
                            <p class="ds-stat__hint mt-2">Updated {{ optional($score->scored_at)->diffForHumans() }}</p>
                            @if ($deviceName)
                                <div class="mt-3 flex flex-wrap gap-2">
                                    <x-ui.button variant="secondary" size="sm" :href="route('admin.intelligence.health.device', $deviceId)">Open device</x-ui.button>
                                    <x-ui.button variant="ghost" size="sm" :href="route('admin.intelligence.executive', $deviceId)">Executive summary</x-ui.button>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="Current risk queue" description="Read these as the reasons a device or the fleet is being scored as risky." icon="clipboard-list" flush>
            <x-slot:actions>
                <x-ui.button variant="secondary" size="sm" :href="route('admin.intelligence.incidents')">Open Incidents</x-ui.button>
            </x-slot:actions>
            @if ($findings->isEmpty())
                <x-ui.empty title="No findings in the current queue." text="Findings appear here when a device reports a risky signal." icon="circle-check" />
            @else
                <div class="ds-table-wrap">
                    <table class="ds-table">
                        <thead>
                            <tr>
                                <th>Finding</th>
                                <th>Priority</th>
                                <th>Status</th>
                                <th>Device</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($findings as $finding)
                                @php
                                    $deviceId = (string) ($finding->device_id ?? '');
                                    $deviceName = $deviceNames->get($deviceId);
                                @endphp
                                <tr>
                                    <td>
                                        <p class="font-medium">{{ data_get($finding->evidence ?? [], 'summary', $finding->finding_type) }}</p>
                                        <p class="text-xs capitalize" style="color:var(--ds-muted)">{{ str_replace('_', ' ', (string) $finding->finding_type) }}</p>
                                    </td>
                                    <td><x-intelligence.level :value="$finding->severity" /></td>
                                    <td><x-intelligence.level :value="$finding->status" /></td>
                                    <td>
                                        @if ($deviceName)
                                            <p class="font-medium" translate="no">{{ $deviceName }}</p>
                                            <p class="text-xs" style="color:var(--ds-muted)">ID: <span translate="no">{{ $deviceId }}</span></p>
                                        @elseif ($deviceId === '')
                                            <x-ui.badge tone="neutral">No device attached</x-ui.badge>
                                        @else
                                            <x-ui.badge tone="warning">Device record unavailable</x-ui.badge>
                                            <p class="font-mono text-xs" style="color:var(--ds-muted)">ID: <span translate="no">{{ $deviceId }}</span></p>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($deviceName)
                                            <div class="flex flex-wrap gap-2">
                                                <x-ui.button variant="ghost" size="sm" :href="route('admin.intelligence.health.device', $deviceId)">Open device</x-ui.button>
                                                <x-ui.button variant="ghost" size="sm" :href="route('admin.intelligence.executive', $deviceId)">Summary</x-ui.button>
                                            </div>
                                        @else
                                            <span class="text-xs" style="color:var(--ds-muted)">No linked action</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>
    </div>
</x-admin-layout>

<x-admin-layout :title="'Device Health: '.$device->hostname" :heading="$device->hostname">
    @php
        $bandWord = strtolower((string) ($health?->band ?? 'unknown'));
        $heroTone = match ($bandWord) {
            'critical' => 'danger',
            'degraded', 'warning' => 'warning',
            'healthy' => 'success',
            default => 'neutral',
        };
        $statTone = $heroTone === 'neutral' || $heroTone === 'success' ? null : $heroTone;
        $staleMinutes = data_get($freshness, 'stale_after_minutes', 120);
    @endphp
    <div class="endpoint-intelligence-shell space-y-5">
    <x-ui.page-header :title="$device->hostname" description="Health and risk of this device" help="Health score, risk and signal recency for this device. Use it to decide whether the device needs attention." icon="heart-pulse">
        <x-ui.button variant="secondary" icon="activity" :href="route('admin.intelligence.telemetry.device', $device->id)">Telemetry Detail</x-ui.button>
        <x-ui.button variant="secondary" icon="file-text" :href="route('admin.intelligence.executive', $device->id)">Executive Summary</x-ui.button>
    </x-ui.page-header>

    <x-ui.hero :tone="$heroTone" icon="heart-pulse" :title="$device->hostname" :data-title="true">
        <div class="flex flex-wrap items-center gap-2">
            @if ($health)
                <x-intelligence.level :value="$health->band" />
                <span class="ds-chip">Health Score: {{ $health->score }}</span>
            @else
                <x-ui.badge tone="neutral" label="No health score yet" />
            @endif
            @if ($risk)<span class="ds-chip">Risk Score: {{ $risk->score }}</span>@endif
        </div>
    </x-ui.hero>

    <section class="ds-stats">
        <x-ui.stat label="Health Score" :value="$health?->score ?? 'N/A'" icon="heart-pulse" :tone="$statTone" />
        <x-ui.stat label="Health Band" :value="ucfirst($health?->band ?? 'unknown')" icon="activity" :tone="$statTone" />
        <x-ui.stat label="Risk Score" :value="$risk?->score ?? 'N/A'" icon="shield-alert" />
        <x-ui.stat label="Failure Risk" :value="$health?->predicted_failure_risk ?? 'N/A'" icon="triangle-alert" />
    </section>

    <x-ui.card title="Signal recency for this endpoint" description="Intelligence Freshness" icon="clock">
        <x-slot:actions>
            <span class="ds-chip">Stale threshold: {{ $staleMinutes }} minutes</span>
        </x-slot:actions>
        <div class="grid gap-3 md:grid-cols-3">
            <div class="ds-stat" @if (data_get($freshness, 'health.is_stale')) data-tone="warning" @endif>
                <p class="ds-stat__label"><span>Health</span></p>
                <p class="ds-stat__value" style="font-size:1.05rem">{{ data_get($freshness, 'health.age_human', 'No data yet') }}</p>
                @if (data_get($freshness, 'health.is_stale'))<p class="ds-stat__hint">Stale</p>@endif
            </div>
            <div class="ds-stat" @if (data_get($freshness, 'risk.is_stale')) data-tone="warning" @endif>
                <p class="ds-stat__label"><span>Risk</span></p>
                <p class="ds-stat__value" style="font-size:1.05rem">{{ data_get($freshness, 'risk.age_human', 'No data yet') }}</p>
                @if (data_get($freshness, 'risk.is_stale'))<p class="ds-stat__hint">Stale</p>@endif
            </div>
            <div class="ds-stat" @if (data_get($freshness, 'finding.is_stale')) data-tone="warning" @endif>
                <p class="ds-stat__label"><span>Active Findings</span></p>
                <p class="ds-stat__value" style="font-size:1.05rem">{{ data_get($freshness, 'finding.age_human', 'No active findings') }}</p>
                @if (data_get($freshness, 'finding.is_stale'))<p class="ds-stat__hint">Stale</p>@endif
            </div>
        </div>
    </x-ui.card>

    <section class="grid gap-5 xl:grid-cols-[1.1fr,0.9fr]">
        <x-ui.card title="Why the score moved" description="Top Contributors" icon="activity">
            <x-slot:actions>
                <x-ui.button variant="secondary" size="sm" :href="route('admin.intelligence.executive', $device->id)">Executive Summary</x-ui.button>
                <x-ui.button variant="secondary" size="sm" :href="route('admin.intelligence.telemetry.device', $device->id)">Telemetry Detail</x-ui.button>
            </x-slot:actions>
            @php $contributors = $health?->contributors ?? []; @endphp
            @if (count($contributors) === 0)
                <x-ui.empty title="No contributor breakdown is available yet." text="The breakdown appears after the next health score is calculated." icon="activity" />
            @else
                <div class="space-y-3">
                    @foreach ($contributors as $contributor)
                        <div class="ds-stat">
                            <div class="flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-medium">{{ $contributor['label'] ?? $contributor['factor'] ?? 'factor' }}</p>
                                    <p class="ds-stat__hint">Observed value: {{ is_scalar($contributor['value'] ?? null) ? $contributor['value'] : json_encode($contributor['value'] ?? null) }}</p>
                                </div>
                                <x-ui.badge tone="warning" icon="triangle-alert"><span translate="no">-{{ $contributor['impact'] ?? '0' }}</span></x-ui.badge>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="Health and risk context" description="Recent Findings" icon="clipboard-list">
            @if ($findings->isEmpty())
                <x-ui.empty title="No findings for this device." text="Findings appear here when this device reports a risky signal." icon="circle-check" />
            @else
                <div class="space-y-3">
                    @foreach ($findings as $finding)
                        <div class="ds-stat">
                            <div class="flex items-center justify-between gap-3">
                                <p class="font-medium">{{ data_get($finding->evidence ?? [], 'summary', $finding->finding_type) }}</p>
                                <x-intelligence.level :value="$finding->severity" />
                            </div>
                            <p class="ds-stat__hint">Updated {{ optional($finding->last_seen_at)->diffForHumans() }}</p>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </section>
    </div>
</x-admin-layout>

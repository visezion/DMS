<x-admin-layout :title="'Executive Summary: '.$device->hostname" heading="Device Executive Summary">
    @php
        $hasIncident = $incident !== null;
        $heroTone = $hasIncident ? (in_array(strtolower((string) $incident->severity), ['critical', 'high'], true) ? 'danger' : 'warning') : 'success';
    @endphp
    <div class="endpoint-intelligence-shell space-y-5">
    <x-ui.page-header title="Device Executive Summary" description="Short device summary" help="A short summary of this device: health, risk and its current incident. Handy for handovers and reports." icon="file-text">
        <x-ui.button variant="secondary" icon="activity" :href="route('admin.intelligence.telemetry.device', $device->id)">Telemetry Detail</x-ui.button>
    </x-ui.page-header>

    <x-ui.hero :tone="$heroTone" icon="file-text" :title="$device->hostname" :data-title="true">
        <div class="flex flex-wrap items-center gap-2">
            @if ($hasIncident)
                <x-ui.badge :tone="$heroTone" icon="siren" label="This device has an open incident" />
            @else
                <x-ui.badge tone="success" label="No open incident" />
            @endif
        </div>
    </x-ui.hero>

    <section class="ds-stats">
        <x-ui.stat label="Device" :value="$device->hostname" icon="laptop" :no-translate="true" />
        <x-ui.stat label="Health" :value="$health?->score ?? 'N/A'" icon="heart-pulse" />
        <x-ui.stat label="Risk" :value="$risk?->score ?? 'N/A'" icon="shield-alert" />
        <x-ui.stat label="Open Findings" :value="$findings->count()" icon="clipboard-list" :tone="$findings->count() > 0 ? 'warning' : null" />
    </section>

    <section class="grid gap-5 xl:grid-cols-[1fr,1fr]">
        <x-ui.card :title="$incident?->title ?? 'No open incident'" description="Current Incident" icon="siren">
            <x-slot:actions>
                <x-ui.button variant="secondary" size="sm" :href="route('admin.intelligence.telemetry.device', $device->id)">Telemetry Detail</x-ui.button>
            </x-slot:actions>
            <p class="text-sm">{{ $incident?->summary ?? 'The device currently has no correlated open incident.' }}</p>
            @if ($findings->isNotEmpty())
                <div class="mt-4 space-y-3">
                    @foreach ($findings as $finding)
                        <div class="ds-stat">
                            <div class="flex items-center justify-between gap-3">
                                <p class="font-medium">{{ data_get($finding->evidence ?? [], 'summary', $finding->finding_type) }}</p>
                                <x-intelligence.level :value="$finding->severity" />
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="Recent Action Outcomes" icon="history">
            @if ($recentActions->isEmpty())
                <x-ui.empty title="No remediation actions have run for this device." text="Outcomes appear here after a remediation plan runs on this device." icon="history" />
            @else
                <ol class="ds-timeline">
                    @foreach ($recentActions as $action)
                        <x-ui.timeline-item :tone="in_array(strtolower((string) $action->status), ['failed', 'error'], true) ? 'danger' : (in_array(strtolower((string) $action->status), ['success', 'completed', 'succeeded'], true) ? 'success' : 'neutral')">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="font-medium">Action {{ $action->action_id }}</p>
                                <x-intelligence.level :value="$action->status" />
                            </div>
                            <p class="mt-1 text-xs" style="color:var(--ds-muted)">Job {{ $action->job_id }} | {{ optional($action->created_at)->diffForHumans() }}</p>
                        </x-ui.timeline-item>
                    @endforeach
                </ol>
            @endif
        </x-ui.card>
    </section>
    </div>
</x-admin-layout>

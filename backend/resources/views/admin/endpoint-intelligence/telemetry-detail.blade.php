<x-admin-layout :title="'Telemetry: '.$device->hostname" :heading="'Telemetry: '.$device->hostname">
    @php
        $agentSections = [
            'Runtime Diagnostics' => data_get($rawPayload, 'runtime_diagnostics', []),
            'UWF Status' => data_get($rawPayload, 'uwf_status', []),
            'Inventory' => data_get($rawPayload, 'inventory', []),
            'Behavior Summary' => $behaviorSummary,
        ];

        $windowsSections = [
            'Basic Device Identity' => data_get($windowsTelemetry, 'basic_device_identity', []),
            'System Health and Performance' => data_get($windowsTelemetry, 'system_health_and_performance', []),
            'Windows Event Logs' => data_get($windowsTelemetry, 'windows_event_logs', []),
            'Process and Application Activity' => data_get($windowsTelemetry, 'process_and_application_activity', []),
            'Security Posture' => data_get($windowsTelemetry, 'security_posture', []),
            'Authentication and User Activity' => data_get($windowsTelemetry, 'authentication_and_user_activity', []),
            'File and Storage Activity' => data_get($windowsTelemetry, 'file_and_storage_activity', []),
            'Network Telemetry' => data_get($windowsTelemetry, 'network_telemetry', []),
            'Configuration and Policy State' => data_get($windowsTelemetry, 'configuration_and_policy_state', []),
            'Smart Operational Data' => data_get($windowsTelemetry, 'smart_operational_data', []),
        ];

        $displaySnapshotAt = $isLivePreview
            ? ($livePreviewGeneratedAt ?? null)
            : ($snapshot?->snapshot_at ?? null);
    @endphp

    <div class="endpoint-intelligence-shell space-y-4 sm:space-y-5">
        <x-ui.page-header :title="$device->hostname" description="Latest device telemetry" help="Device Telemetry: the latest stored snapshot, or a live preview from the last check-in." icon="activity">
            <x-ui.button variant="secondary" icon="heart-pulse" :href="route('admin.intelligence.health.device', $device->id)">Device Health</x-ui.button>
            <x-ui.button variant="secondary" icon="file-text" :href="route('admin.intelligence.executive', $device->id)">Executive Summary</x-ui.button>
            <x-ui.button variant="secondary" icon="sparkles" :href="route('admin.intelligence.assistant')">AI Assistant</x-ui.button>
        </x-ui.page-header>
        @include('partials.modern-desk.intelligence-shell')

        @if ($isLivePreview)
            <x-ui.alert tone="warning">
                Stored intelligence snapshot is not available yet. Showing a live telemetry preview derived from the latest device check-in payload.
            </x-ui.alert>
        @endif
        @if ($collectorError)
            <x-ui.alert tone="danger">Collector: {{ $collectorError }}</x-ui.alert>
        @endif

        <section class="ds-stats">
            <x-ui.stat :label="$isLivePreview ? 'Live preview generated' : 'Snapshot'" :value="optional($displaySnapshotAt)->format('Y-m-d H:i:s') ?? 'Not available'" icon="clock" :tone="$isLivePreview ? 'warning' : null" :no-translate="true" />
            <x-ui.stat label="Behavior events" :value="data_get($behaviorSummary, 'recent_event_count', 0)" icon="activity" />
        </section>

        <x-ui.card title="Jump to a section" icon="list-checks">
            <div class="flex max-w-full flex-wrap gap-2">
                @foreach (array_keys($agentSections) as $sectionTitle)
                    <a href="#{{ \Illuminate\Support\Str::slug($sectionTitle) }}" class="ds-chip">{{ $sectionTitle }}</a>
                @endforeach
                @foreach (array_keys($windowsSections) as $sectionTitle)
                    <a href="#{{ \Illuminate\Support\Str::slug($sectionTitle) }}" class="ds-chip">{{ $sectionTitle }}</a>
                @endforeach
                @if ($collectorError || filled(data_get($windowsTelemetryMeta, 'collector')))
                    <a href="#collector-metadata" class="ds-chip">Collector Metadata</a>
                @endif
                <a href="#raw-snapshot" class="ds-chip">Raw Snapshot</a>
            </div>
        </x-ui.card>

        <section class="grid gap-4 xl:grid-cols-[0.95fr,1.05fr] xl:gap-5">
            <x-ui.card title="Device identity and ownership" description="Identity" icon="laptop">
                <dl class="grid gap-3 sm:grid-cols-2">
                    @foreach ([
                        'hostname' => data_get($identity, 'hostname'),
                        'serial_number' => data_get($identity, 'serial_number'),
                        'manufacturer' => data_get($identity, 'manufacturer'),
                        'model' => data_get($identity, 'model'),
                        'windows_edition' => data_get($identity, 'windows_edition'),
                        'windows_build_number' => data_get($identity, 'windows_build_number'),
                        'bios_uefi_version' => data_get($identity, 'bios_uefi_version'),
                        'physical_location' => data_get($identity, 'physical_location'),
                    ] as $label => $value)
                        <div class="ds-stat">
                            <dt class="ds-stat__label">{{ str($label)->replace('_', ' ') }}</dt>
                            <dd class="mt-1 break-words text-sm font-medium">{{ filled($value) ? $value : 'Not provided' }}</dd>
                        </div>
                    @endforeach
                </dl>
            </x-ui.card>

            <x-ui.card title="Engine input metrics" description="Derived Metrics" icon="cpu">
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach ([
                        'cpu_usage_percent',
                        'memory_usage_percent',
                        'disk_free_percent',
                        'failed_logins_24h',
                        'patch_gap_count',
                        'external_connections_24h',
                        'running_process_count',
                        'installed_software_count',
                    ] as $metricKey)
                        <div class="ds-stat">
                            <p class="ds-stat__label">{{ str($metricKey)->replace('_', ' ') }}</p>
                            <p class="ds-stat__value">
                                @php($value = data_get($metrics, $metricKey))
                                {{ ($value === null || $value === '') ? 'N/A' : $value }}
                            </p>
                        </div>
                    @endforeach
                </div>
            </x-ui.card>
        </section>

        <x-ui.section title="Everything the endpoint agent stored for this snapshot" text="Agent Payload" icon="database" />
        <div class="grid gap-4 xl:grid-cols-2 xl:gap-5">
            @foreach ($agentSections as $sectionTitle => $sectionData)
                <x-ui.card :title="$sectionTitle" description="Agent Section" icon="file-text" id="{{ \Illuminate\Support\Str::slug($sectionTitle) }}">
                    <pre class="max-w-full overflow-x-auto whitespace-pre-wrap break-all rounded-lg border p-3 text-xs leading-5" style="border-color:var(--ds-border);background:var(--ds-surface-2)">{{ json_encode($sectionData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                </x-ui.card>
            @endforeach
        </div>

        <x-ui.section title="Full collected Windows telemetry sections" text="Windows Telemetry" icon="monitor" />
        <div class="grid gap-4 xl:grid-cols-2 xl:gap-5">
            @foreach ($windowsSections as $sectionTitle => $sectionData)
                <x-ui.card :title="$sectionTitle" description="Windows Section" icon="file-text" id="{{ \Illuminate\Support\Str::slug($sectionTitle) }}">
                    <pre class="max-w-full overflow-x-auto whitespace-pre-wrap break-all rounded-lg border p-3 text-xs leading-5" style="border-color:var(--ds-border);background:var(--ds-surface-2)">{{ json_encode($sectionData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                </x-ui.card>
            @endforeach
        </div>

        @if ($collectorError || filled(data_get($windowsTelemetryMeta, 'collector')))
            <x-ui.card title="Collector Metadata" description="Windows telemetry collector state" icon="server" id="collector-metadata">
                <pre class="max-w-full overflow-x-auto whitespace-pre-wrap break-all rounded-lg border p-3 text-xs leading-5" style="border-color:var(--ds-border);background:var(--ds-surface-2)">{{ json_encode($windowsTelemetryMeta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
            </x-ui.card>
        @endif

        <x-ui.card title="Raw Snapshot" description="Complete stored payload" icon="database" id="raw-snapshot">
            <pre class="max-w-full overflow-x-auto whitespace-pre-wrap break-all rounded-lg border p-3 text-xs leading-5" style="border-color:var(--ds-border);background:var(--ds-surface-2)">{{ json_encode($rawPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
        </x-ui.card>
    </div>
</x-admin-layout>

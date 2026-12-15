<x-admin-layout :title="$incident->title" heading="Incident Timeline">
    @php
        $incidentTone = match (strtolower((string) $incident->severity)) {
            'critical' => 'danger',
            'high', 'medium' => 'warning',
            default => 'neutral',
        };
        $eventTone = static function ($event): string {
            $delta = (float) ($event->risk_delta ?? 0);
            return $delta > 0 ? 'warning' : ($delta < 0 ? 'success' : 'neutral');
        };
    @endphp
    <div class="endpoint-intelligence-shell space-y-5">
    <x-ui.page-header title="Incident Timeline" description="Events in this incident" :help="$incident->title.'. The timeline lists the related findings and actions in the order they happened.'" icon="siren">
        <x-ui.button variant="secondary" icon="arrow-left" :href="route('admin.intelligence.incidents')">Open Incidents</x-ui.button>
    </x-ui.page-header>

    <x-ui.hero :tone="$incidentTone" icon="siren" :title="$incident->title" :data-title="true">
        <div class="flex flex-wrap items-center gap-2">
            <x-intelligence.level :value="$incident->severity" />
            <x-intelligence.level :value="$incident->status" />
            <span class="ds-chip">Confidence {{ $incident->confidence }}</span>
        </div>
    </x-ui.hero>

    <section class="ds-stats">
        <x-ui.stat label="Severity" :value="ucfirst((string) $incident->severity)" icon="triangle-alert" :tone="$incidentTone === 'neutral' ? null : $incidentTone" />
        <x-ui.stat label="Confidence" :value="$incident->confidence" icon="target" />
        <x-ui.stat label="Status" :value="ucfirst((string) $incident->status)" icon="activity" />
        <x-ui.stat label="Device" :value="$incident->primary_device_id" icon="laptop" :no-translate="true" />
    </section>

    <section class="grid gap-5 xl:grid-cols-[1.2fr,0.8fr]">
        <x-ui.card title="Event Timeline" :description="$incident->title" icon="history">
            @if ($events->isEmpty())
                <x-ui.empty title="No timeline events are attached yet." text="Events appear here as findings and actions are linked to this incident." icon="history" />
            @else
                <ol class="ds-timeline">
                    @foreach ($events as $event)
                        <x-ui.timeline-item :tone="$eventTone($event)">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="font-medium">{{ $event->event_type }}</p>
                                    <p class="text-xs" style="color:var(--ds-muted)"><span translate="no">{{ $event->actor_user ?? 'system' }} | {{ optional($event->occurred_at)->toIso8601String() }}</span></p>
                                </div>
                                <span class="ds-chip" translate="no">{{ $event->risk_delta }}</span>
                            </div>
                            @if (!empty($event->evidence))
                                <pre class="mt-2 whitespace-pre-wrap break-all text-xs" style="color:var(--ds-text-2)">{{ json_encode($event->evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                            @endif
                        </x-ui.timeline-item>
                    @endforeach
                </ol>
            @endif
        </x-ui.card>

        <x-ui.card title="Generated summaries" description="Narrative Versions" icon="scroll-text">
            @if ($incident->timelines->isEmpty())
                <x-ui.empty title="No incident narratives built yet." text="A summary is written once the timeline has enough events." icon="scroll-text" />
            @else
                <div class="space-y-3">
                    @foreach ($incident->timelines as $timeline)
                        <div class="ds-stat">
                            <div class="flex items-center justify-between gap-3">
                                <p class="font-medium">Version {{ $timeline->version }}</p>
                                <span class="text-xs" style="color:var(--ds-muted)">{{ optional($timeline->generated_at)->diffForHumans() }}</span>
                            </div>
                            <p class="mt-2 text-sm">{{ $timeline->summary }}</p>
                            <pre class="mt-2 whitespace-pre-wrap break-all text-xs" style="color:var(--ds-text-2)">{{ $timeline->narrative }}</pre>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </section>
    </div>
</x-admin-layout>

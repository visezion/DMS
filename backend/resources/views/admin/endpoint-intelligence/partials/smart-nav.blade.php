@php
    $viewer = auth()->user();
    $can = static function (?string $permission) use ($viewer): bool {
        if ($viewer === null || $permission === null || $permission === '') {
            return false;
        }

        return method_exists($viewer, 'hasPermission') ? $viewer->hasPermission($permission) : false;
    };

    $pagePatterns = [
        'health' => ['admin.intelligence.health*'],
        'risk' => ['admin.intelligence.risk*', 'admin.intelligence.executive*'],
        'incidents' => ['admin.intelligence.incidents*'],
        'assistant' => ['admin.intelligence.assistant*'],
        'approvals' => ['admin.intelligence.approvals*'],
        'remediation' => ['admin.intelligence.remediation*'],
        'actions' => ['admin.intelligence.actions*'],
        'autonomy' => ['admin.intelligence.autonomy*', 'admin.intelligence.autonomous*'],
    ];

    $currentKey = array_key_first($pagePatterns);
    foreach ($pagePatterns as $key => $patterns) {
        foreach ($patterns as $pattern) {
            if (request()->routeIs($pattern)) {
                $currentKey = $key;
                break 2;
            }
        }
    }

    $pageGuides = [
        'health' => [
            'stage' => 'Detect',
            'message' => 'Start here to see which devices need attention first and whether the telemetry is fresh enough to trust.',
            'next' => [
                ['label' => 'Open Risk', 'route' => route('admin.intelligence.risk'), 'permission' => 'risk.read'],
                ['label' => 'Ask Assistant', 'route' => route('admin.intelligence.assistant'), 'permission' => 'assistant.use'],
            ],
        ],
        'risk' => [
            'stage' => 'Investigate',
            'message' => 'Use risk to understand why an endpoint or the fleet is unsafe and which signals are driving priority.',
            'next' => [
                ['label' => 'Open Incidents', 'route' => route('admin.intelligence.incidents'), 'permission' => 'incidents.read'],
                ['label' => 'Open Remediation', 'route' => route('admin.intelligence.remediation'), 'permission' => 'remediation.read'],
            ],
        ],
        'incidents' => [
            'stage' => 'Correlate',
            'message' => 'Incidents group related signals into one narrative so the operator can follow the event from cause to response.',
            'next' => [
                ['label' => 'Open Approvals', 'route' => route('admin.intelligence.approvals'), 'permission' => 'remediation.approve'],
                ['label' => 'Open Remediation', 'route' => route('admin.intelligence.remediation'), 'permission' => 'remediation.read'],
            ],
        ],
        'assistant' => [
            'stage' => 'Explain',
            'message' => 'Use the assistant when you want a faster explanation, likely causes, or safer next steps without reading every raw signal yourself.',
            'next' => [
                ['label' => 'Open Risk', 'route' => route('admin.intelligence.risk'), 'permission' => 'risk.read'],
                ['label' => 'Open Remediation', 'route' => route('admin.intelligence.remediation'), 'permission' => 'remediation.read'],
            ],
        ],
        'approvals' => [
            'stage' => 'Decide',
            'message' => 'Approvals is the human checkpoint before higher-impact response actions are allowed to run.',
            'next' => [
                ['label' => 'Approve or reject now', 'route' => route('admin.intelligence.approvals'), 'permission' => 'remediation.approve'],
                ['label' => 'Track in Remediation', 'route' => route('admin.intelligence.remediation'), 'permission' => 'remediation.read'],
            ],
        ],
        'remediation' => [
            'stage' => 'Act',
            'message' => 'Remediation is where plans are validated, executed, and monitored until they succeed or require rollback.',
            'next' => [
                ['label' => 'Review Action History', 'route' => route('admin.intelligence.actions'), 'permission' => 'remediation.read'],
                ['label' => 'Adjust Autonomy', 'route' => route('admin.intelligence.autonomy'), 'permission' => 'autonomy.manage'],
            ],
        ],
        'actions' => [
            'stage' => 'Review',
            'message' => 'Action history shows what the response actions did: which ran, which failed and which were rolled back.',
            'next' => [
                ['label' => 'Open Remediation', 'route' => route('admin.intelligence.remediation'), 'permission' => 'remediation.read'],
                ['label' => 'Adjust Autonomy', 'route' => route('admin.intelligence.autonomy'), 'permission' => 'autonomy.manage'],
            ],
        ],
        'autonomy' => [
            'stage' => 'Control',
            'message' => 'Autonomy defines how much the platform can do automatically and where human approval must still apply.',
            'next' => [
                ['label' => 'Open Remediation', 'route' => route('admin.intelligence.remediation'), 'permission' => 'remediation.read'],
                ['label' => 'Ask Assistant', 'route' => route('admin.intelligence.assistant'), 'permission' => 'assistant.use'],
            ],
        ],
    ];

    $currentGuide = $pageGuides[$currentKey] ?? null;
    $nextActions = collect($currentGuide['next'] ?? [])
        ->filter(fn (array $action) => $can($action['permission'] ?? null))
        ->values();
@endphp

{{-- Modern view: the Cortex dial replaces the workflow card below (partials/modern-desk/intelligence-shell); the card stays for the classic view. --}}
@include('partials.modern-desk.intelligence-shell')

@if ($currentGuide)
<div data-ei-classic>
    <x-ui.card title="Endpoint Intelligence Workflow" description="Use the sidebar for navigation. Use this panel for guidance." icon="map" class="ei-smart-nav">
        <x-slot:actions>
            <span class="ds-chip" data-tone="info"><x-icon name="flag" :size="14" /><span>Current stage: {{ $currentGuide['stage'] }}</span></span>
        </x-slot:actions>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <p class="ds-section__text" style="margin-top:0">What this page is for</p>
                <p class="text-sm">{{ $currentGuide['message'] }}</p>
            </div>
            @if ($nextActions->isNotEmpty())
                <div class="flex flex-wrap gap-2">
                    @foreach ($nextActions as $action)
                        <x-ui.button variant="secondary" size="sm" :href="$action['route']">{{ $action['label'] }}</x-ui.button>
                    @endforeach
                </div>
            @endif
        </div>
    </x-ui.card>
</div>
@endif

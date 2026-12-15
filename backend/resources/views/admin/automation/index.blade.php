<x-admin-layout title="Automation" heading="Automation">
    @php
        $L = \App\Support\AutomationLabels::class;
        $publishedCount = $workflows->where('status', 'published')->count();
        $waitingCount = $waiting->count();
    @endphp
    <x-ui.page-header title="Automation" description="Workflows with approvals" help="Workflows run on a schedule, on a DMS event or by hand. Anything that changes protection, power or software waits for a person's approval, and every step is recorded." icon="bot">
        @if ($can['edit'])<x-ui.button variant="primary" icon="plus" :href="route('admin.automation.workflows.create')">New workflow</x-ui.button>@endif
    </x-ui.page-header>

    @if (session('status'))<x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert tone="danger">@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif

    <x-ui.hero :tone="$waitingCount > 0 ? 'warning' : 'accent'" icon="bot" title="Workflows with approvals" text="Workflows run on a schedule, on a DMS event or by hand. Anything that changes protection, power or software waits for a person's approval, and every step is recorded.">
        <div class="flex flex-wrap items-center gap-2">
            @if ($waitingCount > 0)
                <x-ui.badge tone="warning" label="Runs are waiting for an approval" />
            @else
                <x-ui.badge tone="success" label="No run is waiting for an approval" />
            @endif
        </div>
        <div class="mt-3 text-sm" data-ai-mode>
            <p><span class="font-semibold">AI:</span> {{ $ai['label'] }}
                @if ($ai['mode'] === 'rule_based')<span style="color:var(--ds-muted)">- everything works without an AI model. Connect one under Settings, Integrations if you want summaries and drafts.</span>@endif</p>
        </div>
    </x-ui.hero>

    <section class="ds-stats">
        <x-ui.stat label="Workflows" :value="$workflows->count()" icon="bot" />
        <x-ui.stat label="Published" :value="$publishedCount" icon="circle-check" tone="success" />
        <x-ui.stat label="Waiting for an approval" :value="$waitingCount" icon="user-check" :tone="$waitingCount > 0 ? 'warning' : null" />
        <x-ui.stat label="Recent runs" :value="$runs->count()" icon="history" />
    </section>

    @if ($waiting->isNotEmpty())
        <x-ui.card title="Waiting for an approval" icon="user-check" data-waiting-approvals>
            <ul class="space-y-2 text-sm">
                @foreach ($waiting as $run)
                    <li class="flex flex-wrap items-center justify-between gap-2">
                        <span><a class="font-medium underline" href="{{ route('admin.automation.runs.show', $run->id) }}">@if (! empty($run->definition['name']))<span translate="no">{{ $run->definition['name'] }}</span>@else<span>Workflow</span>@endif</a> <span style="color:var(--ds-muted)"><span>started</span> <span translate="no">{{ $run->created_at->diffForHumans() }}</span></span></span>
                        <x-ui.badge tone="warning" icon="clock" label="Waiting for approval" />
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif

    <x-ui.card title="Workflows" icon="bot" data-workflows>
        @if ($workflows->isEmpty())
            <x-ui.empty title="No workflows yet. Start from a template below." text="A workflow is a list of steps that runs on a schedule, on an event or by hand." icon="bot">
                @if ($can['edit'])<x-ui.button variant="primary" icon="plus" :href="route('admin.automation.workflows.create')">New workflow</x-ui.button>@endif
            </x-ui.empty>
        @else
            @foreach ($workflows as $workflow)
                <div class="flex flex-wrap items-center justify-between gap-2 border-t py-2 first:border-t-0" style="border-color:var(--ds-border)" data-workflow-row>
                    <div class="min-w-0">
                        <a class="font-medium underline" href="{{ route('admin.automation.workflows.show', $workflow->id) }}" translate="no">{{ $workflow->name }}</a>
                        <p class="text-xs" style="color:var(--ds-muted)"><span>{{ $L::trigger($workflow->trigger_type) }}</span>@if ($workflow->trigger_event): <span>{{ $L::event($workflow->trigger_event) }}</span>@endif, <span>version</span> <span translate="no">{{ $workflow->version }}</span>@if ($workflow->origin === 'ai'), <span>drafted by AI</span>@endif @if ($workflow->pre_approved), <span>pre-approved</span>@endif</p>
                    </div>
                    <x-intelligence.level :value="$workflow->status" :label="$L::status($workflow->status)" />
                </div>
            @endforeach
        @endif
    </x-ui.card>

    @if ($can['edit'])
        <x-ui.card title="Templates" icon="layers" data-templates>
            <div class="grid gap-3 md:grid-cols-3">
                @foreach ($templates as $key => $t)
                    <div class="ds-stat flex flex-col">
                        <p class="font-medium">{{ $t['name'] }}</p>
                        <p class="mt-1 flex-1 text-sm" style="color:var(--ds-text-2)">{{ $t['summary'] }}</p>
                        <div class="mt-3"><x-ui.button variant="secondary" size="sm" icon="plus" :href="route('admin.automation.workflows.create', ['template' => $key])">Use this template</x-ui.button></div>
                    </div>
                @endforeach
            </div>
        </x-ui.card>
    @endif

    <x-ui.card title="Recent runs" icon="history" data-recent-runs>
        @if ($runs->isEmpty())
            <x-ui.empty title="Nothing has run yet." text="Runs appear here as soon as a workflow starts." icon="history" />
        @else
            @foreach ($runs as $run)
                <div class="flex items-center justify-between gap-2 border-t py-2 first:border-t-0" style="border-color:var(--ds-border)">
                    <a class="underline" href="{{ route('admin.automation.runs.show', $run->id) }}">@if (! empty($run->definition['name']))<span translate="no">{{ $run->definition['name'] }}</span>@else<span>Workflow</span>@endif @if ($run->dry_run)(<span>dry run</span>)@endif</a>
                    <x-intelligence.level :value="$run->status" :label="$L::status($run->status)" />
                </div>
            @endforeach
        @endif
    </x-ui.card>
</x-admin-layout>

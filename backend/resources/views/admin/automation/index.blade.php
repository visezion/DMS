<x-admin-layout title="Automation" heading="Automation">
    @php
        $tone = ['published' => 'bg-green-100 text-green-800', 'draft' => 'bg-amber-100 text-amber-800', 'archived' => 'bg-slate-200 text-slate-700',
                 'succeeded' => 'bg-green-100 text-green-800', 'running' => 'bg-sky-100 text-sky-800', 'pending' => 'bg-sky-100 text-sky-800', 'waiting' => 'bg-sky-100 text-sky-800',
                 'awaiting_approval' => 'bg-amber-100 text-amber-800', 'failed' => 'bg-red-100 text-red-800', 'timed_out' => 'bg-red-100 text-red-800', 'cancelled' => 'bg-slate-200 text-slate-700', 'rejected' => 'bg-slate-200 text-slate-700'];
    @endphp
    <x-ui.page-header title="Automation" description="Workflows run on a schedule, on a DMS event or by hand. Anything that changes protection, power or software waits for a person's approval, and every step is recorded." icon="bot">
        @if ($can['edit'])<x-ui.button variant="primary" icon="plus" :href="route('admin.automation.workflows.create')">New workflow</x-ui.button>@endif
    </x-ui.page-header>

    @if (session('status'))<x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert tone="danger">@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif

    <nav class="mb-4 flex flex-wrap gap-2 text-sm" aria-label="Automation sections" data-automation-tabs>
        <a class="rounded-lg border border-slate-200 bg-white px-3 py-1.5" href="{{ route('admin.automation.index') }}">Workflows</a>
        <a class="rounded-lg border border-slate-200 bg-white px-3 py-1.5" href="{{ route('admin.automation.runs') }}">Runs</a>
        @if ($can['ai'])<a class="rounded-lg border border-slate-200 bg-white px-3 py-1.5" href="{{ route('admin.automation.ai') }}">AI helpers</a>@endif
        <a class="rounded-lg border border-slate-200 bg-white px-3 py-1.5" href="{{ route('admin.automation.legacy') }}">Endpoint intelligence and legacy tools</a>
    </nav>

    <div class="mb-4 rounded-2xl border border-slate-200 bg-white p-4" data-ai-mode>
        <p class="text-sm"><span class="font-semibold">AI:</span> {{ $ai['label'] }}
            @if ($ai['mode'] === 'rule_based')<span class="text-slate-500">- everything works without an AI model. Connect one under Settings, Integrations if you want summaries and drafts.</span>@endif</p>
    </div>

    @if ($waiting->isNotEmpty())
        <div class="mb-4 rounded-2xl border border-amber-200 bg-amber-50 p-4" data-waiting-approvals>
            <h3 class="font-semibold">Waiting for an approval</h3>
            <ul class="mt-2 space-y-1 text-sm">
                @foreach ($waiting as $run)
                    <li><a class="underline" href="{{ route('admin.automation.runs.show', $run->id) }}">{{ $run->definition['name'] ?? 'Workflow' }}</a> <span class="text-slate-500">started {{ $run->created_at->diffForHumans() }}</span></li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="mb-4 rounded-2xl border border-slate-200 bg-white p-4" data-workflows>
        <h3 class="mb-3 font-semibold">Workflows</h3>
        @forelse ($workflows as $workflow)
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 py-2 first:border-t-0" data-workflow-row>
                <div>
                    <a class="font-medium underline" href="{{ route('admin.automation.workflows.show', $workflow->id) }}">{{ $workflow->name }}</a>
                    <p class="text-xs text-slate-500">{{ $workflow->trigger_type }}{{ $workflow->trigger_event ? ': '.$workflow->trigger_event : '' }}, version {{ $workflow->version }}@if ($workflow->origin === 'ai'), drafted by AI @endif @if ($workflow->pre_approved), pre-approved @endif</p>
                </div>
                <span class="rounded-full px-2 py-0.5 text-xs {{ $tone[$workflow->status] ?? '' }}">{{ $workflow->status }}</span>
            </div>
        @empty
            <p class="text-sm text-slate-600">No workflows yet. Start from a template below.</p>
        @endforelse
    </div>

    @if ($can['edit'])
        <div class="mb-4 rounded-2xl border border-slate-200 bg-white p-4" data-templates>
            <h3 class="mb-3 font-semibold">Templates</h3>
            <div class="grid gap-3 md:grid-cols-3">
                @foreach ($templates as $key => $t)
                    <div class="rounded-xl border border-slate-200 p-3">
                        <p class="font-medium">{{ $t['name'] }}</p>
                        <p class="mt-1 text-sm text-slate-600">{{ $t['summary'] }}</p>
                        <a class="mt-2 inline-block text-sm underline" href="{{ route('admin.automation.workflows.create', ['template' => $key]) }}">Use this template</a>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <div class="rounded-2xl border border-slate-200 bg-white p-4" data-recent-runs>
        <h3 class="mb-3 font-semibold">Recent runs</h3>
        @forelse ($runs as $run)
            <div class="flex items-center justify-between gap-2 border-t border-slate-100 py-2 first:border-t-0">
                <a class="underline" href="{{ route('admin.automation.runs.show', $run->id) }}">{{ $run->definition['name'] ?? 'Workflow' }}@if ($run->dry_run) (dry run)@endif</a>
                <span class="rounded-full px-2 py-0.5 text-xs {{ $tone[$run->status] ?? '' }}">{{ str_replace('_', ' ', $run->status) }}</span>
            </div>
        @empty
            <p class="text-sm text-slate-600">Nothing has run yet.</p>
        @endforelse
    </div>
</x-admin-layout>

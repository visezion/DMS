<x-admin-layout title="Automation runs" heading="Automation runs">
    <x-ui.page-header title="Runs" description="Every workflow run" help="Every run of every workflow, newest first. Dry runs are marked and never change anything." icon="history">
        <x-ui.button variant="secondary" :href="route('admin.automation.index')">Back to workflows</x-ui.button>
    </x-ui.page-header>
    <div class="rounded-2xl border border-slate-200 bg-white p-4" data-runs>
        @forelse ($runs as $run)
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 py-2 first:border-t-0" data-run-row>
                <div>
                    <a class="font-medium underline" href="{{ route('admin.automation.runs.show', $run->id) }}">@if ($run->workflow?->name ?? ($run->definition['name'] ?? null))<span translate="no">{{ $run->workflow->name ?? $run->definition['name'] }}</span>@else<span>Workflow</span>@endif</a>
                    <p class="text-xs text-slate-600"><span translate="no">{{ $run->created_at->isoFormat('lll') }}</span>, <span>{{ \App\Support\AutomationLabels::trigger($run->trigger_type) }}</span>, <span translate="no">{{ $run->device_count }}</span> <span>device(s)</span>@if ($run->dry_run), <span>dry run</span>@endif</p>
                </div>
                <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs">{{ \App\Support\AutomationLabels::status($run->status) }}</span>
            </div>
        @empty
            <p class="text-sm text-slate-600">No runs yet.</p>
        @endforelse
    </div>
</x-admin-layout>

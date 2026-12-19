<x-admin-layout title="Automation runs" heading="Automation runs">
    @include('partials.modern-desk.automation-runs', ['part' => 'runs'])
    <div data-au-classic><x-ui.page-header title="Runs" description="Every workflow run" help="Every run of every workflow, newest first. Dry runs are marked and never change anything." icon="history">
        <x-ui.button variant="secondary" :href="route('admin.automation.index')">Back to workflows</x-ui.button>
    </x-ui.page-header></div>
    <x-ui.card icon="history" title="Runs" flush data-runs data-au-classic>
        @if ($runs->isEmpty())
            <x-ui.empty title="No runs yet." text="Runs appear here as soon as a workflow starts." icon="history">
                <x-ui.button variant="secondary" :href="route('admin.automation.index')">Back to workflows</x-ui.button>
            </x-ui.empty>
        @else
            <div class="ds-table-wrap">
                <table class="ds-table">
                    <thead>
                        <tr>
                            <th>Workflow</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($runs as $run)
                            <tr data-run-row>
                                <td>
                                    <a class="font-medium underline" href="{{ route('admin.automation.runs.show', $run->id) }}">@if ($run->workflow?->name ?? ($run->definition['name'] ?? null))<span translate="no">{{ $run->workflow->name ?? $run->definition['name'] }}</span>@else<span>Workflow</span>@endif</a>
                                    <p class="text-xs" style="color:var(--ds-muted)"><span translate="no">{{ $run->created_at->isoFormat('lll') }}</span>, <span>{{ \App\Support\AutomationLabels::trigger($run->trigger_type) }}</span>, <span translate="no">{{ $run->device_count }}</span> <span>device(s)</span>@if ($run->dry_run), <span>dry run</span>@endif</p>
                                </td>
                                <td><x-intelligence.level :value="$run->status" :label="\App\Support\AutomationLabels::status($run->status)" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.card>
</x-admin-layout>

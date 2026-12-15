<x-admin-layout title="Autonomous Action Catalog" heading="Endpoint Intelligence">
    @include('admin.endpoint-intelligence.autonomous.partials.subnav', [
        'title' => 'Action Catalog',
        'short' => 'Autonomous actions and safety',
        'help' => 'Review safety class, reversibility, target support, and execution strategy for autonomous actions.',
    ])

    <x-ui.card title="Action catalog" description="Safety class, approval mode, supported targets and execution strategy of every autonomous action." icon="boxes" flush>
        @if (count($catalog) === 0)
            <x-ui.empty title="No autonomous actions are available." text="The catalog lists every action the autonomous engine may propose." icon="boxes" />
        @else
        <div class="ds-table-wrap">
            <table class="ds-table">
                <thead>
                    <tr>
                        <th>Action</th>
                        <th>Safety</th>
                        <th>Approval</th>
                        <th>Targets</th>
                        <th>Execution</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($catalog as $entry)
                        @php $safetyWord = strtolower((string) $entry['safety_class']); @endphp
                        <tr class="align-top">
                            <td>
                                <p class="font-medium">{{ $entry['display_name'] }}</p>
                                <p class="mt-1 text-xs" title="Technical name"><span class="sr-only">Technical name</span><code class="font-mono text-xs" translate="no" data-technical-id>{{ $entry['key'] }}</code></p>
                                <p class="mt-2 text-xs" style="color:var(--ds-text-2)">{{ $entry['description'] }}</p>
                            </td>
                            <td><x-intelligence.level :value="in_array($safetyWord, ['safe', 'low'], true) ? 'low' : (in_array($safetyWord, ['high', 'dangerous', 'destructive'], true) ? 'high' : 'medium')" :label="\App\Support\EnumLabel::words($entry['safety_class'])" /></td>
                            <td>{{ \App\Support\EnumLabel::words($entry['recommended_approval_mode']) }}</td>
                            <td>@foreach(($entry['supported_target_types'] ?? []) as $targetType)<span>{{ $targetType }}</span>@if(! $loop->last), @endif @endforeach</td>
                            <td>{{ \App\Support\EnumLabel::words($entry['execution_strategy']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </x-ui.card>
</x-admin-layout>

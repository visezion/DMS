<x-admin-layout title="Autonomous Action Catalog" heading="Endpoint Intelligence">
    @include('admin.endpoint-intelligence.autonomous.partials.subnav', [
        'title' => 'Action Catalog',
        'short' => 'Autonomous actions and safety',
        'help' => 'Review safety class, reversibility, target support, and execution strategy for autonomous actions.',
    ])

    <section class="mt-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Action</th>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Safety</th>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Approval</th>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Targets</th>
                        <th class="px-4 py-3 text-left text-xs uppercase tracking-wide text-slate-500">Execution</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-200 bg-white">
                    @foreach($catalog as $entry)
                        <tr class="align-top">
                            <td class="px-4 py-3">
                                <p class="font-medium text-slate-900">{{ $entry['display_name'] }}</p>
                                <p class="mt-1 text-[11px] text-slate-400" title="Technical name"><span class="sr-only">Technical name</span><code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-500" translate="no" data-technical-id>{{ $entry['key'] }}</code></p>
                                <p class="mt-2 text-xs text-slate-600">{{ $entry['description'] }}</p>
                            </td>
                            <td class="px-4 py-3 text-slate-700">{{ \App\Support\EnumLabel::words($entry['safety_class']) }}</td>
                            <td class="px-4 py-3 text-slate-700">{{ \App\Support\EnumLabel::words($entry['recommended_approval_mode']) }}</td>
                            <td class="px-4 py-3 text-slate-700">@foreach(($entry['supported_target_types'] ?? []) as $targetType)<span>{{ $targetType }}</span>@if(! $loop->last), @endif @endforeach</td>
                            <td class="px-4 py-3 text-slate-700">{{ \App\Support\EnumLabel::words($entry['execution_strategy']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
</x-admin-layout>

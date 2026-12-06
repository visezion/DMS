{{-- Policy page: registry values another DMS policy sets differently (PolicyConflictDetector). --}}
@php $dmsConflicts = app(\App\Services\Policies\PolicyConflictDetector::class)->forPolicy($policy->id); @endphp
@if ($dmsConflicts !== [])
    <x-ui.alert :tone="collect($dmsConflicts)->contains(fn ($c) => $c['overlap'] > 0) ? 'warning' : 'info'" data-policy-dms-conflicts>
        <p><strong>Another DMS policy sets the same registry value differently.</strong> On a PC that gets both, the one applied last wins; the drift check there reports the value as a conflict and does not change it back. Keep each setting in one policy, or make sure the two never reach the same PCs.</p>
        <ul class="mt-2 list-disc pl-5 text-sm">
            @foreach ($dmsConflicts as $c)
                <li data-dms-conflict="{{ $c['overlap'] > 0 ? 'overlap' : 'no_overlap' }}"><code>{{ $c['path'] }}\{{ $c['name'] }}</code>: this policy <span translate="no">{{ $c['value'] }}</span>, <a class="underline" href="{{ route('admin.policies.show', $c['other_policy_id']) }}" translate="no">{{ $c['other_policy_name'] }}</a> <span translate="no">{{ $c['other_value'] }}</span>
                    @if ($c['overlap'] > 0)<x-ui.badge tone="danger">On {{ $c['overlap'] }} PC(s) that get both</x-ui.badge>@else<x-ui.badge tone="neutral">Not on the same PCs today</x-ui.badge>@endif</li>
            @endforeach
        </ul>
    </x-ui.alert>
@endif

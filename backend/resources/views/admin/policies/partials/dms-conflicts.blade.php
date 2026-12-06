{{-- Policy page: registry values another DMS policy sets differently (PolicyConflictDetector). --}}
@php $dmsConflicts = app(\App\Services\Policies\PolicyConflictDetector::class)->forPolicy($policy->id); @endphp
@if ($dmsConflicts !== [])
    <x-ui.alert :tone="collect($dmsConflicts)->contains(fn ($c) => $c['overlap'] > 0 && $c['winner'] === 'none') ? 'warning' : 'info'" data-policy-dms-conflicts>
        <p><strong>Another DMS policy sets the same registry value differently.</strong> On a PC that gets both, the policy with the higher priority wins and the other leaves that value alone. With equal priorities the one applied last wins, and the drift check there reports the value as a conflict and does not change it back. Give one policy a higher priority, keep each setting in one policy, or make sure the two never reach the same PCs.</p>
        <ul class="mt-2 list-disc pl-5 text-sm">
            @foreach ($dmsConflicts as $c)
                <li data-dms-conflict="{{ $c['overlap'] > 0 ? 'overlap' : 'no_overlap' }}"><code>{{ $c['path'] }}\{{ $c['name'] }}</code>: this policy <span translate="no">{{ $c['value'] }}</span>, <a class="underline" href="{{ route('admin.policies.show', $c['other_policy_id']) }}" translate="no">{{ $c['other_policy_name'] }}</a> <span translate="no">{{ $c['other_value'] }}</span>
                    @if ($c['overlap'] > 0)<x-ui.badge :tone="$c['winner'] === 'none' ? 'danger' : 'warning'">On {{ $c['overlap'] }} PC(s) that get both</x-ui.badge>@else<x-ui.badge tone="neutral">Not on the same PCs today</x-ui.badge>@endif
                    @if ($c['winner'] === 'this')<x-ui.badge tone="success" data-dms-conflict-winner="this">This policy wins (priority {{ $c['priority'] }} over {{ $c['other_priority'] }})</x-ui.badge>
                    @elseif ($c['winner'] === 'other')<x-ui.badge tone="neutral" data-dms-conflict-winner="other">The other policy wins (priority {{ $c['other_priority'] }} over {{ $c['priority'] }})</x-ui.badge>
                    @else<x-ui.badge tone="danger" data-dms-conflict-winner="none">Same priority ({{ $c['priority'] }}): no winner</x-ui.badge>
                    @endif</li>
            @endforeach
        </ul>
    </x-ui.alert>
@endif

{{-- Policy page: registry values this DMS policy shares with a GPO. Shown only while the Group Policy module exists. --}}
@if (app(\App\Services\GroupPolicy\GroupPolicyAvailability::class)->enabled() && auth()->user()?->hasPermission('gpo.view'))
    @php $gpoConflicts = array_values(array_filter(app(\App\Services\GroupPolicy\GpoConflictDetector::class)->forPolicy($policy->id), fn ($c) => $c['kind'] !== 'same_value')); @endphp
    @if ($gpoConflicts !== [])
        <x-ui.alert tone="warning" data-policy-gpo-conflicts>
            <p><strong>A Group Policy object sets the same registry value.</strong> Windows applies Group Policy again about every 90 minutes and at every start, so the two keep overwriting each other. Keep each setting in one place.</p>
            <ul class="mt-2 list-disc pl-5 text-sm">
                @foreach ($gpoConflicts as $c)
                    <li><code>{{ $c['dms_path'] }}\{{ $c['name'] }}</code>: DMS {{ $c['dms_value'] }}, GPO {{ $c['gpo_value'] }}@if ($c['kind'] === 'hive_mismatch') (the GPO sets it under {{ \Illuminate\Support\Str::before($c['gpo_path'], '\\') }})@endif,
                        <a class="underline" href="{{ route('admin.gpo.show', trim($c['gpo_guid'], '{}')) }}">open the GPO</a> @include('admin.group-policy.partials.conflict-scope', ['c' => $c])</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @endif
@endif

@php
    $lockdownError = session('lockdown_error');
    $lockdownStatus = session('status');
@endphp
@if (is_array($lockdownError) && ! empty($lockdownError['message']))
    <x-ui.alert tone="danger" data-lockdown-error data-error-code="{{ $lockdownError['code'] ?? '' }}">
        <p class="font-semibold">{{ $lockdownError['message'] }}</p>
        @if (! empty($lockdownError['devices']))
            <ul class="mt-2 list-disc space-y-0.5 pl-5 text-xs">
                @foreach ($lockdownError['devices'] as $row)
                    @if (empty($row['ready']))
                        <li><span class="font-medium">{{ $row['hostname'] ?? 'PC' }}</span>: {{ $row['reason'] ?? 'not ready' }}@if (isset($row['audit_hours'])) ({{ $row['audit_hours'] }} of {{ $row['required_hours'] }} hours)@endif</li>
                    @endif
                @endforeach
            </ul>
        @endif
    </x-ui.alert>
@endif
@if (is_string($lockdownStatus) && $lockdownStatus !== '')
    <x-ui.alert tone="success" data-lockdown-status>{{ $lockdownStatus }}</x-ui.alert>
@endif
@if ($errors->any())
    <x-ui.alert tone="danger">
        <div>@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</div>
    </x-ui.alert>
@endif

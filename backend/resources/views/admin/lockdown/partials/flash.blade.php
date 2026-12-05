@php
    $lockdownError = session('lockdown_error');
    $lockdownStatus = session('status');
@endphp
@if (is_array($lockdownError) && ! empty($lockdownError['message']))
    <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert" data-lockdown-error data-error-code="{{ $lockdownError['code'] ?? '' }}">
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
    </section>
@endif
@if (is_string($lockdownStatus) && $lockdownStatus !== '')
    <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-lockdown-status>{{ $lockdownStatus }}</section>
@endif
@if ($errors->any())
    <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">
        @foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach
    </section>
@endif

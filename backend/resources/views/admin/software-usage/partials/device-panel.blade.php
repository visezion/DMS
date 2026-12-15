@php
    $canViewUsage = auth()->user()?->hasPermission('software_usage.view') === true;
    $usage = $canViewUsage ? app(\App\Services\SoftwareUsage\SoftwareUsageReport::class)->forDevice($device, 30, 10) : null;
@endphp
@if ($canViewUsage)
<div class="device-detail-panel rounded-2xl bg-white border border-slate-200 p-4 win-panel" data-device-software-usage>
    <h4 class="font-semibold mb-3 flex items-center gap-2 win-section-title"><x-icon name="activity" :size="16" /> Programs used here (last 30 days)</h4>
    @if ($usage === [])
        <p class="text-sm text-slate-500">No program usage reported. The agent reports it from version 1.14.0.</p>
    @else
        <table class="min-w-full text-xs">
            <thead><tr class="text-left uppercase text-slate-500"><th class="py-1 pr-2">Program</th><th class="py-1 pr-2">Hours</th><th class="py-1 pr-2">Last used</th></tr></thead>
            <tbody>
            @foreach ($usage as $row)
                <tr class="border-t border-slate-100"><td class="py-1 pr-2" translate="no">{{ $row->product ?: $row->exe }}</td><td class="py-1 pr-2" translate="no">{{ number_format(((int) $row->minutes) / 60, 1) }}</td><td class="py-1 pr-2" translate="no">{{ substr((string) $row->last_day, 0, 10) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif
    <p class="mt-2 text-xs"><a class="underline" href="{{ route('admin.software-usage.index') }}">Open Software usage</a></p>
</div>
@endif

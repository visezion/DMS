@php
    $reasonLabels = ['security' => 'not allowed for this computer or user', 'wmi_filter' => 'WMI filter did not match', 'disabled_gpo' => 'this part of the GPO is off', 'disabled_link' => 'link turned off', 'inaccessible' => 'could not be read', 'empty' => 'no settings for this part'];
    $skipLabels = ['not_requested' => 'not requested', 'no_domain_user' => 'no domain user was signed in', 'rsop_unavailable' => 'Windows had no Group Policy data for the signed-in user yet', 'failed' => 'could not be collected'];
    $scopes = $report ? array_filter(['Computer' => $report->computer, 'User'.($report->user_account ? ' ('.$report->user_account.')' : '') => $report->user]) : [];
@endphp
<div class="space-y-3" data-gpo-device-report>
    @if ($pending)<x-ui.alert tone="info">A {{ $pending->job_type === 'gpo_refresh' ? 'refresh' : 'report' }} is on its way to this PC ({{ $pending->created_at->diffForHumans() }}).</x-ui.alert>@endif
    @if ($refusal)<x-ui.alert tone="warning" data-gpo-refusal>{{ $refusal }}</x-ui.alert>@endif
    @if ($report === null)
        <p class="text-sm text-slate-500">No Group Policy report from this PC yet.</p>
    @else
        <div class="grid gap-3 md:grid-cols-4">
            <x-ui.stat label="Report from" :value="$report->collected_at?->diffForHumans() ?? '-'" />
            <x-ui.stat label="Last Group Policy refresh" :value="$report->last_refresh_at?->format('Y-m-d H:i') ?? '-'" />
            <x-ui.stat label="Applied GPOs (computer)" :value="count($report->computer['applied'] ?? [])" />
            <x-ui.stat label="Errors" :value="$report->error_count" :tone="$report->error_count > 0 ? 'danger' : null" />
        </div>
        @if ($container)<p class="text-xs text-slate-500">Computer account in <code>{{ $container }}</code>.</p>@endif
        @if (is_array($report->protection) && $report->protection !== [])<x-ui.alert tone="info">This PC is frozen: settings Group Policy changes on disk are undone at restart, but Windows applies Group Policy again at every start, so linked GPOs still apply.</x-ui.alert>@endif
        @if ($report->user === null && $report->user_skipped_reason)<p class="text-xs text-slate-500">User part: {{ $skipLabels[$report->user_skipped_reason] ?? $report->user_skipped_reason }}.</p>@endif
        @foreach ($scopes as $label => $scope)
            <div>
                <p class="ds-section-title">{{ $label }}</p>
                <ul class="ds-list">
                    @forelse ($scope['applied'] ?? [] as $g)
                        <li data-gpo-applied="{{ $g['guid'] }}"><x-ui.badge tone="success" label="Applied" /> @if ($g['guid'])<a class="underline" href="{{ route('admin.gpo.show', trim($g['guid'], '{}')) }}">{{ $g['name'] }}</a>@else{{ $g['name'] }}@endif @if (! empty($g['enforced']))<x-ui.badge tone="info" label="Enforced" />@endif @if ($full ?? false)<span class="text-xs text-slate-500">{{ $g['link_som'] }}</span>@endif</li>
                    @empty
                        <li class="text-slate-500">No GPO applied.</li>
                    @endforelse
                    @foreach ($scope['denied'] ?? [] as $g)
                        <li data-gpo-denied="{{ $g['guid'] }}"><x-ui.badge tone="warning" label="Not applied" /> {{ $g['name'] }} <span class="text-xs">({{ $reasonLabels[$g['reason']] ?? $g['reason'] }})</span></li>
                    @endforeach
                </ul>
                @if (($full ?? false) && ! empty($scope['errors']))<ul class="mt-1 text-xs text-red-700">@foreach ($scope['errors'] as $e)<li>{{ $e }}</li>@endforeach</ul>@endif
            </div>
        @endforeach
        @if (($full ?? false) && is_array($report->refresh))<p class="text-xs text-slate-500">Last refresh from DMS: exit code {{ $report->refresh['exit_code'] ?? '-' }}@if (! empty($report->refresh['timed_out'])), timed out @endif.</p>@endif
    @endif
    @if ($canManage && $refusal === null)
        <div class="flex flex-wrap gap-2">
            <form method="POST" action="{{ route('admin.gpo.devices.report', $device->id) }}">@csrf<x-ui.button type="submit" size="sm" icon="download">Collect report</x-ui.button></form>
            <form method="POST" action="{{ route('admin.gpo.devices.refresh', $device->id) }}">@csrf<x-ui.button type="submit" size="sm" icon="refresh-cw">Refresh Group Policy now</x-ui.button></form>
        </div>
    @endif
</div>

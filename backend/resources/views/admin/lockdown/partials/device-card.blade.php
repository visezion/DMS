{{-- Lockdown section of the device page. Self-contained: shown only to people who may view application control. --}}
@php
    $lockdownUser = auth()->user();
    $lockdownSummary = ($lockdownUser && $lockdownUser->hasPermission('app_control.view') && isset($device))
        ? app(\App\Services\Lockdown\LockdownFleetView::class)->deviceSummary($device)
        : null;
@endphp
@if ($lockdownSummary && ($lockdownSummary['report'] || $lockdownSummary['policy']))
    @php $lkRow = $lockdownSummary['row']; @endphp
    <div class="device-detail-subpanel mt-4 rounded-xl border border-slate-200 bg-white p-3" id="lockdown-card" data-lockdown-card>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-sm font-semibold text-slate-800">Lockdown (application control)</p>
            <a class="text-xs underline" href="{{ route('admin.lockdown.devices.show', ['deviceId' => $device->id]) }}">Open details</a>
        </div>
        @php
            $lkText = \App\Services\Lockdown\LockdownText::mode($lkRow['mode'])
                .($lkRow['mode'] === 'audit' ? ': '.($lkRow['audit_hours'] ?? 0).' of '.$lkRow['required_hours'].' hours' : '')
                .'. '.$lkRow['would_block'].' would be blocked'
                .($lkRow['dms_would_block'] > 0 ? ', DMS affected' : '').'.';
        @endphp
        <p class="mt-1 text-sm text-slate-700">{{ $lkText }}</p>
    </div>
@endif

@php
    $pwUser = auth()->user();
    $pwCanView = $pwUser?->hasPermission('power.view');
    $pwCanManage = $pwUser?->hasPermission('power.manage');
    if ($pwCanView) {
        $pwRow = \App\Models\Power\PowerReadiness::query()->where('device_id', $device->id)->first();
        $pwWol = \App\Services\Power\PowerReadinessView::wol($pwRow, $device);
        $pwNic = \App\Services\Power\PowerReadinessView::nic($pwRow);
        $pwFast = \App\Services\Power\PowerReadinessView::fastStartup($pwRow);
        $pwBios = \App\Services\Power\PowerReadinessView::bios($pwRow);
    }
@endphp
@if ($pwCanView)
<div id="wake-readiness" class="device-detail-panel rounded-2xl bg-white border border-slate-200 p-4 win-panel" data-device-wake-readiness>
    <h4 class="mb-2 font-semibold flex items-center gap-2 win-section-title"><x-icon name="power" :size="16" /> Wake-up readiness</h4>
    <p class="text-xs text-slate-600">Can DMS wake this PC with Wake-on-LAN? The PC reports what Windows and the BIOS allow. Verified appears only after the PC really woke up by itself.</p>
    <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
        <div><dt class="text-xs font-medium text-slate-500">Wake-on-LAN</dt><dd><x-ui.badge :tone="$pwWol[1]" :label="$pwWol[0]" /></dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Network card</dt><dd><x-ui.badge :tone="$pwNic[1]" :label="$pwNic[0]" /></dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Fast Startup</dt><dd><x-ui.badge :tone="$pwFast[1]" :label="$pwFast[0]" /></dd></div>
        <div><dt class="text-xs font-medium text-slate-500">BIOS</dt><dd><x-ui.badge :tone="$pwBios[1]" :label="$pwBios[0]" /></dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Last checked</dt><dd translate="no">{{ $pwRow?->checked_at?->toDateTimeString() ?? '-' }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Last verified wake</dt><dd translate="no">{{ $pwRow?->verified_wake_at?->toDateTimeString() ?? '-' }}</dd></div>
    </dl>
    @if ($pwRow && ! empty($pwRow->report['bios']['message']))
        <p class="mt-2 text-xs text-slate-600" translate="no">{{ $pwRow->report['bios']['message'] }}</p>
    @endif
    @if ($pwRow && ! empty($pwRow->report['errors']))
        <ul class="mt-2 list-disc pl-5 text-xs text-rose-800">@foreach ($pwRow->report['errors'] as $err)<li translate="no">{{ $err }}</li>@endforeach</ul>
    @endif
    @if ($pwCanManage)
        <form method="post" class="mt-3 space-y-3" data-wake-readiness-form>@csrf
            <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="bios" value="1"> <span>Also switch on Wake-on-LAN in the BIOS (Dell, HP and Lenovo business PCs)</span></label>
            <div class="flex flex-wrap items-end gap-3">
                <button class="ds-btn ds-btn--sm" type="submit" formaction="{{ route('admin.power.device-readiness', ['deviceId' => $device->id, 'mode' => 'check']) }}" formnovalidate>Check</button>
                <x-ui.confirm-password />
                <button class="ds-btn ds-btn--sm" type="submit" formaction="{{ route('admin.power.device-readiness', ['deviceId' => $device->id, 'mode' => 'apply']) }}">Prepare</button>
                <button class="ds-btn ds-btn--sm" type="submit" formaction="{{ route('admin.power.device-readiness', ['deviceId' => $device->id, 'mode' => 'undo']) }}">Undo</button>
            </div>
        </form>
        <form method="post" action="{{ route('admin.power.relay', ['deviceId' => $device->id]) }}" class="mt-3 flex flex-wrap items-center gap-3 text-sm" data-wake-relay-form>@csrf
            <label class="flex items-center gap-2"><input type="checkbox" name="wake_relay" value="1" @checked($device->wake_relay)> <span>Wake relay for its network</span></label>
            <button class="ds-btn ds-btn--sm" type="submit">Save</button>
        </form>
        <p class="mt-1 text-xs text-slate-500">A PC marked as wake relay is the one power schedules keep on to send the wake-up signal to the other PCs of its network.</p>
    @endif
</div>
@endif

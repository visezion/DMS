{{-- Device page card. Shown only while the Group Policy module exists and the viewer may see it. --}}
@php
    $gpoAvailability = app(\App\Services\GroupPolicy\GroupPolicyAvailability::class);
    $gpoUser = auth()->user();
@endphp
@if ($gpoAvailability->enabled() && $gpoUser?->hasPermission('gpo.view'))
    @php
        $gpoReport = \App\Models\GroupPolicy\GpoDeviceReport::query()->where('device_id', $device->id)->first();
        $gpoRefusal = app(\App\Services\GroupPolicy\GpoJobs::class)->refusal($device);
        $gpoPending = \App\Models\DmsJob::query()->where('target_id', $device->id)->whereIn('job_type', ['gpo_refresh', 'gpo_report'])->whereIn('status', ['queued', 'running'])->latest()->first();
    @endphp
    <x-ui.card title="Group Policy" icon="scroll-text" description="What this PC applied from the Samba AD Group Policy." data-gpo-device-card>
        <x-slot:actions><x-ui.button size="sm" variant="ghost" :href="route('admin.gpo.device', $device->id)">Full report</x-ui.button></x-slot:actions>
        @include('admin.group-policy.partials.device-report', ['device' => $device, 'report' => $gpoReport, 'container' => null, 'refusal' => $gpoRefusal, 'pending' => $gpoPending, 'canManage' => $gpoUser->hasPermission('gpo.manage'), 'full' => false])
    </x-ui.card>
@endif

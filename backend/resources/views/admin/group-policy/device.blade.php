<x-admin-layout :title="'Group Policy on '.$device->hostname" heading="Group Policy">
    <div class="space-y-5" data-gpo-device="{{ $device->id }}">
        @include('admin.group-policy.partials.subnav', ['title' => 'Group Policy on '.$device->hostname, 'description' => 'What this PC applied', 'icon' => 'monitor'])
        @include('partials.modern-desk.gpo-device', ['device' => $device, 'report' => $report, 'container' => $container, 'refusal' => $refusal, 'pending' => $pending, 'canManage' => $canManage])
        <div class="space-y-5" data-gl-classic>
        @include('admin.group-policy.partials.device-report', ['device' => $device, 'report' => $report, 'container' => $container, 'refusal' => $refusal, 'pending' => $pending, 'canManage' => $canManage, 'full' => true])
        <p class="text-sm"><a class="underline" href="{{ route('admin.devices.show', $device->id) }}">Open the device page</a></p>
        </div>
    </div>
</x-admin-layout>

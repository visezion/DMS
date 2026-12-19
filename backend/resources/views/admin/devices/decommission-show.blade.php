<x-admin-layout title="Removal from DMS" heading="Devices">
    @php
        $labels = [
            'remove_protection' => 'Remove DMS protection',
            'revoke_admin_rights' => 'Remove temporary administrator rights',
            'remove_software' => 'Uninstall the apps DMS installed',
            'remove_settings' => 'Remove DMS settings',
            'final_password' => 'Set a new local administrator password',
            'leave_domain' => 'Leave the domain',
            'remove_agent' => 'Remove the DMS agent',
            'server_cleanup' => 'Clean up on the server',
        ];
        $badge = [
            'pending' => ['bg-slate-100 text-slate-700', 'Waiting'],
            'running' => ['bg-sky-100 text-sky-800', 'In progress'],
            'done' => ['bg-green-100 text-green-800', 'Done'],
            'skipped' => ['bg-slate-100 text-slate-600', 'Skipped'],
            'failed' => ['bg-red-100 text-red-800', 'Failed'],
        ];
        $runBadge = [
            'running' => ['border-sky-200 bg-sky-50 text-sky-900', 'In progress: each step waits until the PC confirms it. This page refreshes by itself.'],
            'failed' => ['border-red-300 bg-red-50 text-red-900', 'Stopped: a step failed. Retry it, skip it, or cancel the run.'],
            'completed' => ['border-green-300 bg-green-50 text-green-900', 'Done: the PC was removed from DMS and the domain.'],
            'cancelled' => ['border-slate-300 bg-slate-50 text-slate-800', 'Canceled. What the PC already removed stays removed.'],
        ];
    @endphp
    <x-ui.page-header title="Removal from DMS and the domain" description="Progress of each step" icon="monitor" eyebrow="Devices">
        <a href="{{ route('admin.devices.show', $device->id) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 hover:border-slate-400">Back to the device</a>
    </x-ui.page-header>
    {{-- Modern view only: the timeline of the steps. The classic header, name block and plain list below are hidden there. --}}
    @include('partials.modern-desk.device-decommission', ['dcMode' => 'show'])
    <div class="mb-4" data-dc-classic>
        <p class="text-lg font-semibold text-slate-800" translate="no">{{ $run->hostname }}</p>
        <p class="text-sm text-slate-600"><span>Started:</span> {{ $run->created_at?->format('Y-m-d H:i') }} · <span>Reason:</span> <span translate="no">{{ $run->reason }}</span></p>
    </div>

    @if (session('status'))<p data-decommission-flash class="mb-3 rounded border border-green-300 bg-green-50 px-3 py-2 text-sm text-green-800">{{ session('status') }}</p>@endif
    @error('decommission')<p data-decommission-flash class="mb-3 rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">{{ $message }}</p>@enderror

    <section class="mb-4 rounded-2xl border p-4 text-sm {{ $runBadge[$run->status][0] ?? '' }}" data-decommission-status="{{ $run->status }}">
        <p class="font-semibold">{{ $runBadge[$run->status][1] ?? $run->status }}</p>
        @if ($run->status === 'completed' && $laps)
            <p class="mt-1"><span>Sign in to the PC with this local administrator:</span> <span class="font-mono" translate="no">{{ $laps->account_name }}</span></p>
            <p class="mt-1"><a class="font-semibold underline" href="{{ route('admin.directory.laps.show', $laps->id) }}">Show its password</a> <span>(needs your password and a reason)</span></p>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4" data-dc-wrap>
        <ol class="space-y-3 text-sm" data-dc-classic>
            @foreach ($run->steps as $i => $step)
                @php [$cls, $text] = $badge[$step['status']] ?? ['bg-slate-100', $step['status']]; @endphp
                <li class="flex flex-wrap items-start gap-3 border-b border-slate-100 pb-3 last:border-0" data-step="{{ $step['key'] }}" data-step-status="{{ $step['status'] }}">
                    <span class="mt-0.5 inline-flex h-6 w-6 items-center justify-center rounded-full bg-slate-100 text-xs font-semibold text-slate-700">{{ $i + 1 }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-slate-900"><span>{{ $labels[$step['key']] ?? $step['key'] }}</span> <span class="ml-2 rounded-full px-2 py-0.5 text-xs {{ $cls }}">{{ $text }}</span></p>
                        @if (! empty($step['message']))
                            {{-- One line per fact: each line is translated on its own. --}}
                            <p class="mt-1 text-xs text-slate-600">@foreach (explode("\n", (string) $step['message']) as $line)<span class="block">{{ $line }}</span>@endforeach</p>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>

        @if ($run->isActive())
            <div class="mt-4 flex flex-wrap items-center gap-2" data-decommission-actions>
                @if ($run->status === 'failed')
                    <form method="POST" action="{{ route('admin.devices.decommission.act', [$device->id, $run->id, 'retry']) }}">@csrf<button class="rounded-lg bg-skyline px-3 py-2 text-xs font-medium text-white" data-decommission-retry>Retry this step</button></form>
                    <form method="POST" action="{{ route('admin.devices.decommission.act', [$device->id, $run->id, 'skip']) }}" onsubmit="return confirm('Skip this step and go on with the next one? What this step should have removed may stay on the PC.')">@csrf<button class="rounded-lg border border-amber-400 bg-white px-3 py-2 text-xs font-medium text-amber-800" data-decommission-skip>Skip this step</button></form>
                @endif
                <form method="POST" action="{{ route('admin.devices.decommission.act', [$device->id, $run->id, 'cancel']) }}" onsubmit="return confirm('Cancel the removal? What the PC already removed stays removed.')">@csrf<button class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-700" data-decommission-cancel>Cancel the removal</button></form>
            </div>
        @endif
    </section>

    @if ($run->status === 'running')
        <script>setTimeout(function () { window.location.reload(); }, 15000);</script>
    @endif
</x-admin-layout>

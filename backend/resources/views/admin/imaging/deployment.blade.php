<x-admin-layout :title="'Deployment'" heading="Imaging">
    @php
        $timeline = [
            ['Requested', $deployment->created_at], ['Downloaded', $deployment->staged_at], ['Armed (restarting into WinPE)', $deployment->armed_at],
            ['Back and enrolled', $deployment->enrolled_at], ['Finished', $deployment->finished_at],
        ];
    @endphp
    <div class="space-y-5" data-img-page data-imaging-deployment-detail="{{ $deployment->id }}">
        @include('admin.imaging.partials.subnav', ['title' => $deployment->kind === 'capture' ? 'Capture of' : 'Re-image of', 'titleHost' => $deployment->device?->hostname ?? '—', 'description' => 'Progress and the WinPE report', 'icon' => 'hard-drive'])

        @include('admin.imaging.partials.modern-deployment')

        <div data-img-classic>
        <x-ui.card title="State" icon="activity">
            <div class="space-y-2 text-sm">
                <p>@include('admin.imaging.partials.status-badge', ['status' => $deployment->status]) {{ $deployment->kind === 'capture' ? 'Capture into a new version' : $deployment->version?->image?->name.' v'.$deployment->version?->version }}@if ($deployment->pilot) (pilot)@endif</p>
                @if ($deployment->error)<x-ui.alert tone="{{ $deployment->status === 'failed' || $deployment->status === 'stalled' ? 'danger' : 'info' }}">{{ $deployment->error }}</x-ui.alert>@endif
                <p>Computer name given back: <strong>{{ $deployment->computer_name }}</strong>. Domain join: {{ $deployment->domain_join ? 'offline, with the existing computer account' : 'none (not joined before)' }}.</p>
                <p class="text-slate-600">Reason: {{ $deployment->reason }}</p>
                <ol class="ds-timeline mt-2">
                    @foreach ($timeline as [$label, $at])
                        <x-ui.timeline-item :tone="$at ? 'success' : 'neutral'"><span class="font-medium">{{ $label }}</span> <span class="{{ $at ? '' : 'text-slate-400' }}" translate="no">{{ $at?->format('Y-m-d H:i:s') ?? '' }}</span>@if (! $at) <span class="text-slate-500">not yet</span>@endif</x-ui.timeline-item>
                    @endforeach
                </ol>
                @if ($canDeploy && in_array($deployment->status, \App\Models\Imaging\ImageDeployment::CANCELLABLE, true))
                    <form method="POST" action="{{ route('admin.imaging.deployments.cancel', $deployment) }}" onsubmit="return confirm('Cancel this deployment? An armed PC is told to withdraw the re-image before it restarts.')">@csrf<x-ui.button type="submit" variant="danger">Cancel</x-ui.button></form>
                @elseif ($canDeploy && in_array($deployment->status, \App\Models\Imaging\ImageDeployment::CLOSABLE, true))
                    <form method="POST" action="{{ route('admin.imaging.deployments.cancel', $deployment) }}" onsubmit="return confirm('Close this deployment without waiting for the PC? Do this after you checked the PC; it can then be re-imaged again.')" data-imaging-close>@csrf<x-ui.button type="submit">Close</x-ui.button></form>
                @endif
            </div>
        </x-ui.card>
        </div>

        @if (is_array($deployment->result))
            <x-ui.card title="WinPE report" icon="list-checks" :description="($deployment->result['ok'] ?? false ? 'Succeeded' : 'Failed').', attempt '.($deployment->result['attempt'] ?? 1).', runner '.($deployment->result['runner_version'] ?? '?').'. Full logs are on the PC in \\DMSRecovery\\logs.'" flush>
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-steps>
                    <thead><tr><th>Step</th><th>Result</th><th>Detail</th><th>At</th></tr></thead>
                    <tbody>
                    @foreach ($deployment->result['steps'] ?? [] as $s)
                        <tr><td>{{ $s['name'] }}</td><td>@if ($s['ok'])<x-ui.badge tone="success">ok</x-ui.badge>@else<x-ui.badge tone="danger">failed</x-ui.badge>@endif</td><td class="text-xs">{{ $s['detail'] }}</td><td class="text-xs whitespace-nowrap">{{ $s['at'] }}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            </x-ui.card>
        @endif
    </div>
</x-admin-layout>

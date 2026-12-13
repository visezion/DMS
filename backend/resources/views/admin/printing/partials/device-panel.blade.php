@php
    $canView = auth()->user()?->hasPermission('printing.view');
    $info = $canView ? app(\App\Services\Printing\PrintingOverview::class)->forDevice($device) : null;
    $canDeploy = auth()->user()?->hasPermission('printing.deploy');
    $syncLabels = ['idle' => 'Waiting', 'queued' => 'Sent to the PC', 'applied' => 'Done', 'partial' => 'Partly done', 'failed' => 'Failed', 'refused' => 'Refused', 'nothing' => 'Nothing to send'];
@endphp
@if ($info)
<div class="device-detail-panel rounded-2xl bg-white border border-slate-200 p-4 win-panel" data-device-printing>
    <h4 class="font-semibold mb-3 flex items-center gap-2 win-section-title"><x-icon name="printer" :size="16" /> Printers</h4>
    @if (! $info['enabled'])
        <p class="text-sm text-slate-500">Printing is turned off for this organization.</p>
    @else
        @if ($info['refusal'])
            <p class="mb-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-printing-refusal><span>{{ $info['refusal'] }}</span>@if ($info['agent_old']) <a class="underline" href="{{ route('admin.agent') }}">Update the agent</a>@endif</p>
        @endif
        <p class="text-xs text-slate-600" data-printing-sync>Sync status: <strong>{{ $syncLabels[$info['sync_status']] ?? 'Waiting' }}</strong>@if ($info['sync']?->last_result_at), last result {{ $info['sync']->last_result_at->diffForHumans() }}@endif</p>
        <div class="mt-2 space-y-2 max-h-80 overflow-auto">
            @forelse ($info['printers'] as $row)
                <div class="device-detail-list-card rounded-xl border border-slate-200 p-3 text-xs bg-slate-50/60" data-assigned-printer="{{ $row['printer']->id }}">
                    <p class="font-semibold"><span translate="no">{{ $row['printer']->name }}</span> <span class="font-normal text-slate-500">(<span>{{ \App\Services\Printing\PrintStatusText::kind($row['printer']->kind) }}</span>)</span></p>
                    @if ($row['via'] !== [])<p>Assigned through: {{ implode(', ', $row['via']) }}</p>@endif
                    @if ($row['profile'])<p data-printer-profile><span>From print profile</span> <span translate="no">{{ $row['profile']->name }}</span></p>@endif
                    <p>Status on the PC: <strong>{{ \App\Services\Printing\PrintStatusText::status($row['status']) }}</strong></p>
                    @if ($msg = \App\Services\Printing\PrintStatusText::message($row['message']))<p class="text-slate-600">{{ $msg }}</p>@endif
                    @if ($row['printer']->kind !== 'smb' && ($row['settings'] !== [] || $row['ticket']))
                        <p data-printer-settings><span>Settings:</span> <x-printing.settings-summary :settings="$row['settings']" :ticket="$row['ticket']" /></p>
                        <p><span>Settings on the PC:</span> <strong>{{ \App\Services\Printing\PrintStatusText::settings($row['settings_status']) }}</strong>@if ($row['settings_message']) <x-printing.settings-message class="text-slate-600" :message="$row['settings_message']" />@endif</p>
                    @endif
                </div>
            @empty
                <p class="text-sm text-slate-500">No printers are assigned to this PC.</p>
            @endforelse
        </div>
        @if ($info['profiles'] !== [] || $info['default'])
            <div class="mt-3 rounded-xl border border-slate-200 p-3 text-xs" data-device-print-profiles>
                <p class="font-semibold">Print profiles on this PC</p>
                <ol class="mt-1 list-decimal space-y-0.5 pl-4">
                    @foreach ($info['profiles'] as $p)
                        <li><a class="underline" translate="no" href="{{ route('admin.printing.profiles.show', ['profileId' => $p['profile']->id]) }}">{{ $p['profile']->name }}</a> <span class="text-slate-500">(<span>{{ $p['via'] === 'device' ? 'given to this PC' : 'through a group' }}</span>@if ($p['groups'] !== []): <span translate="no">{{ implode(', ', $p['groups']) }}</span>@endif<span>, priority</span> <span>{{ $p['profile']->priority }}</span>)</span></li>
                    @endforeach
                </ol>
                <p class="mt-1 text-slate-600">When profiles disagree, the first one in this list wins.</p>
                @if ($info['default'])
                    <p class="mt-1" data-device-default-printer><span>Default printer:</span> <strong translate="no">{{ $info['default']['printer']->name }}</strong> <span>({{ $info['default']['mode'] === 'always' ? 'set again at every sign-in' : 'set once, people may change it' }})</span>@if ($info['sync']?->default_printer_status) <span>Result:</span> <span>{{ \App\Services\Printing\PrintStatusText::defaultPrinter($info['sync']->default_printer_status) }}</span>@endif</p>
                @endif
                @foreach ($info['conflicts'] as $c)
                    <p class="mt-1 text-amber-900" data-device-print-conflict><span translate="no">{{ $c['winner'] }}</span> <span>wins over</span> <span translate="no">{{ $c['loser'] }}</span> <span>for</span> <span translate="no">{{ $c['subject'] }}</span></p>
                @endforeach
            </div>
        @endif
        @php $pcut = app(\App\Services\Printing\PaperCutHealth::class)->forDevice($device); @endphp
        @if ($pcut)
            <div class="mt-3 rounded-xl border border-slate-200 p-3 text-xs" data-device-papercut>
                <p class="font-semibold">PaperCut on this PC</p>
                @if ($pcut['off'])
                    <p class="mt-1 text-slate-600" data-device-papercut-off><span>PaperCut is turned off for this PC by the print profile</span> @if ($pcut['profile'])<span translate="no">{{ $pcut['profile']->name }}</span>@endif</p>
                @endif
                <p class="mt-1" data-device-papercut-install><span>Client installed:</span> <strong>{{ ['installed' => 'Yes', 'failed' => 'Failed', 'waiting' => 'Waiting', 'none' => 'Not sent to this PC'][$pcut['install']] }}</strong>@if ($pcut['install_message']) <span class="text-slate-600" translate="no">{{ $pcut['install_message'] }}</span>@endif</p>
                <p class="mt-1" data-device-papercut-settings><span>Client settings written:</span> <strong>{{ ['ok' => 'Yes', 'failed' => 'Failed', 'waiting' => 'Waiting', 'off' => 'Not needed', 'none' => 'Nothing to send'][$pcut['settings']] }}</strong>@if ($pcut['settings'] === 'failed' && $pcut['settings_message'] !== '') <span class="text-slate-600" @if (! str_starts_with($pcut['settings_message'], 'The PaperCut client is not installed on this PC')) translate="no" @endif>{{ $pcut['settings_message'] }}</span>@endif</p>
                @if ($pcut['server'])
                    <p class="mt-1" data-device-papercut-server><span>PaperCut server this PC gets:</span> <strong translate="no">{{ $pcut['server'] }}</strong>
                        @if ($pcut['source'] === 'profile')<span>from the print profile</span> <a class="underline" translate="no" href="{{ route('admin.printing.profiles.show', ['profileId' => $pcut['profile']->id]) }}">{{ $pcut['profile']->name }}</a>
                        @elseif ($pcut['source'] === 'organization')<span>from the PaperCut client page</span>
                        @else<span>from the PaperCut connector</span>@endif
                    </p>
                @endif
                <p class="mt-1"><a class="underline" href="{{ $pcut['url'] }}">Open the PaperCut client page</a></p>
            </div>
        @endif
        @if ($canDeploy && $info['can_sync'])
            <form method="post" action="{{ route('admin.printing.devices.sync', ['deviceId' => $device->id]) }}" class="mt-3">@csrf<x-ui.button size="sm" icon="refresh-cw" type="submit">Sync printers now</x-ui.button></form>
        @endif
    @endif
    @if ($info['reported'])
        <div class="mt-3 border-t border-slate-200 pt-3 text-xs" data-printing-security>
            <p class="font-semibold">Printer security on this PC (read only)</p>
            @if ($info['weak'])<p class="mt-1 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-rose-900" data-weak-point-and-print>Point and Print is weaker than Windows recommends on this PC. DMS never lowers these settings and will not offer to.</p>@endif
            <ul class="mt-1 space-y-1">
                @foreach ($info['point_and_print'] as $r)
                    <li class="flex justify-between gap-2"><span>{{ $r['label'] }}</span><span class="{{ $r['weak'] ? 'font-semibold text-rose-700' : '' }}"><span>{{ $r['value'] }}</span>@if ($r['weak']) <span>(weak)</span>@endif</span></li>
                @endforeach
            </ul>
            <p class="mt-1">Windows protected print mode: <strong>{{ $info['wpp'] ? 'on' : 'off' }}</strong></p>
            @if ($info['wpp'])<p class="mt-1">Shared (SMB) and direct TCP/IP printers cannot be added while it is on.</p>@endif
        </div>
    @endif
</div>
@endif

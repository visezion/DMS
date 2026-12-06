{{-- Computer accounts in one place, with their DMS device and a "move to" control. Needs $hosts, $here (DN, or null for computers in no OU), $computers, $computerTargets, $device, $onlineSince, $canWrite, $isDc. --}}
@if ($hosts === [])
    <x-ui.empty icon="monitor" title="No PCs here yet" text="Add PCs below. A PC must have joined the domain to appear in the list." />
@else
    <div class="ds-table-wrap">
        <table class="ds-table ou-pcs">
            <thead><tr><th>PC</th><th>In DMS</th>@if ($here === null)<th>Now in</th>@endif @if ($canWrite)<th>Move to</th>@endif</tr></thead>
            <tbody>
            @foreach ($hosts as $host)
                @php $d = $device($host); $where = $computers[$host] ?? ''; @endphp
                <tr data-ou-pc="{{ $host }}">
                    <td><span class="ou-pc" translate="no"><x-icon name="monitor" :size="16" />{{ $host }}</span></td>
                    <td>
                        @if ($d)
                            <a href="{{ route('admin.devices.show', ['deviceId' => $d->id]) }}" class="ou-pc-link">
                                @if ($d->last_seen_at && $d->last_seen_at->gt($onlineSince))<x-ui.badge tone="success" label="Online" />@else<x-ui.badge tone="neutral" icon="circle-dashed" label="Offline" />@endif
                            </a>
                        @else
                            <span class="ds-help">Not managed by DMS</span>
                        @endif
                    </td>
                    @if ($here === null)<td><code class="text-xs">{{ $where }}</code></td>@endif
                    @if ($canWrite)
                        <td>
                            @if ($isDc($where))
                                <span class="ds-help">Domain controller (never moved)</span>
                            @else
                                <form method="POST" action="{{ route('admin.gpo.containers.computers.move') }}" class="ou-move">@csrf
                                    <input type="hidden" name="computer" value="{{ $host }}">
                                    <select class="ds-select" name="target_dn" aria-label="Move this PC to">
                                        @foreach ($computerTargets as $dn => $label)
                                            <option value="{{ $dn }}" @if ($dn !== $defaultComputers) translate="no" @endif @selected(strcasecmp(\App\Services\GroupPolicy\OuTree::key($dn), \App\Services\GroupPolicy\OuTree::key($where)) === 0)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <x-ui.button type="submit" size="sm">Move</x-ui.button>
                                </form>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif

@php
    use App\Services\Lockdown\LockdownText;
    $row = $summary['row'];
    $report = $summary['report'];
    $events = $report?->report['events'] ?? null;
    $policies = $report?->report['active_policies'] ?? [];
    $dmsAffected = $row['dms_would_block'] + $row['dms_blocked'];
    $heroTone = $dmsAffected > 0 ? 'danger' : ($row['mode'] === 'enforce' ? 'success' : ($row['mode'] === 'audit' ? 'accent' : 'neutral'));
    $heroIcon = $dmsAffected > 0 ? 'triangle-alert' : ($row['mode'] === 'enforce' ? 'shield-check' : ($row['mode'] === 'audit' ? 'eye' : 'app-window'));
@endphp
<x-lockdown.page :title="$device->hostname" description="Application control on this PC" help="Application control on this PC: what mode it is in, how far the audit is, and what would be blocked.">
    @include('partials.modern-desk.lockdown-device')
    <div class="space-y-5" data-gl-classic>
    <x-ui.hero :tone="$heroTone" :icon="$heroIcon" :title="LockdownText::mode($row['mode'])" data-device-lockdown>
        <div class="flex flex-wrap items-center gap-2">
            <x-lockdown.mode-badge :mode="$row['mode']" data-mode="{{ $row['mode'] }}" />
            @if ($row['reboot_required'])<x-lockdown.badge tone="amber" icon="refresh-cw">Restart needed</x-lockdown.badge>@endif
            @if ($row['drift'])<x-lockdown.badge tone="rose">DMS policy missing: it will be re-applied</x-lockdown.badge>@endif
        </div>
        <p class="mt-2 text-sm" style="color: var(--ds-text-2)">{{ LockdownText::MODE_HINTS[$row['mode']] ?? '' }}. @if ($summary['policy'])Policy: <a class="underline" href="{{ route('admin.lockdown.policies.show', ['policyId' => $summary['policy']->id]) }}">{{ $summary['policy']->name }}</a>.@endif</p>

        @if ($row['last_refusal'])
            <x-ui.alert tone="warning" class="mt-3" data-last-refusal>The PC did not switch to blocking: {{ LockdownText::refusal($row['last_refusal']) }}</x-ui.alert>
        @endif
        @if ($row['gate'] && ! $row['gate']['ready'] && $row['wanted_mode'] === 'audit')
            <p class="mt-3 text-xs" style="color: var(--ds-text-2)">Not ready to enforce: {{ $row['gate']['reason'] }}</p>
        @endif
        <p class="mt-2 text-xs" style="color: var(--ds-muted)">Last report {{ $row['reported_at']?->diffForHumans() ?? 'never' }}.</p>

        <div class="mt-4 flex flex-wrap gap-2">
            <form method="post" action="{{ route('admin.lockdown.devices.report', ['deviceId' => $device->id]) }}">@csrf
                <button type="submit" class="ds-btn ds-btn--secondary"><x-icon name="refresh-cw" :size="16" /><span>Refresh report</span></button>
            </form>
        </div>
    </x-ui.hero>

    @if ($row['mode'] === 'audit' || $row['mode'] === 'enforce')
        <section class="ds-stats" aria-label="Counts">
            <x-ui.stat label="Audit hours" icon="clock" :value="($row['audit_hours'] ?? 0).' / '.$row['required_hours']" hint="Hours of audit on this version" />
            <x-ui.stat label="Would be blocked" icon="eye" :value="number_format($row['would_block'])" hint="Event 3076, last 24 hours" :tone="$row['would_block'] > 0 ? 'warning' : null" />
            <x-ui.stat label="Blocked" icon="ban" :value="number_format($row['blocked'])" hint="Event 3077" :tone="$row['blocked'] > 0 ? 'danger' : null" />
            <x-ui.stat label="DMS affected" icon="triangle-alert" :value="number_format($dmsAffected)" hint="Must be 0 to enforce" :tone="$dmsAffected > 0 ? 'danger' : null" />
        </section>
    @endif

    <x-ui.card title="Programs seen" icon="app-window" flush data-device-top>
        @if ($events === null)
            <x-ui.empty icon="app-window" title="No event data" :text="$report ? 'The PC could not read its Code Integrity log.' : 'This PC has not sent an application control report yet.'" />
        @elseif (empty($events['top']))
            <x-ui.empty icon="circle-check" title="Nothing would be blocked">No program was blocked or would have been blocked in the last {{ $events['window_hours'] }} hours.</x-ui.empty>
        @else
            <div class="ds-table-wrap overflow-x-auto"><table class="ds-table pr-table min-w-[28rem]">
                <thead><tr><th>Program</th><th>Would be blocked</th><th>Blocked</th><th>Last seen</th></tr></thead>
                <tbody>@foreach ($events['top'] as $file)
                    <tr><td class="break-all text-xs"><span class="pr-mono">{{ $file['file'] }}</span>@if ($file['dms_component'])<br><x-lockdown.badge tone="rose">DMS component</x-lockdown.badge>@endif</td><td>{{ $file['would_block'] }}</td><td>{{ $file['blocked'] }}</td><td class="text-xs">{{ $file['last_seen_utc'] }}</td></tr>
                @endforeach</tbody></table></div>
            <p class="px-5 py-3 text-xs" style="color: var(--ds-muted)">To allow apps, use <a class="underline" href="{{ route('admin.lockdown.index') }}#apps-to-approve">Apps to approve</a> on the overview.</p>
        @endif
    </x-ui.card>

    @if (count($policies) > 0)
        <x-ui.card title="Policies on this PC" icon="list-checks" data-active-policies>
            <ul class="space-y-2 text-xs" style="color: var(--ds-text-2)">
                @foreach ($policies as $p)
                    <li class="flex flex-wrap items-center gap-2"><span class="font-medium" translate="no">{{ $p['name'] ?? $p['policy_id'] }}</span> {{ $p['version'] }} @if ($p['system_policy'])<x-lockdown.badge icon="shield-check">Windows policy, never changed by DMS</x-lockdown.badge>@endif @if ($p['enforced'] === true)<x-lockdown.badge tone="emerald" icon="shield-check">enforced</x-lockdown.badge>@elseif ($p['enforced'] === false)<x-lockdown.badge tone="sky" icon="eye">audit</x-lockdown.badge>@endif</li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif

    @if ($summary['kill_switches']->isNotEmpty())
        <x-ui.card title="Kill switch and removals" icon="history" data-kill-history>
            <ol class="ds-timeline">@foreach ($summary['kill_switches'] as $k)<x-ui.timeline-item tone="warning"><span class="text-xs">{{ $k->created_at?->diffForHumans() }}: {{ $k->action === 'remove' ? 'removed' : 'reverted to audit' }} ({{ $k->reason }})</span></x-ui.timeline-item>@endforeach</ol>
        </x-ui.card>
    @endif

    @include('admin.lockdown.partials.notes')

    @if ($can['killswitch'])
        <x-ui.card title="Danger zone" icon="triangle-alert" style="border-color: var(--ds-danger-bd)">
            <form method="post" action="{{ route('admin.lockdown.devices.kill-switch', ['deviceId' => $device->id]) }}">@csrf
                <input type="hidden" name="reason" value="Reverted to audit from the PC page">
                <button type="submit" class="ds-btn ds-btn--danger" data-kill-switch><x-icon name="undo-2" :size="16" /><span>Revert to audit now</span></button>
            </form>
            <details class="mt-4 text-sm">
                <summary class="cursor-pointer" style="color: var(--ds-text-2)">Remove application control from this PC</summary>
                <form method="post" action="{{ route('admin.lockdown.devices.remove', ['deviceId' => $device->id]) }}" class="mt-2 space-y-2">@csrf
                    <p class="text-xs" style="color: var(--ds-text-2)">Removes the DMS policies from this PC and takes the policy assigned to this PC off it. A policy that reaches the PC through a group stays assigned to that group, so DMS puts it back. Windows' own policies are never touched.</p>
                    <label class="block text-xs">Type REMOVE to confirm<input type="text" name="confirm" autocomplete="off" class="pr-field mt-1 w-full max-w-xs"></label>
                    <button type="submit" class="ds-btn ds-btn--danger"><x-icon name="trash-2" :size="16" /><span>Remove from this PC</span></button>
                </form>
            </details>
        </x-ui.card>
    @endif
    </div>
</x-lockdown.page>

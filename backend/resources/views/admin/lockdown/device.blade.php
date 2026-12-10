@php
    use App\Services\Lockdown\LockdownText;
    $row = $summary['row'];
    $report = $summary['report'];
    $events = $report?->report['events'] ?? null;
    $policies = $report?->report['active_policies'] ?? [];
@endphp
<x-lockdown.page :title="$device->hostname" description="Application control on this PC" help="Application control on this PC: what mode it is in, how far the audit is, and what would be blocked.">
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-device-lockdown>
        <div class="flex flex-wrap items-center gap-2">
            <x-protection.badge :tone="LockdownText::MODE_TONES[$row['mode']] ?? 'slate'" data-mode="{{ $row['mode'] }}">{{ LockdownText::mode($row['mode']) }}</x-protection.badge>
            @if ($row['reboot_required'])<x-protection.badge tone="amber">Restart needed</x-protection.badge>@endif
            @if ($row['drift'])<x-protection.badge tone="rose">DMS policy missing: it will be re-applied</x-protection.badge>@endif
        </div>
        <p class="mt-2 text-sm text-slate-600">{{ LockdownText::MODE_HINTS[$row['mode']] ?? '' }}. @if ($summary['policy'])Policy: <a class="underline" href="{{ route('admin.lockdown.policies.show', ['policyId' => $summary['policy']->id]) }}">{{ $summary['policy']->name }}</a>.@endif</p>

        @if ($row['mode'] === 'audit' || $row['mode'] === 'enforce')
            <div class="mt-3 grid grid-cols-2 gap-3 md:grid-cols-4">
                <x-protection.metric label="Audit hours" :value="($row['audit_hours'] ?? 0).' / '.$row['required_hours']" hint="Hours of audit on this version" tone="sky" />
                <x-protection.metric label="Would be blocked" :value="number_format($row['would_block'])" hint="Event 3076, last 24 hours" :tone="$row['would_block'] > 0 ? 'amber' : 'slate'" />
                <x-protection.metric label="Blocked" :value="number_format($row['blocked'])" hint="Event 3077" :tone="$row['blocked'] > 0 ? 'rose' : 'slate'" />
                <x-protection.metric label="DMS affected" :value="number_format($row['dms_would_block'] + $row['dms_blocked'])" hint="Must be 0 to enforce" :tone="($row['dms_would_block'] + $row['dms_blocked']) > 0 ? 'rose' : 'emerald'" />
            </div>
        @endif
        @if ($row['last_refusal'])
            <p class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-2 text-xs text-amber-950" data-last-refusal>The PC did not switch to blocking: {{ LockdownText::refusal($row['last_refusal']) }}</p>
        @endif
        @if ($row['gate'] && ! $row['gate']['ready'] && $row['wanted_mode'] === 'audit')
            <p class="mt-3 text-xs text-slate-600">Not ready to enforce: {{ $row['gate']['reason'] }}</p>
        @endif
        <p class="mt-2 text-xs text-slate-500">Last report {{ $row['reported_at']?->diffForHumans() ?? 'never' }}.</p>

        <div class="mt-4 flex flex-wrap gap-2">
            @if ($can['killswitch'])
                <form method="post" action="{{ route('admin.lockdown.devices.kill-switch', ['deviceId' => $device->id]) }}">@csrf
                    <input type="hidden" name="reason" value="Reverted to audit from the PC page">
                    <button type="submit" class="pr-btn pr-btn-danger" data-kill-switch>Revert to audit now</button>
                </form>
            @endif
            <form method="post" action="{{ route('admin.lockdown.devices.report', ['deviceId' => $device->id]) }}">@csrf
                <button type="submit" class="pr-btn pr-btn-secondary">Refresh report</button>
            </form>
        </div>
        @if ($can['killswitch'])
            <details class="mt-3 text-sm">
                <summary class="cursor-pointer text-slate-600">Remove application control from this PC</summary>
                <form method="post" action="{{ route('admin.lockdown.devices.remove', ['deviceId' => $device->id]) }}" class="mt-2 space-y-2">@csrf
                    <p class="text-xs text-slate-600">Removes the DMS policies from this PC. If the policy is still assigned, DMS puts it back. Windows' own policies are never touched.</p>
                    <label class="block text-xs">Type REMOVE to confirm<input type="text" name="confirm" autocomplete="off" class="pr-field mt-1 w-full max-w-xs"></label>
                    <button type="submit" class="pr-btn pr-btn-secondary">Remove from this PC</button>
                </form>
            </details>
        @endif
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-device-top>
        <h3 class="text-lg font-semibold text-slate-900">Programs seen</h3>
        @if ($events === null)
            <x-protection.empty class="mt-3" title="No event data">@if ($report) The PC could not read its Code Integrity log. @else This PC has not sent an application control report yet. @endif</x-protection.empty>
        @elseif (empty($events['top']))
            <x-protection.empty class="mt-3" title="Nothing would be blocked">No program was blocked or would have been blocked in the last {{ $events['window_hours'] }} hours.</x-protection.empty>
        @else
            <div class="mt-3 overflow-x-auto"><table class="pr-table min-w-[28rem]">
                <thead><tr><th>Program</th><th>Would be blocked</th><th>Blocked</th><th>Last seen</th></tr></thead>
                <tbody>@foreach ($events['top'] as $file)
                    <tr><td class="break-all text-xs"><span class="pr-mono">{{ $file['file'] }}</span>@if ($file['dms_component'])<br><x-protection.badge tone="rose">DMS component</x-protection.badge>@endif</td><td>{{ $file['would_block'] }}</td><td>{{ $file['blocked'] }}</td><td class="text-xs">{{ $file['last_seen_utc'] }}</td></tr>
                @endforeach</tbody></table></div>
            <p class="mt-2 text-xs text-slate-500">To allow apps, use <a class="underline" href="{{ route('admin.lockdown.index') }}#apps-to-approve">Apps to approve</a> on the overview.</p>
        @endif
    </section>

    @if (count($policies) > 0)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-active-policies>
            <h3 class="text-lg font-semibold text-slate-900">Policies on this PC</h3>
            <ul class="mt-2 space-y-1 text-xs text-slate-600">
                @foreach ($policies as $p)
                    <li><span class="font-medium" translate="no">{{ $p['name'] ?? $p['policy_id'] }}</span> {{ $p['version'] }} @if ($p['system_policy'])<x-protection.badge>Windows policy, never changed by DMS</x-protection.badge>@endif @if ($p['enforced'] === true)<x-protection.badge tone="emerald">enforced</x-protection.badge>@elseif ($p['enforced'] === false)<x-protection.badge tone="sky">audit</x-protection.badge>@endif</li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($summary['kill_switches']->isNotEmpty())
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-kill-history>
            <h3 class="text-lg font-semibold text-slate-900">Kill switch and removals</h3>
            <ul class="mt-2 space-y-1 text-xs text-slate-600">@foreach ($summary['kill_switches'] as $k)<li>{{ $k->created_at?->diffForHumans() }}: {{ $k->action === 'remove' ? 'removed' : 'reverted to audit' }} ({{ $k->reason }})</li>@endforeach</ul>
        </section>
    @endif

    @include('admin.lockdown.partials.notes')
</x-lockdown.page>

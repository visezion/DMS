@php
    $sev = $overview['missing_by_severity'];
    $stateTone = ['awaiting_approval' => 'amber', 'scheduled' => 'sky', 'running' => 'sky', 'needs_attention' => 'rose'];
@endphp
<x-patch.page title="Updates" description="Windows updates across PCs" help="See which PCs are missing Windows updates, decide what is approved, and patch protected PCs safely: thaw, install, check, freeze again.">
    <section aria-label="Counts">
        <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
            <x-protection.metric label="Missing critical" :value="number_format($sev['critical'])" :hint="$overview['devices_missing_critical'].' PC(s) affected'" :tone="$sev['critical'] > 0 ? 'rose' : 'emerald'" data-count="critical" />
            <x-protection.metric label="Missing important" :value="number_format($sev['important'])" hint="Rated important by Microsoft" :tone="$sev['important'] > 0 ? 'amber' : 'slate'" data-count="important" />
            <x-protection.metric label="Moderate, low or unrated" :value="number_format($sev['moderate'] + $sev['low'] + $sev['unrated'])" hint="Lower priority" tone="slate" data-count="other" />
            <x-protection.metric label="Up to date" :value="number_format($overview['devices_up_to_date'])" :hint="$overview['devices_scanned'].' of '.$overview['devices_total'].' PCs scanned'" tone="emerald" data-count="up-to-date" />
        </div>
        <p class="mt-2 text-xs text-slate-500">
            @if ($overview['devices_not_scanned'] > 0){{ $overview['devices_not_scanned'] }} PC(s) have not been scanned yet and are not counted as up to date. @endif
            @if ($overview['devices_stale'] > 0){{ $overview['devices_stale'] }} scan(s) are older than 7 days. @endif
            @if ($overview['devices_reboot_required'] > 0){{ $overview['devices_reboot_required'] }} PC(s) are waiting for a restart. @endif
            @if ($overview['pending_approval'] > 0)<a class="underline" href="{{ route('admin.patch.updates') }}">{{ $overview['pending_approval'] }} update(s) wait for your decision.</a>@endif
        </p>
    </section>

    @if (count($suggestions) > 0)
        <section class="rounded-2xl border border-sky-200 bg-sky-50 p-5 text-sky-950" data-suggestions>
            <h3 class="text-lg font-semibold">Worth a look</h3>
            <p class="mt-1 text-sm">Suggestions only. Nothing is approved or run until a person does it.</p>
            <ul class="mt-3 list-disc space-y-1 pl-5 text-sm">@foreach ($suggestions as $s)<li>{{ $s['text'] }}</li>@endforeach</ul>
        </section>
    @endif

    @if (count($activeRuns) > 0)
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-active-runs>
            <h3 class="text-lg font-semibold text-slate-900">Patch runs in progress</h3>
            <ul class="mt-3 divide-y divide-slate-100">
                @foreach ($activeRuns as $run)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <a class="font-medium text-slate-900 underline" translate="no" href="{{ route('admin.patch.runs.show', ['runId' => $run->id]) }}">{{ $run->name }}</a>
                        <x-protection.badge :tone="$stateTone[$run->status] ?? 'slate'">{{ str_replace('_', ' ', $run->status) }}</x-protection.badge>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-missing-critical>
        <h3 class="text-lg font-semibold text-slate-900">PCs missing critical updates</h3>
        @if (count($critical) === 0)
            <x-protection.empty class="mt-4" title="No scanned PC is missing a critical update">PCs report their updates after each scan. Scans run about once a day.</x-protection.empty>
        @else
            <ul class="mt-3 divide-y divide-slate-100">
                @foreach ($critical as $row)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <a class="font-medium text-slate-900 underline" translate="no" href="{{ route('admin.patch.devices.show', ['deviceId' => $row['device_id']]) }}">{{ $row['hostname'] }}</a>
                        <span class="flex flex-wrap gap-1">
                            <x-protection.badge tone="rose">{{ $row['missing_critical'] }} critical</x-protection.badge>
                            @if ($row['frozen_session'])<x-protection.badge tone="sky">Protected: patched in a window</x-protection.badge>@endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-patch.page>

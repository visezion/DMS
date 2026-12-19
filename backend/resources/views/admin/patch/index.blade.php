@php
    $sev = $overview['missing_by_severity'];
    $badgeTone = ['amber' => 'warning', 'sky' => 'info', 'rose' => 'danger', 'emerald' => 'success', 'slate' => 'neutral'];
    $stateTone = ['awaiting_approval' => 'amber', 'scheduled' => 'sky', 'running' => 'sky', 'needs_attention' => 'rose'];
    $missingAny = $sev['critical'] + $sev['important'] + $sev['moderate'] + $sev['low'] + $sev['unrated'];
    if ($overview['devices_scanned'] === 0) {
        [$heroTone, $heroIcon, $heroTitle, $heroText] = ['neutral', 'refresh-cw', 'No scan results yet', 'PCs report their updates after each scan. Scans run about once a day.'];
    } elseif ($sev['critical'] > 0) {
        [$heroTone, $heroIcon, $heroTitle, $heroText] = ['danger', 'shield-alert', 'Critical updates are missing', 'Approve them and schedule a patch run.'];
    } elseif ($missingAny > 0 || $overview['pending_approval'] > 0) {
        [$heroTone, $heroIcon, $heroTitle, $heroText] = ['warning', 'triangle-alert', 'Some updates need your attention', 'Review what is missing and what waits for a decision.'];
    } else {
        [$heroTone, $heroIcon, $heroTitle, $heroText] = ['success', 'shield-check', 'Every scanned PC is up to date', 'Nothing is missing right now.'];
    }
@endphp
<x-patch.page title="Updates" description="Windows updates across PCs" help="See which PCs are missing Windows updates, decide what is approved, and patch protected PCs safely: thaw, install, check, freeze again.">
    @include('partials.modern-desk.ops-patch-index')
    <div data-ops-classic>
    <x-ui.hero :tone="$heroTone" :icon="$heroIcon" :title="$heroTitle" :text="$heroText" data-patch-hero>
        <div class="flex flex-wrap gap-2">
            <x-ui.button variant="primary" size="sm" icon="list-checks" :href="route('admin.patch.updates')">Review updates</x-ui.button>
            <x-ui.button size="sm" icon="calendar-clock" :href="route('admin.patch.runs')">Patch runs</x-ui.button>
        </div>
    </x-ui.hero>

    </div>
    <section aria-label="Counts" data-ops-classic>
        <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
            <x-protection.metric label="Missing critical" :value="number_format($sev['critical'])" :hint="$overview['devices_missing_critical'].($overview['devices_missing_critical'] === 1 ? ' PC affected' : ' PCs affected')" :tone="$sev['critical'] > 0 ? 'rose' : 'emerald'" data-count="critical" />
            <x-protection.metric label="Missing important" :value="number_format($sev['important'])" hint="Rated important by Microsoft" :tone="$sev['important'] > 0 ? 'amber' : 'slate'" data-count="important" />
            <x-protection.metric label="Moderate, low or unrated" :value="number_format($sev['moderate'] + $sev['low'] + $sev['unrated'])" hint="Lower priority" tone="slate" data-count="other" />
            <x-protection.metric label="Up to date" :value="number_format($overview['devices_up_to_date'])" :hint="$overview['devices_scanned'].' of '.$overview['devices_total'].' PCs scanned'" tone="emerald" data-count="up-to-date" />
        </div>
        <p class="mt-2 text-xs text-slate-500">
            @if ($overview['devices_not_scanned'] > 0){{ $overview['devices_not_scanned'] }} {{ $overview['devices_not_scanned'] === 1 ? 'PC has not been scanned yet and is not counted as up to date' : 'PCs have not been scanned yet and are not counted as up to date' }}. @endif
            @if ($overview['devices_stale'] > 0){{ $overview['devices_stale'] }} scan(s) are older than 7 days. @endif
            @if ($overview['devices_reboot_required'] > 0){{ $overview['devices_reboot_required'] === 1 ? $overview['devices_reboot_required'].' PC is waiting for a restart.' : $overview['devices_reboot_required'].' PCs are waiting for a restart.' }} @endif
            @if ($overview['pending_approval'] > 0)<a class="underline" href="{{ route('admin.patch.updates') }}">{{ $overview['pending_approval'] === 1 ? '1 update waits for your decision.' : $overview['pending_approval'].' updates wait for your decision.' }}</a>@endif
        </p>
    </section>

    @if (count($suggestions) > 0)
        <x-ui.card title="Worth a look" description="Suggestions only. Nothing is approved or run until a person does it." icon="sparkles" data-suggestions data-ops-classic>
            <ul class="list-disc space-y-1 pl-5 text-sm">@foreach ($suggestions as $s)<li>@if (isset($s['label']))<span translate="no">{{ $s['label'] }}</span> <span>{{ $s['devices'] === 1 ? 'is rated critical and missing on '.$s['devices'].' PC.' : 'is rated critical and missing on '.$s['devices'].' PCs.' }}</span> <span>Suggestion: approve it for the pilot ring first.</span>@else{{ $s['text'] }}@endif</li>@endforeach</ul>
        </x-ui.card>
    @endif

    @if (count($activeRuns) > 0)
        <x-ui.card title="Patch runs in progress" icon="play" data-active-runs data-ops-classic>
            <ul class="divide-y divide-slate-100">
                @foreach ($activeRuns as $run)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <a class="font-medium text-slate-900 underline" translate="no" href="{{ route('admin.patch.runs.show', ['runId' => $run->id]) }}">{{ $run->name }}</a>
                        <x-ui.badge :tone="$badgeTone[$stateTone[$run->status] ?? 'slate']">{{ str_replace('_', ' ', $run->status) }}</x-ui.badge>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif

    <x-ui.card title="PCs missing critical updates" icon="shield-alert" data-missing-critical data-ops-classic>
        @if (count($critical) === 0)
            <x-ui.empty icon="shield-check" title="No scanned PC is missing a critical update" text="PCs report their updates after each scan. Scans run about once a day." data-empty-state />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($critical as $row)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <a class="font-medium text-slate-900 underline" translate="no" href="{{ route('admin.patch.devices.show', ['deviceId' => $row['device_id']]) }}">{{ $row['hostname'] }}</a>
                        <span class="flex flex-wrap gap-1">
                            <x-ui.badge tone="danger">{{ $row['missing_critical'] }} critical</x-ui.badge>
                            @if ($row['frozen_session'])<x-ui.badge tone="info" icon="lock">Protected: patched in a window</x-ui.badge>@endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>
</x-patch.page>

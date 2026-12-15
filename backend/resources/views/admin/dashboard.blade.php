<x-admin-layout title="Overview" heading="Overview">
    @php
        // Real numbers only: everything below comes from the controller's counts and queries. No score is invented here.
        $user = auth()->user();
        $can = fn (string $slug): bool => (bool) $user?->hasPermission($slug);
        $deviceStatus = $charts['device_status'] ?? ['online' => 0, 'offline' => 0, 'pending' => 0];
        $jobTrend = collect($charts['job_trend'] ?? []);
        $online = (int) ($deviceStatus['online'] ?? 0);
        $offline = (int) ($deviceStatus['offline'] ?? 0);
        $pending = (int) ($deviceStatus['pending'] ?? 0);
        $total = (int) ($metrics['devices_total'] ?? ($online + $offline + $pending));
        $failedJobs = (int) ($metrics['jobs_failed'] ?? 0);
        $activeJobs = (int) ($metrics['jobs_active'] ?? $metrics['jobs_pending'] ?? 0);
        $retrying = (int) ($metrics['retrying_runs'] ?? 0);
        $nonCompliant = (int) ($metrics['compliance_non_compliant'] ?? 0);
        $complianceRate = $metrics['compliance_rate'] ?? null;
        $jobSuccessRate = $metrics['job_success_rate'] ?? null;
        // Percentages use the decimal sign of the page language (76,9 in Turkish).
        $decimalSign = app()->getLocale() === 'tr' ? ',' : '.';
        $localRate = fn ($rate) => str_replace('.', $decimalSign, (string) $rate);
        $killSwitchOn = (bool) ($ops['kill_switch'] ?? false);
        $deviceAuthWarning = $deviceAuthWarning ?? null;

        $attention = [];
        if ($killSwitchOn) {
            $attention[] = ['tone' => 'danger', 'icon' => 'power', 'text' => 'The kill switch is on: new commands are not being sent to devices.', 'url' => route('admin.settings'), 'link' => 'Review', 'show' => $can('jobs.write')];
        }
        if (! empty($deviceAuthWarning) && (int) ($deviceAuthWarning['unsigned_count'] ?? 0) > 0) {
            $attention[] =['tone' => 'warning', 'icon' => 'key-round', 'text' => $deviceAuthWarning['unsigned_count'].' device(s) have no request-signing key.', 'url' => '#device-auth-warning', 'link' => 'See details', 'show' => true];
        }
        if ($failedJobs > 0) {
            $attention[] = ['tone' => 'danger', 'icon' => 'circle-x', 'text' => $failedJobs.' job run(s) failed.', 'url' => route('admin.jobs'), 'link' => 'Open jobs', 'show' => $can('jobs.read') || $can('jobs.write')];
        }
        if ($nonCompliant > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'scroll-text', 'text' => $nonCompliant.' compliance result(s) are non-compliant.', 'url' => route('admin.policies'), 'link' => 'Open policies', 'show' => $can('policies.read') || $can('policies.write')];
        }
        if ($pending > 0) {
            $attention[] = ['tone' => 'info', 'icon' => 'clock', 'text' => $pending.' device(s) are waiting to finish enrollment.', 'url' => route('admin.devices'), 'link' => 'Open devices', 'show' => $can('devices.read') || $can('devices.write')];
        }
        if ($offline > 0) {
            $attention[] = ['tone' => 'neutral', 'icon' => 'monitor', 'text' => $offline.' enrolled device(s) have not checked in during the last 2 minutes.', 'url' => route('admin.devices'), 'link' => 'Open devices', 'show' => $can('devices.read') || $can('devices.write')];
        }
        if ($retrying > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'refresh-cw', 'text' => $retrying.' job run(s) are waiting for a retry.', 'url' => route('admin.jobs'), 'link' => 'Open jobs', 'show' => $can('jobs.read') || $can('jobs.write')];
        }

        $health = $healthCheck ?? null;
        if (is_array($health) && in_array($health['status'], ['failed', 'warning'], true)) {
            $attention[] = ['tone' => $health['status'] === 'failed' ? 'danger' : 'warning', 'icon' => 'heart-pulse', 'text' => $health['status'] === 'failed' ? 'The last health check failed.' : 'The last health check found warnings.', 'url' => route('admin.health-check'), 'link' => 'Open health check', 'show' => $can('settings.manage')];
        }

        $quick = array_values(array_filter([
            ['label' => 'Enroll devices', 'icon' => 'plus', 'url' => route('admin.enroll-devices'), 'show' => $can('devices.write')],
            ['label' => 'All devices', 'icon' => 'monitor', 'url' => route('admin.devices'), 'show' => $can('devices.read') || $can('devices.write')],
            ['label' => 'Deploy software', 'icon' => 'package', 'url' => route('admin.packages'), 'show' => $can('packages.read') || $can('packages.write')],
            ['label' => 'Jobs', 'icon' => 'list-checks', 'url' => route('admin.jobs'), 'show' => $can('jobs.read') || $can('jobs.write')],
            ['label' => 'Workstation Protection', 'icon' => 'shield-check', 'url' => route('admin.protection.overview'), 'show' => $can('protection.view')],
            ['label' => 'Helpdesk', 'icon' => 'life-buoy', 'url' => route('admin.helpdesk.index'), 'show' => $can('helpdesk.view')],
            ['label' => 'Agent delivery', 'icon' => 'download', 'url' => route('admin.agent'), 'show' => true],
        ], fn (array $q): bool => $q['show']));

        $statusBadge = fn (?string $s): array => match ($s) {
            'success' => ['success', 'Succeeded'],
            'failed' => ['danger', 'Failed'],
            'online' => ['success', 'Online'],
            'pending', 'acked', 'running' => ['info', ucfirst((string) $s)],
            'quarantined' => ['warning', 'Quarantined'],
            default => ['neutral', ucfirst((string) ($s ?: 'unknown'))],
        };
    @endphp

    <x-ui.page-header title="Overview" description="Fleet status at a glance" help="Fleet status at a glance: what is online, what needs attention and where to go next." icon="layout-dashboard">
        @if($can('devices.write'))
            <x-ui.button variant="primary" icon="plus" :href="route('admin.enroll-devices')">Enroll devices</x-ui.button>
        @endif
    </x-ui.page-header>

    @include('admin.partials.getting-started-banner')

    @if(is_array($health ?? null) && ($health['status'] ?? '') === 'passed')
        <p class="mb-3 flex items-center gap-2 text-xs text-slate-500" data-health-line><x-icon name="heart-pulse" :size="16" /> <span>Health check passed</span> <a class="underline" href="{{ route('admin.health-check') }}" translate="no">{{ $health['at']->diffForHumans() }}</a></p>
    @endif

    @if(! empty($deviceAuthWarning) && (int) ($deviceAuthWarning['unsigned_count'] ?? 0) === 0)
        {{-- Grace (compat) mode is still on but nothing depends on it: suggest strict mode instead of warning. --}}
        <x-ui.alert tone="info" id="device-auth-warning" data-testid="device-auth-compat-unneeded">
            <p class="font-semibold">Every device signs its requests.</p>
            <p class="mt-1">Device sign-in is still in grace (compat) mode{{ $deviceAuthWarning['compat_until'] ? ' until '.$deviceAuthWarning['compat_until'] : '' }}, which no device needs. Switch to strict mode with <span class="font-mono" translate="no">php artisan dms:device-auth required</span>.</p>
        </x-ui.alert>
    @elseif(! empty($deviceAuthWarning))
        <x-ui.alert tone="warning" id="device-auth-warning" data-testid="device-auth-warning">
            <p class="font-semibold">Device authentication: {{ $deviceAuthWarning['unsigned_count'] }} device(s) have no request-signing key.</p>
            <p class="mt-1">
                {{-- Each sentence in its own element, so each is translated whole (they ran together into one mixed sentence). --}}
                @if($deviceAuthWarning['legacy_allowed'])
                    <span>Compat mode accepts their unsigned requests{{ $deviceAuthWarning['compat_until'] ? ' until '.$deviceAuthWarning['compat_until'] : '' }}; after that they are rejected.</span>
                @else
                    <span>Their requests are rejected. Re-enrol them with a new enrollment token.</span>
                @endif
                <span>Full list:</span> <span class="font-mono">php artisan dms:device-auth status</span>
            </p>
            @if(! empty($deviceAuthWarning['unsigned']))
                <ul class="mt-2 list-disc pl-5">
                    @foreach($deviceAuthWarning['unsigned'] as $unsignedDevice)
                        <li>{{ $unsignedDevice['hostname'] ?? $unsignedDevice['id'] }} <span class="font-mono">{{ $unsignedDevice['id'] }}</span></li>
                    @endforeach
                </ul>
            @endif
        </x-ui.alert>
    @endif

    @php
        $attentionCount = count($attention);
        $onlinePercent = $total > 0 ? (int) round($online / $total * 100) : 0;
        if ($total === 0) {
            [$heroTone, $heroIcon, $heroTitle, $heroText] = ['accent', 'monitor', 'No devices yet', 'Enroll your first computer and it will show up here.'];
        } elseif ($failedJobs > 0 || $killSwitchOn) {
            [$heroTone, $heroIcon, $heroTitle, $heroText] = ['danger', 'triangle-alert', 'Problems need your attention', 'Something failed or is switched off. Start with the list below.'];
        } elseif ($attentionCount > 0) {
            [$heroTone, $heroIcon, $heroTitle, $heroText] = ['warning', 'triangle-alert', 'A few things need a look', 'Nothing is broken, but the list below has items to check.'];
        } else {
            [$heroTone, $heroIcon, $heroTitle, $heroText] = ['success', 'circle-check', 'Everything looks healthy', 'Devices are checking in and no jobs have failed.'];
        }
    @endphp
    <x-ui.hero :tone="$heroTone" :icon="$heroIcon" eyebrow="Fleet status" :title="$heroTitle" :text="$heroText" data-overview-hero>
        <div class="flex flex-wrap gap-2">
            @foreach($quick as $q)
                <x-ui.button :variant="$loop->first ? 'primary' : 'secondary'" :icon="$q['icon']" :href="$q['url']">{{ $q['label'] }}</x-ui.button>
            @endforeach
        </div>
        @if($total > 0)
            <x-slot:aside>
                <div class="flex items-center gap-5 lg:justify-end">
                    <x-ui.progress ring :value="$online" :max="max(1, $total)" label="Devices online" sub="Online" :size="112" :tone="$offline === 0 && $pending === 0 ? 'success' : ($onlinePercent < 50 ? 'warning' : null)" />
                    <ul class="min-w-0 space-y-1.5 text-sm" aria-label="Device states">
                        <li class="flex items-center gap-2"><x-ui.badge tone="success" icon="circle-check" label="Online" /> <span translate="no">{{ $online }}</span></li>
                        <li class="flex items-center gap-2"><x-ui.badge tone="neutral" icon="circle-dashed" label="Offline" /> <span translate="no">{{ $offline }}</span></li>
                        <li class="flex items-center gap-2"><x-ui.badge tone="info" icon="clock" label="Pending" /> <span translate="no">{{ $pending }}</span></li>
                    </ul>
                </div>
            </x-slot:aside>
        @endif
    </x-ui.hero>

    <section class="ds-stats" aria-label="Key numbers">
        <x-ui.stat label="Devices" :value="$total" icon="monitor" hint="Enrolled and waiting" :href="($can('devices.read') || $can('devices.write')) ? route('admin.devices') : null" />
        <x-ui.stat label="Online now" :value="$online" icon="circle-check" hint="Checked in within 2 minutes" />
        <x-ui.stat label="Offline" :value="$offline" icon="circle-dashed" hint="Enrolled, not checking in" :tone="$offline > 0 ? 'warning' : null" />
        <x-ui.stat label="Waiting to enroll" :value="$pending" icon="clock" hint="Pending enrollment" />
        <x-ui.stat label="Active jobs" :value="$activeJobs" icon="list-checks" hint="Pending, sent or running" :href="($can('jobs.read') || $can('jobs.write')) ? route('admin.jobs') : null" />
        <x-ui.stat label="Failed job runs" :value="$failedJobs" icon="circle-x" :hint="$jobSuccessRate !== null ? 'Success rate '.$localRate($jobSuccessRate).'% of finished runs' : 'No finished runs yet'" :tone="$failedJobs > 0 ? 'danger' : null" />
        <x-ui.stat label="Policy compliance" :value="$complianceRate !== null ? (app()->getLocale() === 'tr' ? '%'.$localRate($complianceRate) : $localRate($complianceRate).'%') : 'No data'" icon="scroll-text" :hint="$complianceRate !== null ? $nonCompliant.' non-compliant result(s)' : 'No compliance results reported yet'" />
    </section>

    <div class="ds-grid-2">
        <x-ui.card title="Needs attention" icon="triangle-alert" description="Only things that are true right now." flush>
            @if($attention === [])
                <x-ui.empty icon="circle-check" title="Nothing needs attention" text="No failed jobs, offline devices, pending enrollments or open warnings right now." />
            @else
                <ul class="ds-list" data-needs-attention>
                    @foreach($attention as $item)
                        <li>
                            <x-ui.badge :tone="$item['tone']" :icon="$item['icon']" :label="match($item['tone']) { 'danger' => 'Problem', 'warning' => 'Check', 'info' => 'Waiting', default => 'Note' }" />
                            <span class="min-w-0 flex-1 text-sm">{{ $item['text'] }}</span>
                            @if($item['show'])
                                <x-ui.button variant="ghost" size="sm" :href="$item['url']">{{ $item['link'] }}</x-ui.button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>

        <x-ui.card title="Job run activity, last 7 days" icon="list-checks" description="Runs updated per day, by outcome." flush>
        <div class="ds-table-wrap">
            <table class="ds-table" data-job-activity>
                <thead>
                    <tr><th>Day</th><th>Succeeded</th><th>Failed</th><th>Active runs</th></tr>
                </thead>
                <tbody>
                    @foreach($jobTrend as $point)
                        <tr>
                            <td>{{ $point['label'] }}</td>
                            <td>{{ $point['success'] }}</td>
                            <td>{{ $point['failed'] }}</td>
                            <td>{{ $point['active'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        </x-ui.card>
    </div>

    <div class="ds-grid-2">
        <x-ui.card title="Recently active devices" icon="monitor" flush>
            <x-slot:actions>
                @if($can('devices.read') || $can('devices.write'))
                    <x-ui.button variant="ghost" size="sm" :href="route('admin.devices')">All devices</x-ui.button>
                @endif
            </x-slot:actions>
            @if($recent_devices->isEmpty())
                <x-ui.empty icon="monitor" title="No devices yet" text="Enroll a computer to see it here.">
                    @if($can('devices.write'))
                        <x-ui.button variant="primary" icon="plus" :href="route('admin.enroll-devices')">Enroll devices</x-ui.button>
                    @endif
                </x-ui.empty>
            @else
                <ul class="ds-list">
                    @foreach($recent_devices as $device)
                        @php [$tone, $text] = $statusBadge($device->presence()); @endphp
                        <li>
                            <div class="min-w-0 flex-1">
                                @if($can('devices.read') || $can('devices.write'))
                                    <a href="{{ route('admin.devices.show', $device->id) }}" class="font-semibold" style="color:var(--ds-text)">{{ $device->hostname }}</a>
                                @else
                                    <span class="font-semibold">{{ $device->hostname }}</span>
                                @endif
                                <p class="ds-help"><span translate="no">{{ trim($device->os_name.' '.$device->os_version) }}</span> · <span>last seen</span> <span>{{ $device->last_seen_at ? $device->last_seen_at->diffForHumans() : 'never' }}</span></p>
                            </div>
                            <x-ui.badge :tone="$tone" :label="$text" />
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>

        <x-ui.card title="Latest job runs" icon="list-checks" flush>
            <x-slot:actions>
                @if($can('jobs.read') || $can('jobs.write'))
                    <x-ui.button variant="ghost" size="sm" :href="route('admin.jobs')">All jobs</x-ui.button>
                @endif
            </x-slot:actions>
            @if($recent_jobs->isEmpty())
                <x-ui.empty icon="list-checks" title="No job runs yet" text="Runs appear here after a job is sent to a device." />
            @else
                <ul class="ds-list">
                    @foreach($recent_jobs as $job)
                        @php [$tone, $text] = $statusBadge($job->status); @endphp
                        <li>
                            <div class="min-w-0 flex-1">
                                <p class="font-mono text-xs break-all">{{ $job->id }}</p>
                                <p class="ds-help"><span>Updated</span> <span>{{ $job->updated_at ? $job->updated_at->diffForHumans() : 'recently' }}</span></p>
                            </div>
                            <x-ui.badge :tone="$tone" :label="$text" />
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>
    </div>

    <x-ui.card title="Command signing" icon="key-round" description="Commands to devices are signed with a key you can rotate.">
        <dl class="grid gap-3 sm:grid-cols-3 text-sm">
            <div>
                <dt class="ds-help">Latest signing key created</dt>
                <dd class="font-semibold">@if ($metrics['last_key_rotation'])<span translate="no">{{ \Illuminate\Support\Carbon::parse($metrics['last_key_rotation'])->locale(app()->getLocale())->isoFormat('LLL') }}</span>@else No key recorded @endif</dd>
            </div>
            <div>
                <dt class="ds-help">Replay attempts rejected</dt>
                <dd class="font-semibold">{{ (int) ($metrics['replay_rejects'] ?? 0) }}</dd>
            </div>
            <div>
                <dt class="ds-help">Audit events recorded</dt>
                <dd class="font-semibold">{{ (int) ($metrics['audit_events'] ?? 0) }}</dd>
            </div>
        </dl>
    </x-ui.card>
</x-admin-layout>

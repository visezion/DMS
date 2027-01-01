<x-admin-layout title="Overview" heading="Overview">
    @php
        // Real numbers only: everything below comes from the controller's counts and queries (see App\Services\Dashboard\OverviewPanels). No score or trend is invented here.
        $user = auth()->user();
        $can = fn (string $slug): bool => (bool) $user?->hasPermission($slug);
        // Security hardening opens for Super Admins only (its controller checks that): other roles see the score without a link.
        $canHardening = ! empty(\App\Support\Navigation\NavContext::forRequest()->flags()['super']);
        $canDevices = $can('devices.read') || $can('devices.write');
        $canJobs = $can('jobs.read') || $can('jobs.write');
        $canPolicies = $can('policies.read') || $can('policies.write');
        $jobTrend = collect($charts['job_trend'] ?? []);
        $online = (int) ($charts['device_status']['online'] ?? 0);
        $offline = (int) ($metrics['devices_offline'] ?? 0);
        $pending = (int) ($metrics['devices_pending'] ?? 0);
        $quarantined = (int) ($metrics['devices_quarantined'] ?? 0);
        $total = (int) ($metrics['devices_total'] ?? 0);
        $failedJobs7 = (int) ($metrics['jobs_failed_7d'] ?? 0);
        $activeJobs = (int) ($metrics['jobs_active'] ?? $metrics['jobs_pending'] ?? 0);
        $runningJobs = (int) ($metrics['jobs_running'] ?? 0);
        $retrying = (int) ($metrics['retrying_runs'] ?? 0);
        $nonCompliant = (int) ($metrics['compliance_non_compliant'] ?? 0);
        $complianceRate = $metrics['compliance_rate'] ?? null;
        $complianceTotal = (int) ($metrics['compliance_total'] ?? 0);
        $complianceCompliant = (int) ($metrics['compliance_compliant'] ?? 0);
        $windowMinutes = (int) ($metrics['online_window_minutes'] ?? 2);
        // Percentages use the decimal sign of the page language (76,9 in Turkish).
        $decimalSign = app()->getLocale() === 'tr' ? ',' : '.';
        $localRate = fn ($rate) => str_replace('.', $decimalSign, (string) $rate);
        // A percentage written the way the page language writes it (76.9% in English, %76,9 in Turkish), for numbers shown as they are.
        $pct = fn ($v): string => app()->getLocale() === 'tr' ? '%'.$localRate($v) : $localRate($v).'%';
        $share = fn (int $part, int $whole): string => $localRate($whole > 0 ? number_format($part / $whole * 100, 1, '.', '') : '0.0');
        $killSwitchOn = (bool) ($ops['kill_switch'] ?? false);
        $deviceAuthWarning = $deviceAuthWarning ?? null;
        $unsigned = (int) ($deviceAuthWarning['unsigned_count'] ?? 0);
        $health = $healthCheck ?? null;
        $growth = $growth ?? ['new' => 0, 'percent' => null, 'days' => 30];
        $securityScore = (int) ($securityScore ?? 0);
        // The same thresholds as the Security score in the top bar.
        $securityTone = $securityScore >= 85 ? 'success' : ($securityScore >= 65 ? 'warning' : 'danger');
        $dayNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $devicesUrl = fn (array $q = []) => route('admin.devices', $q);

        // ---- Needs attention: only things that are true right now ---------------------------------------------------------------
        $attention = [];
        if ($killSwitchOn) {
            $attention[] = ['tone' => 'danger', 'icon' => 'power', 'title' => 'Kill switch is on', 'short' => 'Kill switch on', 'text' => 'The kill switch is on: new commands are not being sent to devices.', 'url' => route('admin.settings'), 'link' => 'Review', 'show' => $can('jobs.write')];
        }
        if ($unsigned > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'key-round', 'title' => 'Devices without a signing key', 'short' => $unsigned.' device(s) without a signing key', 'text' => $unsigned.' device(s) have no request-signing key.', 'url' => '#device-auth-warning', 'link' => 'View details', 'show' => true];
        }
        if ($failedJobs7 > 0) {
            $attention[] = ['tone' => 'danger', 'icon' => 'circle-x', 'title' => 'Failed job runs', 'short' => $failedJobs7.' failed job run(s)', 'text' => $failedJobs7.' job run(s) failed in the last 7 days.', 'url' => route('admin.jobs', ['status' => 'failed']), 'link' => 'Open jobs', 'show' => $canJobs];
        }
        if ($nonCompliant > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'scroll-text', 'title' => 'Non-compliant results', 'short' => $nonCompliant.' non-compliant result(s)', 'text' => $nonCompliant.' compliance result(s) are non-compliant.', 'url' => route('admin.policies'), 'link' => 'Open policies', 'show' => $canPolicies];
        }
        if ((int) ($protectionErrors ?? 0) > 0) {
            $attention[] = ['tone' => 'danger', 'icon' => 'shield-alert', 'title' => 'Protection problems', 'short' => (int) $protectionErrors.' protection error(s)', 'text' => (int) $protectionErrors.' PC(s) report a protection error.', 'url' => route('admin.protection.overview'), 'link' => 'View details', 'show' => $can('protection.view')];
        }
        if ($pending > 0) {
            $attention[] = ['tone' => 'info', 'icon' => 'clock', 'title' => 'Waiting to enroll', 'short' => $pending.' waiting to enroll', 'text' => $pending.' device(s) are waiting to finish enrollment.', 'url' => $devicesUrl(['status' => 'pending']), 'link' => 'View devices', 'show' => $canDevices];
        }
        if ($offline > 0) {
            $attention[] = ['tone' => 'neutral', 'icon' => 'monitor', 'title' => 'Offline devices', 'short' => $offline.' offline device(s)', 'text' => $offline.' enrolled device(s) have not checked in during the last '.$windowMinutes.' minutes.', 'url' => $devicesUrl(['status' => 'offline']), 'link' => 'View devices', 'show' => $canDevices];
        }
        if ($quarantined > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'lock', 'title' => 'Quarantined devices', 'short' => $quarantined.' quarantined device(s)', 'text' => $quarantined.' device(s) are quarantined.', 'url' => $devicesUrl(['status' => 'quarantined']), 'link' => 'View devices', 'show' => $canDevices];
        }
        if ($retrying > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'refresh-cw', 'title' => 'Runs waiting for a retry', 'short' => $retrying.' run(s) waiting for a retry', 'text' => $retrying.' job run(s) are waiting for a retry.', 'url' => route('admin.jobs'), 'link' => 'Open jobs', 'show' => $canJobs];
        }
        if (is_array($health) && in_array($health['status'], ['failed', 'warning'], true)) {
            $attention[] = ['tone' => $health['status'] === 'failed' ? 'danger' : 'warning', 'icon' => 'heart-pulse', 'title' => 'Health check', 'short' => $health['status'] === 'failed' ? 'Health check failed' : 'Health check warnings', 'text' => $health['status'] === 'failed' ? 'The last health check failed.' : 'The last health check found warnings.', 'url' => route('admin.health-check'), 'link' => 'Open health check', 'show' => $can('settings.manage')];
        }
        $attentionCount = count($attention);
        $attentionTitle = 'Needs attention ('.$attentionCount.')';

        $quick = array_values(array_filter([
            ['label' => 'Enroll devices', 'icon' => 'plus', 'url' => route('admin.enroll-devices'), 'show' => $can('devices.write'), 'primary' => true],
            ['label' => 'Create group', 'icon' => 'folder-plus', 'url' => route('admin.groups.create-page'), 'show' => $can('groups.write')],
            ['label' => 'Deploy software', 'icon' => 'package', 'url' => route('admin.packages'), 'show' => $can('packages.read') || $can('packages.write')],
            ['label' => 'Policies', 'icon' => 'scroll-text', 'url' => route('admin.policies'), 'show' => $canPolicies],
            ['label' => 'Workstation Protection', 'icon' => 'shield-check', 'url' => route('admin.protection.overview'), 'show' => $can('protection.view')],
            ['label' => 'Helpdesk', 'icon' => 'life-buoy', 'url' => route('admin.helpdesk.index'), 'show' => $can('helpdesk.view')],
            ['label' => 'Agent delivery', 'icon' => 'download', 'url' => route('admin.agent'), 'show' => $can('jobs.write')],
        ], fn (array $q): bool => $q['show']));

        $statusBadge = fn (?string $s): array => match ($s) {
            'success' => ['success', 'Succeeded'],
            'failed' => ['danger', 'Failed'],
            'online' => ['success', 'Online'],
            'pending', 'acked', 'running' => ['info', ucfirst((string) $s)],
            'quarantined' => ['warning', 'Quarantined'],
            default => ['neutral', ucfirst((string) ($s ?: 'unknown'))],
        };

        // ---- Key numbers: six tiles, each opens the list it counts --------------------------------------------------------------------
        $kpis = [
            ['key' => 'devices', 'label' => 'Managed devices', 'value' => $total, 'icon' => 'monitor', 'c' => 'blue', 'url' => $canDevices ? $devicesUrl() : null,
                'sub' => $total === 0 ? 'No devices yet' : ($growth['new'] > 0 ? '+'.$growth['new'].' in the last '.$growth['days'].' days' : 'No new devices in the last '.$growth['days'].' days'), 'up' => $growth['new'] > 0],
            ['key' => 'online', 'label' => 'Online now', 'value' => $online, 'icon' => 'monitor-check', 'c' => 'green', 'url' => $canDevices ? $devicesUrl(['status' => 'online']) : null,
                'sub' => $total > 0 ? $share($online, $total).'% of '.$total.' devices' : 'No devices yet'],
            ['key' => 'offline', 'label' => 'Offline', 'value' => $offline, 'icon' => 'circle-dashed', 'c' => $offline > 0 ? 'red' : 'slate', 'url' => $canDevices ? $devicesUrl(['status' => 'offline']) : null,
                'sub' => $total > 0 ? $share($offline, $total).'% of '.$total.' devices' : 'No devices yet'],
            ['key' => 'jobs', 'label' => 'Active jobs', 'value' => $activeJobs, 'icon' => 'list-checks', 'c' => 'indigo', 'url' => $canJobs ? route('admin.jobs') : null,
                'sub' => $runningJobs.' running'],
            ['key' => 'compliance', 'label' => 'Policy compliance', 'value' => $complianceRate !== null ? $pct($complianceRate) : 'No data', 'icon' => 'shield-check',
                'c' => $complianceRate === null ? 'slate' : ($nonCompliant > 0 ? 'orange' : 'green'), 'url' => $canPolicies ? route('admin.policies') : null,
                'sub' => $complianceRate !== null ? $complianceCompliant.' of '.$complianceTotal.' results' : 'No compliance results reported yet'],
            ['key' => 'security', 'label' => 'Security score', 'value' => $pct($securityScore), 'icon' => 'shield-alert', 'c' => ['success' => 'green', 'warning' => 'orange', 'danger' => 'red'][$securityTone], 'url' => $canHardening ? route('admin.security-hardening') : null,
                'sub' => null, 'pill' => $securityScore >= 85 ? 'Good' : 'Needs attention', 'valueTone' => $securityTone],
        ];

        // ---- Device health donut ----------------------------------------------------------------------------------------------------
        $dh = $deviceHealth ?? ['total' => 0, 'online_compliant' => 0, 'online_noncompliant' => 0, 'offline' => 0, 'pending' => 0, 'quarantined' => 0];
        $scoped = ($scopeGroup ?? null) !== null;
        $dhRows = [
            ['key' => 'online', 'label' => 'Online (compliant)', 'count' => (int) $dh['online_compliant'], 'icon' => 'circle-check', 'status' => 'online'],
            ['key' => 'noncompliant', 'label' => 'Online (non-compliant)', 'count' => (int) $dh['online_noncompliant'], 'icon' => 'triangle-alert', 'status' => 'online'],
            ['key' => 'offline', 'label' => 'Offline', 'count' => (int) $dh['offline'], 'icon' => 'circle-dashed', 'status' => 'offline'],
            ['key' => 'pending', 'label' => 'Waiting to enroll', 'count' => (int) $dh['pending'], 'icon' => 'clock', 'status' => 'pending'],
            ['key' => 'quarantined', 'label' => 'Quarantined', 'count' => (int) $dh['quarantined'], 'icon' => 'lock', 'status' => 'quarantined'],
        ];
        $dhTotal = (int) $dh['total'];
        $ringR = 60; $ringC = 2 * M_PI * $ringR; $ringGap = 2.0; $ringAt = 0.0;
        $ringSegments = [];
        $nonZero = count(array_filter($dhRows, fn ($r) => $r['count'] > 0));
        foreach ($dhRows as $r) {
            if ($r['count'] <= 0 || $dhTotal <= 0) {
                continue;
            }
            $len = $r['count'] / $dhTotal * $ringC;
            $ringSegments[] = ['key' => $r['key'], 'len' => max(0.5, $nonZero > 1 ? $len - $ringGap : $len), 'offset' => $ringAt];
            $ringAt += $len;
        }

        // ---- Job run activity: stacked columns (succeeded under failed), one per day, with gridlines at round numbers ----------
        $jobMax = max(1, (int) $jobTrend->max(fn ($p) => (int) $p['success'] + (int) $p['failed']));
        $tickStep = 1;
        foreach ([1, 2, 5, 10, 20, 25, 50, 100, 200, 250, 500, 1000, 2000, 2500, 5000, 10000] as $candidate) {
            $tickStep = $candidate;
            if ($jobMax / $candidate <= 5) {
                break;
            }
        }
        $jobNice = (int) (ceil($jobMax / $tickStep) * $tickStep);
        $chartW = 420; $chartH = 232; $plotL = 34; $plotR = 414; $baseY = 200; $plotH = 176;
        $step = ($plotR - $plotL) / max(1, $jobTrend->count());
        $barW = 30;
        $sumSuccess = (int) $jobTrend->sum('success'); $sumFailed = (int) $jobTrend->sum('failed'); $sumActive = (int) $jobTrend->sum('active');
        $finished7 = $sumSuccess + $sumFailed;
        $rate7 = $finished7 > 0 ? round($sumSuccess / $finished7 * 100, 1) : null;
        $rate7Tone = $rate7 === null ? 'neutral' : ($rate7 >= 90 ? 'success' : ($rate7 >= 70 ? 'warning' : 'danger'));
        $jobRange = $jobTrend->isNotEmpty() ? $jobTrend->first()['label'].' – '.$jobTrend->last()['label'] : '';
        // A column segment as a path: 4px rounded at the top when it is the top segment, square at the baseline.
        $segment = function (float $x, float $yTop, float $h, bool $round) use ($barW): string {
            $r = $round ? min(4.0, $h / 2) : 0.0;
            $x2 = $x + $barW;
            $yb = $yTop + $h;
            return sprintf('M%.2f %.2f L%.2f %.2f Q%.2f %.2f %.2f %.2f L%.2f %.2f Q%.2f %.2f %.2f %.2f L%.2f %.2f Z', $x, $yb, $x, $yTop + $r, $x, $yTop, $x + $r, $yTop, $x2 - $r, $yTop, $x2, $yTop, $x2, $yTop + $r, $x2, $yb);
        };

        // ---- Fleet health: one line under the donut that says how the fleet is doing ----------------------------------------------------------
        $fleetPill = null;
        if ($dhTotal > 0) {
            $notGood = $dhTotal - (int) $dh['online_compliant'];
            $fleetPill = (int) $dh['offline'] === $dhTotal ? ['danger', 'All devices offline']
                : ($notGood === 0 ? ['success', 'All devices online and compliant'] : ['warning', $notGood.' device(s) need a look']);
        }
        $attentionTone = collect($attention)->contains(fn ($i) => $i['tone'] === 'danger') ? 'danger' : 'warning';
        $fmtDate = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->locale(app()->getLocale())->isoFormat('MMM D, HH:mm') : null;

        $brand = $branding ?? ['name' => '', 'logo_url' => ''];
    @endphp

    <style>
        .ov { --ov-good: #16a34a; --ov-warn: #f59e0b; --ov-crit: #dc2626; --ov-info: #2563eb; --ov-neutral: #94a3b8; --ov-grid: #e8eaee; --ov-axis: #c7ccd4; --ov-track: #e5e7eb; display: grid; gap: 1rem; min-width: 0; }
        html[data-theme="dark"] .ov { --ov-good: #22c55e; --ov-info: #3b82f6; --ov-neutral: #8896ab; --ov-grid: #2c3340; --ov-axis: #46505f; --ov-track: #2c3340; }
        .ov > * { min-width: 0; }
        .ov-sr { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        .ov-head-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
        .ov-date { display: inline-flex; align-items: center; gap: .45rem; padding: 0 .5rem; font-size: .875rem; color: var(--ds-text-2); }

        /* Attention strip */
        .ov-alert { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1.5rem; padding: .8rem 1.25rem; border-radius: var(--ds-radius-lg, var(--ds-radius)); border: 1px solid; }
        .ov-alert[data-tone="danger"] { background: var(--ds-danger-bg); border-color: var(--ds-danger-bd); }
        .ov-alert[data-tone="warning"] { background: var(--ds-warning-bg); border-color: var(--ds-warning-bd); }
        .ov-alert[data-tone="success"] { background: var(--ds-success-bg); border-color: var(--ds-success-bd); }
        .ov-alert__title { display: inline-flex; align-items: center; gap: .6rem; margin: 0; font-size: 1rem; font-weight: 700; color: var(--ds-text); }
        .ov-alert[data-tone="danger"] .ov-alert__title .ds-icon { color: var(--ov-crit); }
        .ov-alert[data-tone="warning"] .ov-alert__title .ds-icon { color: var(--ov-warn); }
        .ov-alert[data-tone="success"] .ov-alert__title .ds-icon { color: var(--ov-good); }
        .ov-alert__chips { display: flex; flex-wrap: wrap; gap: .25rem 1.25rem; margin: 0; padding: 0; list-style: none; }
        .ov-alert__chips li { display: flex; align-items: center; }
        .ov-alert__chips li + li { padding-left: 1.25rem; border-left: 1px solid color-mix(in srgb, var(--ds-text) 15%, transparent); }
        .ov-chip { display: inline-flex; align-items: center; gap: .45rem; font-size: .875rem; color: var(--ds-text); text-decoration: none; }
        a.ov-chip:hover { text-decoration: underline; }
        .ov-chip .ds-icon { flex: none; }
        .ov-chip[data-tone="danger"] .ds-icon { color: var(--ov-crit); } .ov-chip[data-tone="warning"] .ds-icon { color: var(--ov-warn); }
        .ov-chip[data-tone="info"] .ds-icon { color: var(--ov-info); } .ov-chip[data-tone="neutral"] .ds-icon { color: var(--ds-muted); }

        /* Six tiles */
        .ov-kpis { display: grid; gap: .875rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
        @media (min-width: 760px) { .ov-kpis { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        @media (min-width: 1240px) { .ov-kpis { grid-template-columns: repeat(6, minmax(0, 1fr)); } }
        .ov-kpi { --t: #2563eb; display: flex; flex-direction: column; gap: .35rem; min-width: 0; padding: .9rem 1rem; text-decoration: none; color: inherit; background: var(--ds-surface); border: 1px solid var(--ds-border); border-radius: var(--ds-radius-lg, var(--ds-radius)); box-shadow: var(--ds-shadow); transition: border-color .15s ease, box-shadow .15s ease; }
        .ov-kpi[data-c="green"] { --t: #16a34a; } .ov-kpi[data-c="red"] { --t: #dc2626; } .ov-kpi[data-c="orange"] { --t: #ea580c; } .ov-kpi[data-c="indigo"] { --t: #4f46e5; } .ov-kpi[data-c="slate"] { --t: #64748b; }
        a.ov-kpi:hover { border-color: color-mix(in srgb, var(--t) 45%, var(--ds-border)); box-shadow: var(--ds-shadow-hover, var(--ds-shadow)); }
        a.ov-kpi:focus-visible, .ov-q:focus-visible, .ov-legend a:focus-visible, .ov-more-link:focus-visible { outline: 2px solid var(--ds-focus); outline-offset: 2px; }
        .ov-kpi__head { display: flex; align-items: center; gap: .6rem; min-width: 0; }
        .ov-kpi__head .ds-icon { flex: none; color: var(--t); }
        html[data-theme="dark"] .ov-kpi__head .ds-icon { color: color-mix(in srgb, var(--t) 70%, #fff); }
        .ov-kpi__label { font-size: .875rem; font-weight: 500; color: var(--ds-text-2); }
        .ov-kpi__value { font-size: 1.75rem; line-height: 1.1; font-weight: 700; color: var(--ds-text); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .ov-kpi__value[data-tone="danger"] { color: var(--ov-crit); } .ov-kpi__value[data-tone="warning"] { color: #ea580c; } .ov-kpi__value[data-tone="success"] { color: var(--ov-good); }
        .ov-kpi__sub { display: flex; align-items: center; gap: .3rem; font-size: .8125rem; color: var(--ds-text-2); }
        .ov-kpi__sub[data-up] { color: var(--ds-success-fg); }
        .ov-pill { display: inline-flex; align-items: center; width: fit-content; padding: .15rem .6rem; border-radius: 999px; font-size: .75rem; font-weight: 600; border: 1px solid; }
        .ov-pill[data-tone="danger"] { color: var(--ds-danger-fg); background: var(--ds-danger-bg); border-color: var(--ds-danger-bd); }
        .ov-pill[data-tone="warning"] { color: var(--ds-warning-fg); background: var(--ds-warning-bg); border-color: var(--ds-warning-bd); }
        .ov-pill[data-tone="success"] { color: var(--ds-success-fg); background: var(--ds-success-bg); border-color: var(--ds-success-bd); }
        .ov-pill[data-tone="neutral"] { color: var(--ds-text-2); background: var(--ds-surface-2); border-color: var(--ds-border); }

        /* Rows of cards */
        .ov .ds-card { border-radius: var(--ds-radius-lg, var(--ds-radius)); box-shadow: var(--ds-shadow); display: flex; flex-direction: column; }
        .ov .ds-card__body { flex: 1 1 auto; container-type: inline-size; }
        .ov .ds-card__title { font-size: 1rem; }
        .ov .ds-card__header { flex-wrap: nowrap; gap: .75rem; }
        .ov-scope .ds-select { max-width: 9.5rem; padding-top: .3rem; padding-bottom: .3rem; font-size: .8125rem; }
        .ov-row { display: grid; gap: 1rem; grid-template-columns: 1fr; align-items: stretch; }
        @media (min-width: 900px) { .ov-row--3, .ov-row--4 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (min-width: 1280px) { .ov-row--3 { grid-template-columns: minmax(0, 1fr) minmax(0, 1.45fr) minmax(0, 1fr); } }
        @media (min-width: 1500px) { .ov-row--4 { grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1fr); } .ov-row--4.ov-row--even { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (min-width: 1800px) { .ov-row--4.ov-row--even { grid-template-columns: minmax(0, 1.15fr) minmax(0, 1.15fr) minmax(0, 1.15fr) minmax(0, .75fr); } }
        .ov-foot { margin-top: auto; padding: .75rem 1.25rem; border-top: 1px solid var(--ds-border); }
        .ov-more-link { display: inline-flex; align-items: center; gap: .35rem; font-size: .8125rem; font-weight: 600; color: var(--ds-accent-text); text-decoration: none; }
        .ov-more-link:hover { text-decoration: underline; }

        /* Fleet health donut */
        .ov-donut { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 1rem 1.25rem; }
        @container (min-width: 400px) { .ov-donut { flex-wrap: nowrap; } }
        .ov-donut__side { display: flex; flex-direction: column; align-items: center; gap: .75rem; }
        .ov-donut__ring { position: relative; flex: none; width: 8.75rem; height: 8.75rem; }
        .ov-donut__ring svg { width: 100%; height: 100%; display: block; transform: rotate(-90deg); }
        .ov-donut__ring circle { fill: none; stroke-width: 20; }
        .ov-donut__track { stroke: var(--ov-track); }
        .ov-seg[data-k="online"] { stroke: var(--ov-good); } .ov-seg[data-k="noncompliant"] { stroke: var(--ov-warn); } .ov-seg[data-k="offline"] { stroke: var(--ov-crit); }
        .ov-seg[data-k="pending"] { stroke: var(--ov-info); } .ov-seg[data-k="quarantined"] { stroke: #7c3aed; }
        .ov-donut__mid { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; }
        .ov-donut__num { font-size: 2rem; font-weight: 700; line-height: 1.1; color: var(--ds-text); }
        .ov-donut__cap { font-size: .8125rem; color: var(--ds-text-2); }
        .ov-legend { list-style: none; margin: 0; padding: 0; flex: 1 1 12rem; min-width: 0; max-width: 22rem; }
        .ov-legend__row { display: flex; align-items: center; gap: .5rem; padding: .4rem .25rem; font-size: .875rem; color: var(--ds-text); text-decoration: none; border-radius: var(--ds-radius-sm); }
        a.ov-legend__row:hover { background: var(--ds-hover); }
        .ov-legend__total { border-top: 1px solid var(--ds-border); margin-top: .35rem; padding-top: .55rem; font-weight: 600; }
        .ov-dot { flex: none; width: .625rem; height: .625rem; border-radius: 50%; background: var(--ov-neutral); }
        .ov-dot[data-k="online"] { background: var(--ov-good); } .ov-dot[data-k="noncompliant"] { background: var(--ov-warn); } .ov-dot[data-k="offline"] { background: var(--ov-crit); }
        .ov-dot[data-k="pending"] { background: var(--ov-info); } .ov-dot[data-k="quarantined"] { background: #7c3aed; }
        .ov-legend__name { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; }
        .ov-legend__n, .ov-legend__p { flex: none; }
        .ov-legend__n { font-weight: 600; font-variant-numeric: tabular-nums; }
        .ov-legend__p { color: var(--ds-text-2); font-variant-numeric: tabular-nums; }
        .ov-scope { display: flex; align-items: center; gap: .5rem; margin: 0; }

        /* Job run activity */
        .ov-jobs { display: grid; gap: 1rem; align-items: center; }
        .ov-jobs__side { padding-top: .75rem; border-top: 1px solid var(--ds-border); display: flex; flex-wrap: wrap; align-items: baseline; gap: .25rem 1rem; }
        .ov-jobs__side > * { margin: 0; }
        @container (min-width: 520px) { .ov-jobs { grid-template-columns: minmax(0, 1fr) 9.5rem; } .ov-jobs__side { display: block; padding: 0 0 0 1rem; border-top: 0; border-left: 1px solid var(--ds-border); } .ov-jobs__side > * + * { margin-top: .15rem; } .ov-jobs__side .ov-rate__detail { margin-top: .75rem; } }
        .ov-rate { margin: 0; font-size: 2.25rem; line-height: 1.1; font-weight: 700; font-variant-numeric: tabular-nums; color: var(--ds-text-2); }
        .ov-rate[data-tone="success"] { color: var(--ov-good); } .ov-rate[data-tone="warning"] { color: #ea580c; } .ov-rate[data-tone="danger"] { color: var(--ov-crit); }
        .ov-rate__cap { margin: .15rem 0 0; font-size: .875rem; color: var(--ds-text-2); }
        .ov-rate__detail { margin: .75rem 0 0; font-size: .75rem; color: var(--ds-text-2); }
        .ov-chart { width: 100%; height: auto; display: block; }
        .ov-chart text { font-family: var(--ds-font); fill: var(--ds-text-2); font-size: 13px; }
        .ov-chart .ov-val { fill: var(--ds-text); font-weight: 650; }
        .ov-chart .ov-in { fill: #fff; font-weight: 700; }
        .ov-chart .ov-gridline { stroke: var(--ov-grid); stroke-width: 1; }
        .ov-chart .ov-axisline { stroke: var(--ov-axis); stroke-width: 1; }
        .ov-s-ok { fill: var(--ov-good); } .ov-s-fail { fill: var(--ov-crit); }
        .ov-key { display: flex; flex-wrap: wrap; justify-content: center; gap: .25rem 1.25rem; margin: .5rem 0 0; padding: 0; list-style: none; font-size: .8125rem; color: var(--ds-text); }
        .ov-key li { display: inline-flex; align-items: center; gap: .4rem; }
        .ov-key .ov-dot { border-radius: 2px; }

        /* Security posture gauge */
        .ov-sec { display: grid; gap: 1rem; align-items: center; }
        @container (min-width: 560px) { .ov-sec { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } }
        .ov-gauge { position: relative; max-width: 13.5rem; margin: 0 auto; width: 100%; }
        .ov-gauge svg { display: block; width: 100%; height: auto; }
        .ov-gauge__track { fill: none; stroke: var(--ov-track); stroke-width: 18; stroke-linecap: round; }
        .ov-gauge__val { fill: none; stroke-width: 18; stroke-linecap: round; stroke: var(--ov-crit); }
        .ov-gauge__val[data-tone="warning"] { stroke: var(--ov-warn); } .ov-gauge__val[data-tone="success"] { stroke: var(--ov-good); }
        .ov-gauge__mid { position: absolute; left: 0; right: 0; bottom: 0; display: flex; flex-direction: column; align-items: center; gap: .35rem; }
        .ov-gauge__num { font-size: 2rem; font-weight: 700; line-height: 1; color: var(--ds-text); font-variant-numeric: tabular-nums; }
        .ov-facts { list-style: none; margin: 0; padding: 0; }
        .ov-facts li { display: flex; align-items: flex-start; gap: .75rem; padding: .75rem 0; }
        .ov-facts li + li { border-top: 1px solid var(--ds-border); }
        .ov-facts .ds-icon { flex: none; color: var(--ds-text-2); margin-top: .1rem; }
        .ov-facts__t { margin: 0; font-size: .875rem; font-weight: 600; color: var(--ds-text); }
        .ov-facts__d { margin: .1rem 0 0; font-size: .8125rem; color: var(--ds-text-2); }

        /* Needs attention list */
        .ov-att { list-style: none; margin: 0; padding: 0; }
        .ov-att > li { display: flex; align-items: center; gap: .75rem; padding: .7rem 1.25rem; border-bottom: 1px solid var(--ds-border); }
        .ov-att > li:last-child { border-bottom: 0; }
        .ov-att__icon { flex: none; display: inline-flex; color: var(--ds-text-2); }
        .ov-att__icon[data-tone="danger"] { color: var(--ov-crit); } .ov-att__icon[data-tone="warning"] { color: #ea580c; } .ov-att__icon[data-tone="info"] { color: var(--ov-info); }
        .ov-att__text { min-width: 0; flex: 1 1 auto; }
        .ov-att__title { margin: 0; font-size: .875rem; font-weight: 650; color: var(--ds-text); }
        .ov-att__desc { margin: .1rem 0 0; font-size: .8125rem; color: var(--ds-text-2); }
        .ov-health-ok { display: flex; align-items: center; gap: .5rem; margin: 0; padding: .85rem 1.25rem; font-size: .8125rem; font-weight: 600; color: var(--ds-success-fg); }
        .ov-more > summary { cursor: pointer; padding: .6rem 1.25rem; font-size: .8125rem; font-weight: 600; color: var(--ds-accent-text); border-top: 1px solid var(--ds-border); }

        /* Quick actions */
        .ov-quick { display: grid; gap: .5rem; grid-template-columns: repeat(auto-fill, minmax(5rem, 1fr)); }
        .ov-q { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .4rem; padding: .65rem .3rem; min-height: 4.75rem; text-align: center; text-decoration: none; font-size: .75rem; font-weight: 500; line-height: 1.25; color: var(--ds-text); background: var(--ds-surface); border: 1px solid var(--ds-border); border-radius: var(--ds-radius); transition: border-color .15s ease, background .15s ease; }
        .ov-q .ds-icon { color: var(--ds-text); }
        .ov-q:hover { background: var(--ds-hover); border-color: var(--ds-border-strong); }

        /* Lists and tables */
        .ov-ico { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 2rem; height: 2rem; border-radius: 50%; background: var(--ds-surface-2); border: 1px solid var(--ds-border); color: var(--ds-text-2); }
        .ov-ico[data-tone="success"] { background: var(--ds-success-bg); border-color: var(--ds-success-bd); color: var(--ds-success-fg); }
        .ov-ico[data-tone="warning"] { background: var(--ds-warning-bg); border-color: var(--ds-warning-bd); color: var(--ds-warning-fg); }
        .ov-ico[data-tone="danger"] { background: var(--ds-danger-bg); border-color: var(--ds-danger-bd); color: var(--ds-danger-fg); }
        .ov-row-main { min-width: 0; flex: 1 1 auto; }
        .ov-row-title { margin: 0; font-size: .875rem; font-weight: 600; color: var(--ds-text); overflow-wrap: anywhere; }
        .ov-row-title a { color: inherit; text-decoration: none; } .ov-row-title a:hover { text-decoration: underline; }
        .ov-row-meta { margin: .125rem 0 0; font-size: .75rem; color: var(--ds-muted); overflow-wrap: anywhere; }
        .ov-table-box { padding: 0 .75rem; overflow-x: auto; }
        .ov-table { width: 100%; border-collapse: collapse; font-size: .75rem; }
        .ov-table th { padding: .5rem .45rem; text-align: left; font-size: .75rem; font-weight: 600; color: var(--ds-text-2); background: var(--ds-surface-2); white-space: nowrap; }
        .ov-table th:first-child { border-top-left-radius: var(--ds-radius-sm); border-bottom-left-radius: var(--ds-radius-sm); }
        .ov-table th:last-child { border-top-right-radius: var(--ds-radius-sm); border-bottom-right-radius: var(--ds-radius-sm); }
        .ov-table td { padding: .55rem .45rem; border-bottom: 1px solid var(--ds-border); color: var(--ds-text); vertical-align: middle; }
        .ov-table tr:last-child td { border-bottom: 0; }
        .ov-table a { color: inherit; text-decoration: none; } .ov-table a:hover { text-decoration: underline; }
        .ov-cell-ico { display: flex; align-items: center; gap: .45rem; min-width: 0; white-space: nowrap; }
        .ov-cell-ico .ds-icon { flex: none; color: var(--ds-text-2); }
        .ov-nowrap { white-space: nowrap; }
        .ov-result { display: inline-flex; align-items: center; gap: .3rem; font-weight: 500; white-space: nowrap; }
        .ov-result[data-tone="success"] { color: var(--ds-success-fg); } .ov-result[data-tone="danger"] { color: var(--ds-danger-fg); } .ov-result[data-tone="info"] { color: var(--ds-info-fg); } .ov-result[data-tone="warning"] { color: var(--ds-warning-fg); }
        .ov-pstats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .5rem; margin-bottom: .75rem; }
        .ov-pstat { padding: .5rem .625rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface-2); min-width: 0; }
        .ov-pstat__l { margin: 0; font-size: .6875rem; color: var(--ds-muted); }
        .ov-pstat__v { margin: .125rem 0 0; font-size: 1rem; font-weight: 700; color: var(--ds-text); overflow-wrap: anywhere; }
        .ov-pstat__v--sm { font-size: .8125rem; }
        .ov-audit { display: flex; align-items: center; justify-content: center; gap: 1rem; padding: 1.5rem .5rem; }
        .ov-audit .ds-icon { color: var(--ov-info); }
        .ov-audit__n { margin: 0; font-size: 2.25rem; line-height: 1.1; font-weight: 700; color: var(--ds-text); font-variant-numeric: tabular-nums; }
        .ov-audit__cap { margin: .15rem 0 0; font-size: .875rem; color: var(--ds-text-2); }
    </style>

    {{-- Modern view only: the home screen of the desktop (partials/modern-desk/overview); hidden in the classic view. --}}
    @include('partials.modern-desk.overview')

    <div class="ov" data-overview>
        <x-ui.page-header title="Overview" description="Fleet status at a glance" help="Fleet status at a glance: what is online, what needs attention and where to go next. Every number on this page is live." icon="layout-dashboard">
            <div class="ov-head-actions">
                <span class="ov-date"><x-icon name="calendar" :size="16" /> <span translate="no">{{ now()->locale(app()->getLocale())->isoFormat('ll') }}</span></span>
                <x-ui.button variant="secondary" icon="refresh-cw" :href="route('admin.dashboard', request()->query())" data-overview-refresh>Refresh</x-ui.button>
                <x-ui.button variant="primary" icon="download" :href="route('admin.dashboard.export')" data-overview-export>Export report</x-ui.button>
            </div>
        </x-ui.page-header>

        {{-- One strip that says at once whether anything needs attention, with a short link per item. --}}
        @if ($attention === [])
            <section class="ov-alert" data-tone="success" data-attention-strip>
                <p class="ov-alert__title"><x-icon name="circle-check" :size="20" /> <span>Nothing needs attention right now.</span></p>
            </section>
        @else
            <section class="ov-alert" data-tone="{{ $attentionTone }}" data-attention-strip>
                <p class="ov-alert__title"><x-icon name="triangle-alert" :size="20" /> <span>{{ $attentionCount }} item(s) need attention</span></p>
                <ul class="ov-alert__chips">
                    @foreach ($attention as $item)
                        <li>
                            @if ($item['show'])
                                <a class="ov-chip" data-tone="{{ $item['tone'] }}" href="{{ $item['url'] }}"><x-icon :name="$item['icon']" :size="16" /> <span>{{ $item['short'] }}</span></a>
                            @else
                                <span class="ov-chip" data-tone="{{ $item['tone'] }}"><x-icon :name="$item['icon']" :size="16" /> <span>{{ $item['short'] }}</span></span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @include('admin.partials.getting-started-banner')

        @if(is_array($health ?? null) && ($health['status'] ?? '') === 'passed')
            <p class="flex items-center gap-2 text-xs text-slate-500" data-health-line style="margin:0"><x-icon name="heart-pulse" :size="16" /> <span>Health check passed</span> <a class="underline" href="{{ route('admin.health-check') }}" translate="no">{{ $health['at']->diffForHumans() }}</a></p>
        @endif

        @if(! empty($deviceAuthWarning) && $unsigned === 0)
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

        {{-- Key numbers: each tile opens the list it counts. --}}
        <section class="ov-kpis" aria-label="Key numbers" data-overview-kpis>
            @foreach ($kpis as $k)
                @php $tag = $k['url'] ? 'a' : 'div'; @endphp
                <{{ $tag }} @if ($k['url']) href="{{ $k['url'] }}" @endif class="ov-kpi" data-kpi="{{ $k['key'] }}" data-c="{{ $k['c'] }}">
                    <span class="ov-kpi__head"><x-icon :name="$k['icon']" :size="22" /><span class="ov-kpi__label">{{ $k['label'] }}</span></span>
                    <span class="ov-kpi__value" translate="no" @if (! empty($k['valueTone'])) data-tone="{{ $k['valueTone'] }}" @endif>{{ $k['value'] }}</span>
                    @if (! empty($k['pill']))
                        <span class="ov-pill" data-tone="{{ $k['valueTone'] }}">{{ $k['pill'] }}</span>
                    @elseif ($k['sub'] !== null)
                        <span class="ov-kpi__sub" @if (! empty($k['up'])) data-up @endif>@if (! empty($k['up']))<x-icon name="arrow-up" :size="14" />@endif<span>{{ $k['sub'] }}</span></span>
                    @endif
                </{{ $tag }}>
            @endforeach
        </section>

        <div class="ov-row ov-row--3">
            {{-- Fleet health and compliance: every device is counted once; the total is in the middle. --}}
            <x-ui.card title="Fleet health and compliance" data-health-card>
                <x-slot:actions>
                    <form method="get" action="{{ route('admin.dashboard') }}" class="ov-scope">
                        <select name="scope" class="ds-select ds-select--sm" aria-label="Device scope" title="Device scope" onchange="this.form.submit()">
                            <option value="" @selected(! $scoped)>All devices</option>
                            @foreach ($groupOptions as $g)
                                <option value="{{ $g['id'] }}" translate="no" @selected($scoped && (string) $scopeGroup->id === $g['id'])>{{ $g['name'] }}</option>
                            @endforeach
                        </select>
                        <noscript><button type="submit" class="ds-btn ds-btn--secondary ds-btn--sm">Apply</button></noscript>
                    </form>
                </x-slot:actions>
                @if ($dhTotal === 0)
                    <x-ui.empty icon="monitor" :title="$scoped ? 'No devices in this group' : 'No devices yet'" :text="$scoped ? 'Add devices to the group to see their health here.' : 'Enroll your first computer and it will show up here.'">
                        @if(! $scoped && $can('devices.write'))
                            <x-ui.button variant="primary" icon="plus" :href="route('admin.enroll-devices')">Enroll devices</x-ui.button>
                        @endif
                    </x-ui.empty>
                @else
                    <div class="ov-donut">
                        <div class="ov-donut__side">
                            <div class="ov-donut__ring">
                                <svg viewBox="0 0 160 160" aria-hidden="true" focusable="false">
                                    <circle class="ov-donut__track" cx="80" cy="80" r="{{ $ringR }}" />
                                    @foreach ($ringSegments as $seg)
                                        <circle class="ov-seg" data-k="{{ $seg['key'] }}" cx="80" cy="80" r="{{ $ringR }}" stroke-dasharray="{{ round($seg['len'], 2) }} {{ round($ringC - $seg['len'], 2) }}" stroke-dashoffset="{{ round(-$seg['offset'], 2) }}" />
                                    @endforeach
                                </svg>
                                <div class="ov-donut__mid"><span class="ov-donut__num" translate="no">{{ $dhTotal }}</span><span class="ov-donut__cap">{{ $dhTotal === 1 ? 'device' : 'devices' }}</span></div>
                            </div>
                            @if ($fleetPill)<span class="ov-pill" data-tone="{{ $fleetPill[0] }}" data-fleet-pill>{{ $fleetPill[1] }}</span>@endif
                        </div>
                        <ul class="ov-legend" aria-label="Device states" data-health-legend>
                            @foreach ($dhRows as $r)
                                @if ($r['count'] > 0 || in_array($r['key'], ['online', 'offline'], true))
                                    <li>
                                        @php $tag = (! $scoped && $canDevices && $r['count'] > 0) ? 'a' : 'div'; @endphp
                                        <{{ $tag }} class="ov-legend__row" @if ($tag === 'a') href="{{ $devicesUrl(['status' => $r['status']]) }}" @endif data-legend="{{ $r['key'] }}">
                                            <span class="ov-dot" data-k="{{ $r['key'] }}"></span>
                                            <span class="ov-legend__name">{{ $r['label'] }}</span>
                                            <span class="ov-legend__n" translate="no">{{ $r['count'] }}</span>
                                            <span class="ov-legend__p" translate="no">({{ $pct($share($r['count'], $dhTotal)) }})</span>
                                        </{{ $tag }}>
                                    </li>
                                @endif
                            @endforeach
                            <li><div class="ov-legend__row ov-legend__total"><span class="ov-legend__name">Total</span><span class="ov-legend__n" translate="no">{{ $dhTotal }}</span></div></li>
                        </ul>
                    </div>
                    @if ($scoped)
                        <p class="ds-help" style="margin-top:.75rem"><span>Showing the members of the group</span> <span translate="no">{{ $scopeGroup->name }}</span>.</p>
                    @endif
                    <table class="ov-sr" data-health-table>
                        <caption>Fleet health and compliance</caption>
                        <thead><tr><th scope="col">State</th><th scope="col">Devices</th></tr></thead>
                        <tbody>
                            @foreach ($dhRows as $r)
                                <tr><th scope="row">{{ $r['label'] }}</th><td translate="no">{{ $r['count'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </x-ui.card>

            {{-- Job run activity: stacked columns per day (succeeded under failed), and the success rate of the 7 days beside it. --}}
            <x-ui.card title="Job run activity" data-job-activity-card>
                <x-slot:actions>
                    <span class="ov-row-meta" translate="no">{{ $jobRange }}</span>
                    @if($canJobs)
                        <x-ui.button variant="ghost" size="sm" :href="route('admin.jobs')">View jobs</x-ui.button>
                    @endif
                </x-slot:actions>
                <div class="ov-jobs">
                    <div class="min-w-0">
                        <svg class="ov-chart" viewBox="0 0 {{ $chartW }} {{ $chartH }}" aria-hidden="true" focusable="false" data-job-chart>
                            @for ($t = 0; $t <= $jobNice; $t += $tickStep)
                                @php $ty = $baseY - $plotH * ($t / max(1, $jobNice)); @endphp
                                @if ($t > 0)<line class="ov-gridline" x1="{{ $plotL }}" x2="{{ $plotR }}" y1="{{ round($ty, 2) }}" y2="{{ round($ty, 2) }}" />@endif
                                <text x="{{ $plotL - 8 }}" y="{{ round($ty + 4, 2) }}" text-anchor="end" translate="no">{{ $t }}</text>
                            @endfor
                            @foreach ($jobTrend as $i => $point)
                                @php
                                    $cx = $plotL + $step * ($i + 0.5);
                                    $x = $cx - $barW / 2;
                                    $ok = (int) $point['success']; $bad = (int) $point['failed']; $sum = $ok + $bad;
                                    $scale = $plotH / max(1, $jobNice);
                                    $hBad = $bad > 0 ? max(3.0, $bad * $scale) : 0.0;
                                    $hOk = $ok > 0 ? max(3.0, $ok * $scale) : 0.0;
                                    $gap = ($ok > 0 && $bad > 0) ? 2.0 : 0.0;
                                    $yOkTop = $baseY - $hOk;
                                    $yBadTop = $yOkTop - $gap - $hBad;
                                    $topY = $bad > 0 ? $yBadTop : $yOkTop;
                                    // A count goes inside its segment when it fits; otherwise the day's total goes above the column.
                                    $okInside = $ok > 0 && $hOk >= 22;
                                    $badInside = $bad > 0 && $hBad >= 20;
                                    $allInside = ($ok === 0 || $okInside) && ($bad === 0 || $badInside);
                                @endphp
                                @if ($ok > 0)<path class="ov-s-ok" d="{{ $segment($x, $yOkTop, $hOk, $bad === 0) }}" />@endif
                                @if ($bad > 0)<path class="ov-s-fail" d="{{ $segment($x, $yBadTop, $hBad, true) }}" />@endif
                                @if ($sum > 0 && $allInside)
                                    @if ($ok > 0)<text class="ov-in" x="{{ round($cx, 2) }}" y="{{ round($yOkTop + $hOk / 2 + 5, 2) }}" text-anchor="middle" translate="no">{{ $ok }}</text>@endif
                                    @if ($bad > 0)<text class="ov-in" x="{{ round($cx, 2) }}" y="{{ round($yBadTop + $hBad / 2 + 5, 2) }}" text-anchor="middle" translate="no">{{ $bad }}</text>@endif
                                @else
                                    <text class="ov-val" x="{{ round($cx, 2) }}" y="{{ round(($sum > 0 ? $topY : $baseY) - 6, 2) }}" text-anchor="middle" translate="no">{{ $sum }}</text>
                                @endif
                                <text x="{{ round($cx, 2) }}" y="{{ $baseY + 20 }}" text-anchor="middle" translate="no">{{ $point['label'] }}</text>
                            @endforeach
                            <line class="ov-axisline" x1="{{ $plotL }}" x2="{{ $plotR }}" y1="{{ $baseY }}" y2="{{ $baseY }}" />
                        </svg>
                        <ul class="ov-key" aria-label="Legend">
                            <li><span class="ov-dot" data-k="online"></span><span>Succeeded</span></li>
                            <li><span class="ov-dot" data-k="offline"></span><span>Failed</span></li>
                            @if ($sumActive > 0)<li><span>Still active</span> <strong translate="no">{{ $sumActive }}</strong></li>@endif
                        </ul>
                    </div>
                    <div class="ov-jobs__side" data-job-success-rate>
                        @if ($rate7 !== null)
                            <p class="ov-rate" data-tone="{{ $rate7Tone }}" translate="no">{{ $pct($rate7) }}</p>
                            <p class="ov-rate__cap">Success rate</p>
                            <p class="ov-rate__detail"><strong translate="no">{{ $sumSuccess }}</strong> <span>succeeded</span> · <strong translate="no">{{ $sumFailed }}</strong> <span>failed</span></p>
                        @else
                            <p class="ov-rate" translate="no">–</p>
                            <p class="ov-rate__cap">No finished runs in the last 7 days</p>
                        @endif
                    </div>
                </div>
                <table class="ov-sr" data-job-activity>
                    <caption>Job run activity, last 7 days</caption>
                    <thead><tr><th scope="col">Day</th><th scope="col">Succeeded</th><th scope="col">Failed</th><th scope="col">Active runs</th></tr></thead>
                    <tbody>
                        @foreach($jobTrend as $point)
                            <tr><th scope="row" translate="no">{{ $point['label'] }}</th><td translate="no">{{ $point['success'] }}</td><td translate="no">{{ $point['failed'] }}</td><td translate="no">{{ $point['active'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </x-ui.card>

            {{-- Security posture: the hardening score as a gauge, and the state of command signing. --}}
            <x-ui.card title="Security posture" data-security-card>
                <x-slot:actions>
                    @if ($canHardening)<x-ui.button variant="ghost" size="sm" :href="route('admin.security-hardening')">Open</x-ui.button>@endif
                </x-slot:actions>
                <div class="ov-sec">
                    <div class="ov-gauge" data-security-gauge>
                        <svg viewBox="0 0 220 128" aria-hidden="true" focusable="false">
                            <path class="ov-gauge__track" d="M20 112 A90 90 0 0 1 200 112" pathLength="100" />
                            @if ($securityScore > 0)
                                <path class="ov-gauge__val" data-tone="{{ $securityTone }}" d="M20 112 A90 90 0 0 1 200 112" pathLength="100" stroke-dasharray="{{ max(0, min(100, $securityScore)) }} 100" />
                            @endif
                        </svg>
                        <div class="ov-gauge__mid">
                            <span class="ov-gauge__num" translate="no">{{ $pct($securityScore) }}</span>
                            <span class="ov-pill" data-tone="{{ $securityTone }}">{{ $securityScore >= 85 ? 'Good' : 'Needs attention' }}</span>
                        </div>
                    </div>
                    <ul class="ov-facts">
                        <li>
                            <x-icon name="key-round" :size="18" />
                            <div>
                                <p class="ov-facts__t">Command signing</p>
                                <p class="ov-facts__d">@if ($metrics['last_key_rotation'])<span>Latest key:</span> <span translate="no">{{ \Illuminate\Support\Carbon::parse($metrics['last_key_rotation'])->locale(app()->getLocale())->isoFormat('ll') }}</span>@else<span>No key recorded</span>@endif</p>
                            </div>
                        </li>
                        <li>
                            <x-icon name="shield-check" :size="18" />
                            <div>
                                <p class="ov-facts__t"><span translate="no">{{ (int) ($metrics['replay_rejects'] ?? 0) }}</span> <span>replay attempts rejected</span></p>
                            </div>
                        </li>
                    </ul>
                </div>
            </x-ui.card>
        </div>

        <div class="ov-row ov-row--4">
            <x-ui.card :title="$attentionTitle" flush id="ov-attention" data-attention-card>
                @if($attention === [])
                    <x-ui.empty icon="circle-check" title="Nothing needs attention" text="No failed jobs, offline devices, pending enrollments or open warnings right now." />
                @else
                    @php $visibleAttention = array_slice($attention, 0, 3); $hiddenAttention = array_slice($attention, 3); @endphp
                    @foreach ([$visibleAttention, $hiddenAttention] as $part => $items)
                        @if ($items !== [])
                            @if ($part === 1)
                                <details class="ov-more" data-attention-more>
                                    <summary>Show {{ count($hiddenAttention) }} more</summary>
                            @endif
                            <ul class="ov-att" @if ($part === 0) data-needs-attention @endif>
                                @foreach($items as $item)
                                    <li>
                                        <span class="ov-att__icon" data-tone="{{ $item['tone'] }}"><x-icon :name="$item['icon']" :size="22" /></span>
                                        <div class="ov-att__text">
                                            <p class="ov-att__title">{{ $item['short'] }}</p>
                                            <p class="ov-att__desc">{{ $item['text'] }}</p>
                                        </div>
                                        @if($item['show'])
                                            <x-ui.button variant="secondary" size="sm" :href="$item['url']">{{ $item['link'] }}</x-ui.button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            @if ($part === 1)
                                </details>
                            @endif
                        @endif
                    @endforeach
                @endif
            </x-ui.card>

            <x-ui.card title="Quick actions" data-quick-actions>
                <div class="ov-quick">
                    @foreach($quick as $q)
                        <a class="ov-q" href="{{ $q['url'] }}">
                            <x-icon :name="$q['icon']" :size="22" />
                            <span>{{ $q['label'] }}</span>
                        </a>
                    @endforeach
                </div>
            </x-ui.card>

            @if ($systemHealth !== null)
                <x-ui.card title="System health" flush data-system-card>
                    @if ($systemHealth['rows'] === [])
                        <x-ui.empty icon="activity" title="No check yet" text="Run a health check to see the state of the server here.">
                            <x-ui.button variant="primary" :href="route('admin.health-check')">Run health check</x-ui.button>
                        </x-ui.empty>
                    @else
                        @php
                            // Problems stay in view; healthy and skipped checks fold away so the card stays short.
                            $healthProblems = array_values(array_filter($systemHealth['rows'], fn ($r) => in_array($r['status'], ['fail', 'warn'], true)));
                            $healthRest = array_values(array_filter($systemHealth['rows'], fn ($r) => ! in_array($r['status'], ['fail', 'warn'], true)));
                        @endphp
                        @if ($healthProblems === [])
                            <p class="ov-health-ok" data-system-ok><x-icon name="circle-check" :size="16" /> <span>No problem found in the last check.</span></p>
                        @endif
                        @foreach ([$healthProblems, $healthRest] as $part => $rows)
                            @if ($rows !== [])
                                @if ($part === 1)
                                    <details class="ov-more" data-system-more>
                                        <summary>Show {{ count($rows) }} more</summary>
                                @endif
                                <ul class="ds-list" @if ($part === 0) data-system-list @endif>
                                    @foreach ($rows as $row)
                                        @php [$hTone, $hIcon, $hWord] = match ($row['status']) { 'pass' => ['success', 'circle-check', 'Healthy'], 'warn' => ['warning', 'triangle-alert', 'Check'], 'fail' => ['danger', 'circle-x', 'Failed'], default => ['neutral', 'circle-dashed', 'Skipped'] }; @endphp
                                        <li>
                                            <span class="ov-ico" data-tone="{{ $hTone }}"><x-icon :name="$hIcon" :size="16" /></span>
                                            <div class="ov-row-main">
                                                <p class="ov-row-title">{{ $row['label'] }}</p>
                                                @if ($row['status'] !== 'pass' && ! empty($row['detail']))<p class="ov-row-meta">{{ $row['detail'] }}</p>@endif
                                            </div>
                                            <x-ui.badge :tone="$hTone" :icon="$hIcon" :label="$hWord" />
                                        </li>
                                    @endforeach
                                </ul>
                                @if ($part === 1)
                                    </details>
                                @endif
                            @endif
                        @endforeach
                        <div class="ov-foot"><a class="ov-more-link" href="{{ route('admin.health-check') }}">@if ($systemHealth['at'])<span>Last checked</span> <span translate="no">{{ $systemHealth['at']->diffForHumans() }}</span>@else<span>Open health check</span>@endif <x-icon name="arrow-right" :size="14" /></a></div>
                    @endif
                </x-ui.card>
            @endif

            @if ($power !== null)
                <x-ui.card title="Scheduled power" data-power-card>
                    @if ($power['total'] === 0)
                        <x-ui.empty icon="calendar-clock" title="No power schedules yet" text="Create a schedule to wake PCs before people arrive and shut them down when the day ends.">
                            @if($can('power.manage'))
                                <x-ui.button variant="primary" :href="route('admin.power.create')">Create schedule</x-ui.button>
                            @endif
                        </x-ui.empty>
                    @else
                        <div class="ov-pstats">
                            <div class="ov-pstat"><p class="ov-pstat__l">Active schedules</p><p class="ov-pstat__v" translate="no">{{ $power['active'] }}</p></div>
                            <div class="ov-pstat"><p class="ov-pstat__l">Targeted PCs</p><p class="ov-pstat__v" translate="no">{{ $power['pcs'] }}</p></div>
                            <div class="ov-pstat">
                                <p class="ov-pstat__l">Next action</p>
                                @if ($power['next'])
                                    <p class="ov-pstat__v ov-pstat__v--sm"><span>{{ $power['next']['action'] === 'wake' ? 'Wake' : 'Shut down' }}</span> <span>{{ $dayNames[$power['next']['day']] }}</span> <span translate="no">{{ $power['next']['time'] }}</span></p>
                                @else
                                    <p class="ov-pstat__v ov-pstat__v--sm">None planned</p>
                                @endif
                            </div>
                        </div>
                        <ul class="ds-list" style="margin: 0 -1.25rem" data-power-list>
                            @foreach ($power['list'] as $s)
                                <li>
                                    <div class="ov-row-main">
                                        <p class="ov-row-title"><a href="{{ route('admin.power.show', ['scheduleId' => $s['id']]) }}" translate="no">{{ $s['name'] }}</a></p>
                                        <p class="ov-row-meta">
                                            @if (count($s['days']) === 7)<span>Every day</span>@else @foreach ($s['days'] as $d)<span>{{ $dayNames[$d] ?? '' }}</span>@if (! $loop->last), @endif @endforeach @endif
                                            @if ($s['wake'])· <span>Wake</span> <span translate="no">{{ $s['wake'] }}</span>@endif
                                            @if ($s['shutdown'])· <span>Shut down</span> <span translate="no">{{ $s['shutdown'] }}</span>@endif
                                        </p>
                                    </div>
                                    <x-ui.badge :tone="$s['enabled'] ? 'success' : 'neutral'" :icon="$s['enabled'] ? 'circle-check' : 'circle-dashed'" :label="$s['enabled'] ? 'On' : 'Off'" />
                                </li>
                            @endforeach
                        </ul>
                        <div class="ov-foot" style="margin: auto -1.25rem -1.25rem"><a class="ov-more-link" href="{{ route('admin.power.index') }}"><span>View all schedules</span> <x-icon name="arrow-right" :size="14" /></a></div>
                    @endif
                </x-ui.card>
            @endif
        </div>

        <div class="ov-row ov-row--4 ov-row--even">
            <x-ui.card title="Recently active devices" flush data-recent-devices>
                @if($recent_devices->isEmpty())
                    <x-ui.empty icon="monitor" title="No devices yet" text="Enroll a computer to see it here.">
                        @if($can('devices.write'))
                            <x-ui.button variant="primary" icon="plus" :href="route('admin.enroll-devices')">Enroll devices</x-ui.button>
                        @endif
                    </x-ui.empty>
                @else
                    <div class="ov-table-box">
                        <table class="ov-table">
                            <thead><tr><th scope="col">Device name</th><th scope="col">OS version</th><th scope="col">Last seen</th><th scope="col">Status</th></tr></thead>
                            <tbody>
                                @foreach($recent_devices->take(6) as $device)
                                    @php [$tone, $text] = $statusBadge($device->presence()); @endphp
                                    <tr>
                                        <td><span class="ov-cell-ico"><x-icon name="monitor" :size="15" />@if($canDevices)<a href="{{ route('admin.devices.show', $device->id) }}" translate="no">{{ $device->hostname }}</a>@else<span translate="no">{{ $device->hostname }}</span>@endif</span></td>
                                        <td class="ov-nowrap" translate="no">{{ \Illuminate\Support\Str::of((string) ($device->os_name ?: $device->os_version))->replaceStart('Microsoft ', '')->limit(28) }}</td>
                                        <td class="ov-nowrap">{{ $device->last_seen_at ? $device->last_seen_at->diffForHumans() : 'Never' }}</td>
                                        <td><x-ui.badge :tone="$tone" :label="$text" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @if($canDevices)
                    <div class="ov-foot"><a class="ov-more-link" href="{{ route('admin.devices') }}"><span>View all devices</span> <x-icon name="arrow-right" :size="14" /></a></div>
                @endif
            </x-ui.card>

            <x-ui.card title="Latest job runs" flush data-latest-runs>
                @if($latestRuns === [])
                    <x-ui.empty icon="list-checks" title="No job runs yet" text="Runs appear here after a job is sent to a device." />
                @else
                    <div class="ov-table-box">
                        <table class="ov-table">
                            <thead><tr><th scope="col">Job name</th><th scope="col">Target device</th><th scope="col">Result</th><th scope="col">Completed</th></tr></thead>
                            <tbody>
                                @foreach(array_slice($latestRuns, 0, 6) as $run)
                                    @php [$tone, $text] = $statusBadge($run['status']); $rIcon = ['success' => 'circle-check', 'danger' => 'circle-x', 'info' => 'clock', 'warning' => 'triangle-alert'][$tone] ?? 'circle-dashed'; @endphp
                                    <tr>
                                        <td>
                                            @if($can('jobs.read') && $run['job_id'])<a href="{{ route('admin.jobs.show', ['jobId' => $run['job_id']]) }}">{{ $run['title'] }}</a>@else<span>{{ $run['title'] }}</span>@endif
                                            @if($run['detail'])<span class="ov-row-meta" style="display:block" translate="no">{{ \Illuminate\Support\Str::limit($run['detail'], 32) }}</span>@endif
                                        </td>
                                        <td class="ov-nowrap" translate="no">{{ $run['device'] ?? '–' }}</td>
                                        <td><span class="ov-result" data-tone="{{ $tone }}"><x-icon :name="$rIcon" :size="14" /> <span>{{ $text }}</span></span></td>
                                        <td class="ov-nowrap" translate="no">{{ $fmtDate($run['at']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @if($canJobs)
                    <div class="ov-foot"><a class="ov-more-link" href="{{ route('admin.jobs') }}"><span>View all job runs</span> <x-icon name="arrow-right" :size="14" /></a></div>
                @endif
            </x-ui.card>

            @if ($recentActivity !== null)
                <x-ui.card title="Recent activity" flush data-activity-card>
                    @if ($recentActivity === [])
                        <x-ui.empty icon="history" title="No activity yet" text="Changes made in DMS are recorded here." />
                    @else
                        <div class="ov-table-box">
                            <table class="ov-table" data-activity-list>
                                <thead><tr><th scope="col">Activity</th><th scope="col">Time</th></tr></thead>
                                <tbody>
                                    @foreach ($recentActivity as $ev)
                                        <tr>
                                            <td @if ($ev['actor'] !== null) title="{{ $ev['actor'] }}" @endif>
                                                <span class="ov-cell-ico" style="white-space:normal"><x-icon :name="$ev['icon']" :size="15" />
                                                    @if ($ev['label'] !== null)<span>{{ $ev['label'] }}</span>@else<span class="font-mono" translate="no">{{ $ev['action'] }}</span>@endif
                                                    @if (($ev['count'] ?? 1) > 1)<span class="ov-row-meta" style="margin:0" translate="no">×{{ $ev['count'] }}</span>@endif
                                                </span>
                                            </td>
                                            <td class="ov-nowrap" translate="no">{{ $fmtDate($ev['at']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    <div class="ov-foot"><a class="ov-more-link" href="{{ route('admin.audit') }}"><span>View activity history</span> <x-icon name="arrow-right" :size="14" /></a></div>
                </x-ui.card>
            @endif

            <x-ui.card title="Audit events" data-audit-card>
                <div class="ov-audit">
                    <x-icon name="clipboard-list" :size="44" />
                    <div>
                        <p class="ov-audit__n" translate="no">{{ (int) ($metrics['audit_events'] ?? 0) }}</p>
                        <p class="ov-audit__cap">Total audit events</p>
                    </div>
                </div>
                @if ($can('audit.read'))
                    <x-ui.button variant="secondary" :href="route('admin.audit')" class="w-full justify-center">View audit log</x-ui.button>
                @endif
            </x-ui.card>
        </div>
    </div>
</x-admin-layout>

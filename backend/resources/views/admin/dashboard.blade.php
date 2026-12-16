<x-admin-layout title="Overview" heading="Overview">
    @php
        // Real numbers only: everything below comes from the controller's counts and queries (see App\Services\Dashboard\OverviewPanels). No score or trend is invented here.
        $user = auth()->user();
        $can = fn (string $slug): bool => (bool) $user?->hasPermission($slug);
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
            $attention[] = ['tone' => 'danger', 'icon' => 'power', 'title' => 'Kill switch is on', 'text' => 'The kill switch is on: new commands are not being sent to devices.', 'url' => route('admin.settings'), 'link' => 'Review', 'show' => $can('jobs.write')];
        }
        if ($unsigned > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'key-round', 'title' => 'Devices without a signing key', 'text' => $unsigned.' device(s) have no request-signing key.', 'url' => '#device-auth-warning', 'link' => 'View details', 'show' => true];
        }
        if ($failedJobs7 > 0) {
            $attention[] = ['tone' => 'danger', 'icon' => 'circle-x', 'title' => 'Failed job runs', 'text' => $failedJobs7.' job run(s) failed in the last 7 days.', 'url' => route('admin.jobs', ['status' => 'failed']), 'link' => 'Open jobs', 'show' => $canJobs];
        }
        if ($nonCompliant > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'scroll-text', 'title' => 'Non-compliant results', 'text' => $nonCompliant.' compliance result(s) are non-compliant.', 'url' => route('admin.policies'), 'link' => 'Open policies', 'show' => $canPolicies];
        }
        if ((int) ($protectionErrors ?? 0) > 0) {
            $attention[] = ['tone' => 'danger', 'icon' => 'shield-alert', 'title' => 'Protection problems', 'text' => (int) $protectionErrors.' PC(s) report a protection error.', 'url' => route('admin.protection.overview'), 'link' => 'View details', 'show' => $can('protection.view')];
        }
        if ($pending > 0) {
            $attention[] = ['tone' => 'info', 'icon' => 'clock', 'title' => 'Waiting to enroll', 'text' => $pending.' device(s) are waiting to finish enrollment.', 'url' => $devicesUrl(['status' => 'pending']), 'link' => 'View devices', 'show' => $canDevices];
        }
        if ($offline > 0) {
            $attention[] = ['tone' => 'neutral', 'icon' => 'monitor', 'title' => 'Offline devices', 'text' => $offline.' enrolled device(s) have not checked in during the last '.$windowMinutes.' minutes.', 'url' => $devicesUrl(['status' => 'offline']), 'link' => 'View devices', 'show' => $canDevices];
        }
        if ($quarantined > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'lock', 'title' => 'Quarantined devices', 'text' => $quarantined.' device(s) are quarantined.', 'url' => $devicesUrl(['status' => 'quarantined']), 'link' => 'View devices', 'show' => $canDevices];
        }
        if ($retrying > 0) {
            $attention[] = ['tone' => 'warning', 'icon' => 'refresh-cw', 'title' => 'Runs waiting for a retry', 'text' => $retrying.' job run(s) are waiting for a retry.', 'url' => route('admin.jobs'), 'link' => 'Open jobs', 'show' => $canJobs];
        }
        if (is_array($health) && in_array($health['status'], ['failed', 'warning'], true)) {
            $attention[] = ['tone' => $health['status'] === 'failed' ? 'danger' : 'warning', 'icon' => 'heart-pulse', 'title' => 'Health check', 'text' => $health['status'] === 'failed' ? 'The last health check failed.' : 'The last health check found warnings.', 'url' => route('admin.health-check'), 'link' => 'Open health check', 'show' => $can('settings.manage')];
        }
        $attentionCount = count($attention);
        $attentionTitle = 'Needs attention ('.$attentionCount.')';

        $quick = array_values(array_filter([
            ['label' => 'Enroll devices', 'icon' => 'plus', 'url' => route('admin.enroll-devices'), 'show' => $can('devices.write'), 'primary' => true],
            ['label' => 'All devices', 'icon' => 'monitor', 'url' => route('admin.devices'), 'show' => $canDevices],
            ['label' => 'Create group', 'icon' => 'folder-plus', 'url' => route('admin.groups.create-page'), 'show' => $can('groups.write')],
            ['label' => 'Deploy software', 'icon' => 'package', 'url' => route('admin.packages'), 'show' => $can('packages.read') || $can('packages.write')],
            ['label' => 'Jobs', 'icon' => 'list-checks', 'url' => route('admin.jobs'), 'show' => $canJobs],
            ['label' => 'Policies', 'icon' => 'scroll-text', 'url' => route('admin.policies'), 'show' => $canPolicies],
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

        // ---- KPI tiles ------------------------------------------------------------------------------------------------------------
        $kpis = [
            ['key' => 'devices', 'label' => 'Devices', 'value' => $total, 'icon' => 'monitor', 'tone' => 'accent', 'url' => $canDevices ? $devicesUrl() : null,
                'sub' => $total === 0 ? 'No devices yet' : ($growth['new'] > 0 ? '+'.$growth['new'].' in the last '.$growth['days'].' days'.($growth['percent'] !== null ? ' ('.$localRate($growth['percent']).'%)' : '') : 'No new devices in the last '.$growth['days'].' days')],
            ['key' => 'online', 'label' => 'Online now', 'value' => $online, 'icon' => 'wifi', 'tone' => 'success', 'url' => $canDevices ? $devicesUrl(['status' => 'online']) : null,
                'sub' => $total > 0 ? $share($online, $total).'% of devices' : 'No devices yet'],
            ['key' => 'offline', 'label' => 'Offline', 'value' => $offline, 'icon' => 'circle-dashed', 'tone' => $offline > 0 ? 'warning' : 'neutral', 'url' => $canDevices ? $devicesUrl(['status' => 'offline']) : null,
                'sub' => $total > 0 ? $share($offline, $total).'% of devices' : 'No devices yet'],
            ['key' => 'pending', 'label' => 'Waiting to enroll', 'value' => $pending, 'icon' => 'clock', 'tone' => $pending > 0 ? 'info' : 'neutral', 'url' => $canDevices ? $devicesUrl(['status' => 'pending']) : null,
                'sub' => 'Pending enrollment'],
            ['key' => 'jobs', 'label' => 'Active jobs', 'value' => $activeJobs, 'icon' => 'list-checks', 'tone' => 'accent', 'url' => $canJobs ? route('admin.jobs') : null,
                'sub' => $runningJobs.' running'],
            ['key' => 'failed', 'label' => 'Failed job runs', 'value' => $failedJobs7, 'icon' => 'circle-x', 'tone' => $failedJobs7 > 0 ? 'danger' : 'success', 'url' => $canJobs ? route('admin.jobs', ['status' => 'failed']) : null,
                'sub' => 'Last 7 days'],
            ['key' => 'compliance', 'label' => 'Policy compliance', 'value' => $complianceRate !== null ? $localRate($complianceRate).'%' : 'No data', 'icon' => 'scroll-text',
                'tone' => $complianceRate === null ? 'neutral' : ($nonCompliant > 0 ? 'warning' : 'success'), 'url' => $canPolicies ? route('admin.policies') : null,
                'sub' => $complianceRate !== null ? $complianceCompliant.' of '.$complianceTotal.' results compliant' : 'No compliance results reported yet'],
            ['key' => 'security', 'label' => 'Security score', 'value' => $securityScore.'%', 'icon' => 'shield-check', 'tone' => $securityTone, 'url' => route('admin.security-hardening'),
                'sub' => $securityScore >= 85 ? 'Good' : 'Needs attention'],
        ];

        $kpiColor = ['accent' => 'blue', 'success' => 'green', 'warning' => 'orange', 'danger' => 'red', 'info' => 'purple', 'neutral' => 'slate'];
        foreach ($kpis as $i => $k) {
            $kpis[$i]['c'] = match (true) {
                $k['key'] === 'jobs' => 'indigo',
                $k['key'] === 'pending' => 'purple',
                $k['key'] === 'compliance' && $k['tone'] === 'success' => 'teal',
                default => $kpiColor[$k['tone']] ?? 'blue',
            };
        }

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

        // ---- Job run activity: stacked columns (succeeded under failed), one per day -------------------------------------------------
        $jobMax = max(1, (int) $jobTrend->max(fn ($p) => (int) $p['success'] + (int) $p['failed']));
        $jobNice = $jobMax <= 4 ? $jobMax : (int) (ceil($jobMax / (10 ** max(0, strlen((string) $jobMax) - 1))) * (10 ** max(0, strlen((string) $jobMax) - 1)));
        $chartW = 640; $chartH = 260; $plotL = 34; $plotR = 630; $baseY = 222; $plotH = 180;
        $step = ($plotR - $plotL) / max(1, $jobTrend->count());
        $barW = 34;
        $sumSuccess = (int) $jobTrend->sum('success'); $sumFailed = (int) $jobTrend->sum('failed'); $sumActive = (int) $jobTrend->sum('active');
        // A column segment as a path: 4px rounded at the top when it is the top segment, square at the baseline.
        $segment = function (float $x, float $yTop, float $h, bool $round): string {
            $r = $round ? min(4.0, $h / 2) : 0.0;
            $x2 = $x + 34;
            $yb = $yTop + $h;
            return sprintf('M%.2f %.2f L%.2f %.2f Q%.2f %.2f %.2f %.2f L%.2f %.2f Q%.2f %.2f %.2f %.2f L%.2f %.2f Z', $x, $yb, $x, $yTop + $r, $x, $yTop, $x + $r, $yTop, $x2 - $r, $yTop, $x2, $yTop, $x2, $yTop + $r, $x2, $yb);
        };

        $brand = $branding ?? ['name' => '', 'logo_url' => ''];
    @endphp

    <style>
        .ov { --ov-good: #0aac23; --ov-warn: #fbb315; --ov-crit: #dc3c3d; --ov-info: #257de0; --ov-neutral: #7b8798; --ov-bar: #257de0; --ov-ok-text: #006c10; --ov-grid: #e7e7e7; --ov-axis: #c2c2c2; display: grid; gap: 1rem; min-width: 0; }
        html[data-theme="dark"] .ov { --ov-good: #0aac23; --ov-info: #338ced; --ov-neutral: #8896ab; --ov-bar: #338ced; --ov-ok-text: #53c556; --ov-grid: #303030; --ov-axis: #474747; }
        .ov > * { min-width: 0; }
        .ov-sr { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        /* Hero: the same look as the energy card of Power schedules (soft accent glow, a solid icon tile, a big number, fact pills, art). */
        .ov-hero { position: relative; overflow: hidden; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-xl); box-shadow: var(--ds-shadow);
            background: radial-gradient(120% 140% at 100% 0%, color-mix(in srgb, var(--ds-accent) 16%, transparent) 0%, transparent 55%), linear-gradient(120deg, var(--ds-surface) 40%, color-mix(in srgb, var(--ds-accent) 7%, var(--ds-surface)) 100%); }
        .ov-hero__grid { display: grid; gap: 1.25rem; padding: 1.25rem 1.5rem; align-items: center; }
        @media (min-width: 1280px) { .ov-hero__grid { grid-template-columns: minmax(0, 1fr) 17rem; } }
        .ov-hero__icon { display: flex; flex: none; align-items: center; justify-content: center; width: 3.5rem; height: 3.5rem; border-radius: 1rem; color: #fff;
            background: linear-gradient(135deg, color-mix(in srgb, var(--ds-accent) 65%, #fff), var(--ds-accent-strong)); box-shadow: 0 6px 16px -6px color-mix(in srgb, var(--ds-accent) 70%, transparent); }
        .ov-hero__logo { flex: none; width: 3.5rem; height: 3.5rem; padding: .35rem; border-radius: 1rem; object-fit: contain; background: #fff; border: 1px solid var(--ds-border); }
        .ov-hero__name { margin: 0; font-size: 1rem; font-weight: 600; color: var(--ds-text); overflow-wrap: anywhere; }
        .ov-hero__value { margin: .15rem 0 0; font-size: 2.25rem; line-height: 1.1; font-weight: 700; font-variant-numeric: tabular-nums; color: var(--ds-text-2); }
        .ov-hero__value[data-tone="success"] { color: #16a34a; }
        html[data-theme="dark"] .ov-hero__value[data-tone="success"] { color: #4ade80; }
        .ov-hero__unit { font-size: 1.375rem; font-weight: 600; color: var(--ds-text-2); }
        .ov-hero__cap { margin: 0; font-size: .875rem; font-weight: 500; color: var(--ds-text-2); }
        .ov-hero__status { display: inline-flex; align-items: center; gap: .5rem; margin-top: .9rem; padding: .45rem .8rem; border-radius: .6rem; font-size: .875rem; font-weight: 600; text-decoration: none; border: 1px solid; }
        .ov-hero__status[data-tone="success"] { color: var(--ds-success-fg); background: var(--ds-success-bg); border-color: var(--ds-success-bd); }
        .ov-hero__status[data-tone="warning"] { color: var(--ds-warning-fg); background: var(--ds-warning-bg); border-color: var(--ds-warning-bd); }
        .ov-hero__status[data-tone="danger"] { color: var(--ds-danger-fg); background: var(--ds-danger-bg); border-color: var(--ds-danger-bd); }
        a.ov-hero__status:hover { filter: brightness(.97); }
        .ov-hero__facts { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .75rem; }
        .ov-fact { display: inline-flex; align-items: center; gap: .45rem; padding: .4rem .75rem; border-radius: .6rem; font-size: .8125rem; color: var(--ds-text);
            background: color-mix(in srgb, var(--ds-accent) 9%, var(--ds-surface)); border: 1px solid color-mix(in srgb, var(--ds-accent) 18%, transparent); }
        .ov-fact .ds-icon { color: var(--ds-accent-text); flex: none; }
        .ov-fact strong { font-weight: 700; font-variant-numeric: tabular-nums; }
        .ov-hero__art { display: none; width: 100%; max-width: 17rem; height: auto; }
        @media (min-width: 1280px) { .ov-hero__art { display: block; } }

        .ov-kpis { display: grid; gap: 0.75rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
        @media (min-width: 720px) { .ov-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
        @media (min-width: 1800px) { .ov-kpis { grid-template-columns: repeat(8, minmax(0, 1fr)); } }
        .ov-kpi { --t: #2563eb; position: relative; display: flex; align-items: flex-start; gap: .9rem; min-width: 0; padding: 1.1rem 1.2rem; text-decoration: none; color: inherit;
            border: 1px solid color-mix(in srgb, var(--t) 22%, var(--ds-border)); border-left: 4px solid var(--t); border-radius: var(--ds-radius-xl); box-shadow: var(--ds-shadow);
            background: linear-gradient(135deg, color-mix(in srgb, var(--t) 11%, var(--ds-surface)) 0%, var(--ds-surface) 85%); transition: transform .15s ease, box-shadow .15s ease; }
        .ov-kpi[data-c="green"] { --t: #16a34a; } .ov-kpi[data-c="purple"] { --t: #7c3aed; } .ov-kpi[data-c="orange"] { --t: #ea580c; }
        .ov-kpi[data-c="red"] { --t: #dc2626; } .ov-kpi[data-c="teal"] { --t: #0d9488; } .ov-kpi[data-c="indigo"] { --t: #4f46e5; } .ov-kpi[data-c="slate"] { --t: #64748b; }
        a.ov-kpi:hover { transform: translateY(-2px); box-shadow: var(--ds-shadow-hover, var(--ds-shadow)); }
        a.ov-kpi:focus-visible, .ov-q:focus-visible, .ov-legend a:focus-visible, a.ov-hero__status:focus-visible { outline: 2px solid var(--ds-focus); outline-offset: 2px; }
        .ov-kpi .ov-tint { flex: none; display: flex; align-items: center; justify-content: center; width: 2.9rem; height: 2.9rem; border: 0; border-radius: .85rem; color: var(--t); background: color-mix(in srgb, var(--t) 14%, var(--ds-surface)); }
        html[data-theme="dark"] .ov-kpi .ov-tint { color: color-mix(in srgb, var(--t) 65%, #fff); }
        .ov-tint { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 2.5rem; height: 2.5rem; border-radius: var(--ds-radius-sm); }
        .ov-kpi__body { display: flex; flex-direction: column; min-width: 0; }
        .ov-kpi__label { font-size: .875rem; font-weight: 600; color: var(--ds-text); }
        .ov-kpi__value { margin-top: .15rem; font-size: 1.75rem; line-height: 1.15; font-weight: 700; color: var(--ds-text); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .ov-kpi__sub { margin-top: .2rem; font-size: .8125rem; color: var(--ds-text-2); }

        /* Cards: rounder, with the title icon in a soft colored square (each card has its own tint). */
        .ov .ds-card { --t: var(--ds-accent); border-radius: var(--ds-radius-xl); box-shadow: var(--ds-shadow); }
        .ov .ds-card[data-tint="blue"] { --t: #2563eb; } .ov .ds-card[data-tint="green"] { --t: #16a34a; } .ov .ds-card[data-tint="purple"] { --t: #7c3aed; }
        .ov .ds-card[data-tint="orange"] { --t: #ea580c; } .ov .ds-card[data-tint="red"] { --t: #dc2626; } .ov .ds-card[data-tint="teal"] { --t: #0d9488; }
        .ov .ds-card[data-tint="indigo"] { --t: #4f46e5; } .ov .ds-card[data-tint="slate"] { --t: #64748b; }
        .ov .ds-card__title { display: flex; align-items: center; gap: .75rem; font-size: 1.0625rem; }
        .ov .ds-card__title > .ds-icon { flex: none; box-sizing: content-box; width: 20px; height: 20px; padding: .55rem; border-radius: .8rem; color: var(--t); background: color-mix(in srgb, var(--t) 13%, var(--ds-surface)); }
        html[data-theme="dark"] .ov .ds-card__title > .ds-icon { color: color-mix(in srgb, var(--t) 65%, #fff); }
        .ov .ds-card__title + .ds-card__desc { padding-left: 3.1rem; }

        .ov-grid-2 { display: grid; gap: 1rem; grid-template-columns: 1fr; }
        @media (min-width: 1100px) { .ov-grid-2 { grid-template-columns: minmax(0, 1.35fr) minmax(0, 1fr); } }
        .ov-grid-3 { display: grid; gap: 1rem; grid-template-columns: 1fr; }
        @media (min-width: 1000px) { .ov-grid-3 { grid-template-columns: repeat(auto-fit, minmax(19rem, 1fr)); } }
        .ov-card-fill { height: 100%; }

        .ov-att { list-style: none; margin: 0; padding: 0; }
        .ov-att > li { display: flex; align-items: center; gap: 0.75rem; padding: 0.75rem 1.25rem; border-bottom: 1px solid var(--ds-border); }
        .ov-att > li:last-child { border-bottom: 0; }
        .ov-att__text { min-width: 0; flex: 1 1 auto; }
        .ov-att__title { margin: 0; font-size: 0.875rem; font-weight: 650; color: var(--ds-text); }
        .ov-att__desc { margin: 0.125rem 0 0; font-size: 0.8125rem; color: var(--ds-text-2); }
        .ov-more > summary { cursor: pointer; padding: 0.625rem 1.25rem; font-size: 0.8125rem; font-weight: 600; color: var(--ds-accent-text); border-top: 1px solid var(--ds-border); }

        .ov-quick { display: grid; gap: 0.625rem; grid-template-columns: repeat(auto-fill, minmax(8rem, 1fr)); }
        .ov-q { --t: #2563eb; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .55rem; padding: .9rem .5rem; min-height: 6rem; text-align: center; text-decoration: none; font-size: .8125rem; font-weight: 600; line-height: 1.25; color: var(--ds-text);
            background: linear-gradient(160deg, color-mix(in srgb, var(--t) 7%, var(--ds-surface)) 0%, var(--ds-surface) 80%); border: 1px solid color-mix(in srgb, var(--t) 18%, var(--ds-border)); border-radius: var(--ds-radius-lg, var(--ds-radius)); transition: transform .15s ease, box-shadow .15s ease; }
        .ov-q:nth-child(6n+2) { --t: #16a34a; } .ov-q:nth-child(6n+3) { --t: #7c3aed; } .ov-q:nth-child(6n+4) { --t: #ea580c; } .ov-q:nth-child(6n+5) { --t: #0d9488; } .ov-q:nth-child(6n) { --t: #4f46e5; }
        .ov-q:hover { transform: translateY(-2px); box-shadow: var(--ds-shadow-hover, var(--ds-shadow)); }
        .ov-q__ico { display: flex; align-items: center; justify-content: center; width: 2.6rem; height: 2.6rem; border-radius: 999px; color: var(--t); background: color-mix(in srgb, var(--t) 14%, var(--ds-surface)); }
        html[data-theme="dark"] .ov-q__ico { color: color-mix(in srgb, var(--t) 65%, #fff); }
        .ov-q[data-primary] { background: linear-gradient(135deg, color-mix(in srgb, var(--ds-accent) 80%, #fff), var(--ds-accent-strong)); border-color: transparent; color: var(--ds-on-accent); box-shadow: 0 6px 16px -8px color-mix(in srgb, var(--ds-accent) 80%, transparent); }
        .ov-q[data-primary] .ov-q__ico { color: var(--ds-on-accent); background: rgb(255 255 255 / .18); }

        .ov-donut { display: flex; flex-wrap: wrap; align-items: center; gap: 1.25rem; }
        .ov-donut__ring { position: relative; flex: none; width: 11.5rem; height: 11.5rem; }
        .ov-donut__ring svg { width: 100%; height: 100%; display: block; transform: rotate(-90deg); }
        .ov-donut__ring circle { fill: none; stroke-width: 22; }
        .ov-donut__track { stroke: var(--ds-border); }
        .ov-seg[data-k="online"] { stroke: var(--ov-good); }
        .ov-seg[data-k="noncompliant"] { stroke: var(--ov-warn); }
        .ov-seg[data-k="offline"] { stroke: var(--ov-neutral); }
        .ov-seg[data-k="pending"] { stroke: var(--ov-info); }
        .ov-seg[data-k="quarantined"] { stroke: var(--ov-crit); }
        .ov-donut__mid { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; }
        .ov-donut__num { font-size: 1.75rem; font-weight: 700; line-height: 1.1; color: var(--ds-text); }
        .ov-donut__cap { font-size: 0.75rem; color: var(--ds-muted); }
        .ov-legend { list-style: none; margin: 0; padding: 0; flex: 1 1 11rem; min-width: 0; }
        .ov-legend li { border-bottom: 1px solid var(--ds-border); }
        .ov-legend li:last-child { border-bottom: 0; }
        .ov-legend__row { display: flex; align-items: center; gap: 0.5rem; padding: 0.4rem 0.25rem; font-size: 0.8125rem; color: var(--ds-text); text-decoration: none; border-radius: var(--ds-radius-sm); }
        a.ov-legend__row:hover { background: var(--ds-hover); }
        .ov-dot { flex: none; width: 0.625rem; height: 0.625rem; border-radius: 50%; background: var(--ov-neutral); }
        .ov-dot[data-k="online"] { background: var(--ov-good); } .ov-dot[data-k="noncompliant"] { background: var(--ov-warn); }
        .ov-dot[data-k="pending"] { background: var(--ov-info); } .ov-dot[data-k="quarantined"] { background: var(--ov-crit); }
        .ov-legend__name { flex: 1 1 auto; min-width: 0; }
        .ov-legend__n { font-weight: 650; }
        .ov-legend__p { min-width: 3.25rem; text-align: right; color: var(--ds-muted); }
        .ov-scope { display: flex; align-items: center; gap: 0.5rem; margin: 0; }

        .ov-chart { width: 100%; height: auto; display: block; }
        .ov-chart text { font-family: var(--ds-font); fill: var(--ds-text-2); font-size: 17px; }
        .ov-chart .ov-val { fill: var(--ds-text); font-weight: 650; }
        .ov-chart .ov-zero { fill: var(--ds-muted); }
        .ov-chart .ov-gridline { stroke: var(--ov-grid); stroke-width: 1; }
        .ov-chart .ov-axisline { stroke: var(--ov-axis); stroke-width: 1; }
        .ov-s-ok { fill: var(--ov-good); } .ov-s-fail { fill: var(--ov-crit); }
        .ov-key { display: flex; flex-wrap: wrap; gap: 0.25rem 1rem; margin: 0.5rem 0 0; padding: 0; list-style: none; font-size: 0.8125rem; color: var(--ds-text); }
        .ov-key li { display: inline-flex; align-items: center; gap: 0.4rem; }
        .ov-key .ov-dot { border-radius: 2px; }

        .ov-sub { margin: 0.125rem 0 0; font-size: 0.8125rem; color: var(--ds-text-2); }
        .ov-ico { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 2rem; height: 2rem; border-radius: 50%; background: var(--ds-surface-2); border: 1px solid var(--ds-border); color: var(--ds-text-2); }
        .ov-ico[data-tone="success"] { background: var(--ds-success-bg); border-color: var(--ds-success-bd); color: var(--ds-success-fg); }
        .ov-ico[data-tone="warning"] { background: var(--ds-warning-bg); border-color: var(--ds-warning-bd); color: var(--ds-warning-fg); }
        .ov-ico[data-tone="danger"] { background: var(--ds-danger-bg); border-color: var(--ds-danger-bd); color: var(--ds-danger-fg); }
        .ov-ico[data-tone="info"] { background: var(--ds-info-bg); border-color: var(--ds-info-bd); color: var(--ds-info-fg); }
        .ov-row-main { min-width: 0; flex: 1 1 auto; }
        .ov-row-title { margin: 0; font-size: 0.875rem; font-weight: 600; color: var(--ds-text); overflow-wrap: anywhere; }
        .ov-row-title a { color: inherit; text-decoration: none; } .ov-row-title a:hover { text-decoration: underline; }
        .ov-row-meta { margin: 0.125rem 0 0; font-size: 0.75rem; color: var(--ds-muted); overflow-wrap: anywhere; }
        .ov-pstats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0.5rem; margin-bottom: 0.75rem; }
        .ov-pstat { padding: 0.5rem 0.625rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface-2); min-width: 0; }
        .ov-pstat__l { margin: 0; font-size: 0.6875rem; color: var(--ds-muted); }
        .ov-pstat__v { margin: 0.125rem 0 0; font-size: 1rem; font-weight: 700; color: var(--ds-text); overflow-wrap: anywhere; }
        .ov-pstat__v--sm { font-size: 0.8125rem; }
        .ov-card-body-list { padding: 0; }
    </style>

    <div class="ov" data-overview>
        <x-ui.page-header title="Overview" description="Fleet status at a glance" help="Fleet status at a glance: what is online, what needs attention and where to go next. Every number on this page is live." icon="layout-dashboard" />

        {{-- Hero: the organization (Settings > Branding), how many PCs are online now, whether anything needs attention, a few facts. --}}
        <section class="ov-hero" aria-label="Organization" data-overview-hero data-overview-banner>
            <div class="ov-hero__grid">
                <div class="min-w-0">
                    <div class="flex items-start gap-4">
                        @if (($brand['logo_url'] ?? '') !== '')
                            <img class="ov-hero__logo" src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}">
                        @else
                            <span class="ov-hero__icon"><x-icon name="building-2" :size="30" /></span>
                        @endif
                        <div class="min-w-0">
                            <h2 class="ov-hero__name" translate="no">{{ $brand['name'] }}</h2>
                            <p class="ov-hero__value" data-tone="{{ $online > 0 ? 'success' : 'neutral' }}"><span translate="no">{{ $online }}</span> <span class="ov-hero__unit" translate="no">/ {{ $total }}</span></p>
                            <p class="ov-hero__cap">PCs online now</p>
                        </div>
                    </div>
                    @php
                        $worst = collect($attention)->pluck('tone');
                        $heroTone = $worst->contains('danger') ? 'danger' : ($worst->isNotEmpty() ? 'warning' : 'success');
                        $heroCount = $worst->count();
                    @endphp
                    @if ($heroCount === 0)
                        <p class="ov-hero__status" data-tone="success" data-hero-status><x-icon name="circle-check" :size="16" /> <span>Nothing needs attention right now.</span></p>
                    @else
                        <a class="ov-hero__status" data-tone="{{ $heroTone }}" href="#ov-attention" data-hero-status><x-icon name="triangle-alert" :size="16" /> <span>{{ $heroCount }} item(s) need attention.</span></a>
                    @endif
                    <div class="ov-hero__facts">
                        <span class="ov-fact"><x-icon name="monitor" :size="16" /> @if ($total > 0)<strong translate="no">{{ $total }}</strong> <span>{{ $total === 1 ? 'device managed' : 'devices managed' }}</span>@else<span>No devices yet</span>@endif</span>
                        @if ($complianceRate !== null)
                            <span class="ov-fact"><x-icon name="scroll-text" :size="16" /> <span>Policy compliance</span> <strong translate="no">{{ $localRate($complianceRate) }}%</strong></span>
                        @endif
                        <span class="ov-fact"><x-icon name="shield-check" :size="16" /> <span>Security score</span> <strong translate="no">{{ $securityScore }}%</strong></span>
                    </div>
                </div>
                <svg class="ov-hero__art" viewBox="0 0 260 170" aria-hidden="true" focusable="false">
                    <defs>
                        <linearGradient id="ov-screen" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3b82f6" /><stop offset="1" stop-color="#1d4ed8" /></linearGradient>
                        <linearGradient id="ov-screen2" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#2dd4bf" /><stop offset="1" stop-color="#0d9488" /></linearGradient>
                        <linearGradient id="ov-ok" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#4ade80" /><stop offset="1" stop-color="#16a34a" /></linearGradient>
                    </defs>
                    <ellipse cx="130" cy="156" rx="114" ry="9" fill="#1e3a8a" opacity=".08" />
                    <path d="M72 62 C54 62 49 70 49 80" fill="none" stroke="#93c5fd" stroke-width="2" stroke-dasharray="3 4" stroke-linecap="round" />
                    <path d="M192 62 C212 62 222 66 222 74" fill="none" stroke="#93c5fd" stroke-width="2" stroke-dasharray="3 4" stroke-linecap="round" />
                    <rect x="72" y="18" width="120" height="84" rx="8" fill="#1e293b" />
                    <rect x="79" y="25" width="106" height="70" rx="4" fill="url(#ov-screen)" />
                    <path d="M121 102 h22 l4 18 h-30z" fill="#94a3b8" />
                    <rect x="106" y="119" width="52" height="6" rx="3" fill="#cbd5e1" />
                    <path d="M132 35 l18 6 v13 c0 12-8 20-18 25 c-10-5-18-13-18-25 v-13z" fill="#fff" opacity=".95" />
                    <path d="M124 57 l6 6 l11-12" fill="none" stroke="#2563eb" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" />
                    <rect x="18" y="80" width="62" height="42" rx="4" fill="#334155" />
                    <rect x="22" y="84" width="54" height="34" rx="2" fill="url(#ov-screen2)" />
                    <rect x="30" y="104" width="6" height="8" rx="1" fill="#fff" opacity=".9" />
                    <rect x="40" y="98" width="6" height="14" rx="1" fill="#fff" opacity=".9" />
                    <rect x="50" y="92" width="6" height="20" rx="1" fill="#fff" opacity=".9" />
                    <rect x="60" y="100" width="6" height="12" rx="1" fill="#fff" opacity=".9" />
                    <path d="M10 122 h78 l-6 9 a4 4 0 0 1-3 2 H19 a4 4 0 0 1-3-2z" fill="#cbd5e1" />
                    <rect x="206" y="74" width="34" height="64" rx="6" fill="#334155" />
                    <circle cx="223" cy="88" r="3.5" fill="#4ade80" />
                    <rect x="213" y="100" width="20" height="3" rx="1.5" fill="#64748b" />
                    <rect x="213" y="108" width="20" height="3" rx="1.5" fill="#64748b" />
                    <rect x="213" y="116" width="20" height="3" rx="1.5" fill="#64748b" />
                    <circle cx="192" cy="20" r="13" fill="url(#ov-ok)" />
                    <path d="M186 20 l4 4 l8-8" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
                    <circle cx="60" cy="30" r="3" fill="#fbbf24" />
                    <circle cx="240" cy="44" r="2.5" fill="#fbbf24" />
                    <circle cx="36" cy="58" r="2" fill="#93c5fd" />
                </svg>
            </div>
        </section>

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
                <{{ $tag }} @if ($k['url']) href="{{ $k['url'] }}" @endif class="ov-kpi" data-kpi="{{ $k['key'] }}" data-tone="{{ $k['tone'] }}" data-c="{{ $k['c'] }}">
                    <span class="ov-tint" data-tone="{{ $k['tone'] }}"><x-icon :name="$k['icon']" :size="20" /></span>
                    <span class="ov-kpi__body">
                        <span class="ov-kpi__label">{{ $k['label'] }}</span>
                        <span class="ov-kpi__value" translate="no">{{ $k['value'] }}</span>
                        <span class="ov-kpi__sub">{{ $k['sub'] }}</span>
                    </span>
                </{{ $tag }}>
            @endforeach
        </section>

        <div class="ov-grid-2">
            <x-ui.card :title="$attentionTitle" icon="triangle-alert" description="Only things that are true right now." flush id="ov-attention" data-tint="orange" data-attention-card>
                @if($attention === [])
                    <x-ui.empty icon="circle-check" title="Nothing needs attention" text="No failed jobs, offline devices, pending enrollments or open warnings right now." />
                @else
                    @php $visibleAttention = array_slice($attention, 0, 5); $hiddenAttention = array_slice($attention, 5); @endphp
                    @foreach ([$visibleAttention, $hiddenAttention] as $part => $items)
                        @if ($items !== [])
                            @if ($part === 1)
                                <details class="ov-more" data-attention-more>
                                    <summary>Show {{ count($hiddenAttention) }} more</summary>
                            @endif
                            <ul class="ov-att" @if ($part === 0) data-needs-attention @endif>
                                @foreach($items as $item)
                                    <li>
                                        <span class="ov-ico" data-tone="{{ $item['tone'] }}"><x-icon :name="$item['icon']" :size="16" /></span>
                                        <div class="ov-att__text">
                                            <p class="ov-att__title">{{ $item['title'] }}</p>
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

            <x-ui.card title="Quick actions" icon="zap" data-tint="blue" data-quick-actions>
                <div class="ov-quick">
                    @foreach($quick as $q)
                        <a class="ov-q" href="{{ $q['url'] }}" @if (! empty($q['primary'])) data-primary @endif>
                            <span class="ov-q__ico"><x-icon :name="$q['icon']" :size="22" /></span>
                            <span>{{ $q['label'] }}</span>
                        </a>
                    @endforeach
                </div>
            </x-ui.card>
        </div>

        <div class="ov-grid-3">
            {{-- Device health and compliance: every device is counted once; the total is in the middle. --}}
            <x-ui.card title="Device health and compliance" icon="heart-pulse" data-tint="green" data-health-card>
                <x-slot:actions>
                    <form method="get" action="{{ route('admin.dashboard') }}" class="ov-scope">
                        <select name="scope" class="ds-select" aria-label="Device scope" title="Device scope" onchange="this.form.submit()">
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
                        <div class="ov-donut__ring">
                            <svg viewBox="0 0 160 160" aria-hidden="true" focusable="false">
                                <circle class="ov-donut__track" cx="80" cy="80" r="{{ $ringR }}" />
                                @foreach ($ringSegments as $seg)
                                    <circle class="ov-seg" data-k="{{ $seg['key'] }}" cx="80" cy="80" r="{{ $ringR }}" stroke-dasharray="{{ round($seg['len'], 2) }} {{ round($ringC - $seg['len'], 2) }}" stroke-dashoffset="{{ round(-$seg['offset'], 2) }}" />
                                @endforeach
                            </svg>
                            <div class="ov-donut__mid"><span class="ov-donut__num" translate="no">{{ $dhTotal }}</span><span class="ov-donut__cap">{{ $dhTotal === 1 ? 'device' : 'devices' }}</span></div>
                        </div>
                        <ul class="ov-legend" aria-label="Device states" data-health-legend>
                            @foreach ($dhRows as $r)
                                @if ($r['count'] > 0 || in_array($r['key'], ['online', 'noncompliant', 'offline'], true))
                                    <li>
                                        @php $tag = (! $scoped && $canDevices && $r['count'] > 0) ? 'a' : 'div'; @endphp
                                        <{{ $tag }} class="ov-legend__row" @if ($tag === 'a') href="{{ $devicesUrl(['status' => $r['status']]) }}" @endif data-legend="{{ $r['key'] }}">
                                            <span class="ov-dot" data-k="{{ $r['key'] }}"></span>
                                            <span class="ov-legend__name">{{ $r['label'] }}</span>
                                            <span class="ov-legend__n" translate="no">{{ $r['count'] }}</span>
                                            <span class="ov-legend__p" translate="no">{{ $share($r['count'], $dhTotal) }}%</span>
                                        </{{ $tag }}>
                                    </li>
                                @endif
                            @endforeach
                        </ul>
                    </div>
                    @if ($scoped)
                        <p class="ds-help" style="margin-top:.75rem"><span>Showing the members of the group</span> <span translate="no">{{ $scopeGroup->name }}</span>.</p>
                    @endif
                    <table class="ov-sr" data-health-table>
                        <caption>Device health and compliance</caption>
                        <thead><tr><th scope="col">State</th><th scope="col">Devices</th></tr></thead>
                        <tbody>
                            @foreach ($dhRows as $r)
                                <tr><th scope="row">{{ $r['label'] }}</th><td translate="no">{{ $r['count'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </x-ui.card>

            {{-- Job run activity: stacked columns per day, succeeded under failed, with the day's total on top. --}}
            <x-ui.card title="Job run activity" description="Last 7 days" icon="chart-no-axes-column" data-tint="indigo" data-job-activity-card>
                <x-slot:actions>
                    @if($canJobs)
                        <x-ui.button variant="ghost" size="sm" :href="route('admin.jobs')">View jobs</x-ui.button>
                    @endif
                </x-slot:actions>
                <svg class="ov-chart" viewBox="0 0 {{ $chartW }} {{ $chartH }}" aria-hidden="true" focusable="false" data-job-chart>
                    <line class="ov-gridline" x1="{{ $plotL }}" x2="{{ $plotR }}" y1="{{ $baseY - $plotH }}" y2="{{ $baseY - $plotH }}" />
                    <text x="{{ $plotL - 6 }}" y="{{ $baseY - $plotH + 4 }}" text-anchor="end" translate="no">{{ $jobNice }}</text>
                    <text x="{{ $plotL - 6 }}" y="{{ $baseY + 4 }}" text-anchor="end" translate="no">0</text>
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
                        @endphp
                        @if ($ok > 0)<path class="ov-s-ok" d="{{ $segment($x, $yOkTop, $hOk, $bad === 0) }}" />@endif
                        @if ($bad > 0)<path class="ov-s-fail" d="{{ $segment($x, $yBadTop, $hBad, true) }}" />@endif
                        @if ($sum > 0)
                            <text class="ov-val" x="{{ round($cx, 2) }}" y="{{ round($topY - 6, 2) }}" text-anchor="middle" translate="no">{{ $sum }}</text>
                        @else
                            <text class="ov-zero" x="{{ round($cx, 2) }}" y="{{ $baseY - 6 }}" text-anchor="middle" translate="no">0</text>
                        @endif
                        <text x="{{ round($cx, 2) }}" y="{{ $baseY + 18 }}" text-anchor="middle" translate="no">{{ $point['label'] }}</text>
                    @endforeach
                    <line class="ov-axisline" x1="{{ $plotL }}" x2="{{ $plotR }}" y1="{{ $baseY }}" y2="{{ $baseY }}" />
                </svg>
                <ul class="ov-key" aria-label="Legend">
                    <li><span class="ov-dot" style="background: var(--ov-good)"></span><span>Succeeded</span> <strong translate="no">{{ $sumSuccess }}</strong></li>
                    <li><span class="ov-dot" style="background: var(--ov-crit)"></span><span>Failed</span> <strong translate="no">{{ $sumFailed }}</strong></li>
                    @if ($sumActive > 0)<li><span>Still active</span> <strong translate="no">{{ $sumActive }}</strong></li>@endif
                </ul>
                @if (($metrics['job_success_rate'] ?? null) !== null)
                    <p class="ov-row-meta" data-job-success-rate>Success rate {{ $localRate($metrics['job_success_rate']) }}% of finished runs</p>
                @endif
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
        </div>

        <div class="ov-grid-3">
            @if ($recentActivity !== null)
                <x-ui.card title="Recent activity" icon="history" flush data-tint="purple" data-activity-card>
                    <x-slot:actions>
                        <x-ui.button variant="ghost" size="sm" :href="route('admin.audit')">View all</x-ui.button>
                    </x-slot:actions>
                    @if ($recentActivity === [])
                        <x-ui.empty icon="history" title="No activity yet" text="Changes made in DMS are recorded here." />
                    @else
                        <ul class="ds-list" data-activity-list>
                            @foreach ($recentActivity as $ev)
                                <li>
                                    <span class="ov-ico"><x-icon :name="$ev['icon']" :size="16" /></span>
                                    <div class="ov-row-main">
                                        @if ($ev['label'] !== null)
                                            <p class="ov-row-title">{{ $ev['label'] }}</p>
                                        @else
                                            <p class="ov-row-title font-mono" translate="no">{{ $ev['action'] }}</p>
                                        @endif
                                        <p class="ov-row-meta">@if ($ev['actor'] !== null)<span>by</span> <span translate="no">{{ $ev['actor'] }}</span> · @endif<span translate="no">{{ $ev['at'] ? $ev['at']->diffForHumans() : '' }}</span>@if (($ev['count'] ?? 1) > 1) · <span>{{ $ev['count'] }} times in a row</span>@endif</p>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            @endif

            @if ($systemHealth !== null)
                <x-ui.card title="System health" icon="server" flush data-tint="teal" data-system-card>
                    <x-slot:actions>
                        <x-ui.button variant="ghost" size="sm" :href="route('admin.health-check')">Open health check</x-ui.button>
                    </x-slot:actions>
                    @if ($systemHealth['rows'] === [])
                        <x-ui.empty icon="heart-pulse" title="No health check has run yet" text="Run one to see the state of the server here.">
                            <x-ui.button variant="primary" :href="route('admin.health-check')">Open health check</x-ui.button>
                        </x-ui.empty>
                    @else
                        <ul class="ds-list" data-system-list>
                            @foreach ($systemHealth['rows'] as $row)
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
                        @if ($systemHealth['at'])
                            <p class="ov-row-meta" style="padding: .625rem 1.25rem"><span>Last checked</span> <span translate="no">{{ $systemHealth['at']->diffForHumans() }}</span></p>
                        @endif
                    @endif
                </x-ui.card>
            @endif

            @if ($power !== null)
                <x-ui.card title="Scheduled power" description="Automation" icon="power" data-tint="orange" data-power-card>
                    <x-slot:actions>
                        <x-ui.button variant="ghost" size="sm" :href="route('admin.power.index')">View all</x-ui.button>
                    </x-slot:actions>
                    @if ($power['total'] === 0)
                        <x-ui.empty icon="calendar-clock" title="No power schedules yet" text="Wake PCs before people arrive and shut them down when the day ends.">
                            @if($can('power.manage'))
                                <x-ui.button variant="primary" icon="plus" :href="route('admin.power.create')">Create a schedule</x-ui.button>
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
                        <ul class="ds-list" style="margin: 0 -1.25rem -1.25rem" data-power-list>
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
                    @endif
                </x-ui.card>
            @endif
        </div>

        <div class="ds-grid-2">
            <x-ui.card title="Recently active devices" icon="monitor" flush data-tint="blue">
                <x-slot:actions>
                    @if($canDevices)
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
                                    @if($canDevices)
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

            <x-ui.card title="Latest job runs" icon="list-checks" flush data-tint="indigo" data-latest-runs>
                <x-slot:actions>
                    @if($canJobs)
                        <x-ui.button variant="ghost" size="sm" :href="route('admin.jobs')">All jobs</x-ui.button>
                    @endif
                </x-slot:actions>
                @if($latestRuns === [])
                    <x-ui.empty icon="list-checks" title="No job runs yet" text="Runs appear here after a job is sent to a device." />
                @else
                    <ul class="ds-list">
                        @foreach($latestRuns as $run)
                            @php [$tone, $text] = $statusBadge($run['status']); @endphp
                            <li>
                                <div class="ov-row-main">
                                    <p class="ov-row-title">
                                        @if($can('jobs.read') && $run['job_id'])
                                            <a href="{{ route('admin.jobs.show', ['jobId' => $run['job_id']]) }}">{{ $run['title'] }}</a>
                                        @else
                                            <span>{{ $run['title'] }}</span>
                                        @endif
                                        @if($run['detail'])<span translate="no"> · {{ $run['detail'] }}</span>@endif
                                    </p>
                                    <p class="ov-row-meta">@if($run['device'])<span>on</span> <span translate="no">{{ $run['device'] }}</span> · @endif<span>Updated</span> <span>{{ $run['at'] ? $run['at']->diffForHumans() : 'recently' }}</span></p>
                                </div>
                                <x-ui.badge :tone="$tone" :label="$text" />
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        </div>

        <x-ui.card title="Command signing" icon="key-round" description="Commands to devices are signed with a key you can rotate." data-tint="slate">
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
    </div>
</x-admin-layout>

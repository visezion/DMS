@php
    // Command Center (preview). Every number below is live: it comes from the same controller code as the Overview
    // (App\Http\Controllers\Web\Dashboard\DashboardController::dashboard) and App\Services\Dashboard\ServerResources. Nothing is invented.
    $user = auth()->user();
    $can = fn (string $slug): bool => (bool) $user?->hasPermission($slug);
    $brand = $branding ?? ['name' => 'DMS', 'logo_url' => ''];
    $m = $metrics;
    $total = (int) $m['devices_total'];
    $online = (int) $m['devices_online'];
    $offline = (int) $m['devices_offline'];
    $pending = (int) $m['devices_pending'];
    $quarantined = (int) $m['devices_quarantined'];
    $running = (int) $m['jobs_running'];
    $activeJobs = (int) $m['jobs_active'];
    $failed7 = (int) $m['jobs_failed_7d'];
    $nonCompliant = (int) $m['compliance_non_compliant'];
    $complianceRate = $m['compliance_rate'];
    $score = (int) ($securityScore ?? 0);
    $trend = collect($charts['job_trend'] ?? []);
    $trendOk = (int) $trend->sum('success');
    $trendFailed = (int) $trend->sum('failed');
    $successRate = ($trendOk + $trendFailed) > 0 ? (int) round($trendOk / ($trendOk + $trendFailed) * 100) : null;
    $killSwitch = (bool) ($ops['kill_switch'] ?? false);
    $health = $healthCheck ?? null;
    $healthRows = collect($systemHealth['rows'] ?? []);
    $healthPass = $healthRows->where('status', 'pass')->count();
    $healthCounted = $healthRows->whereIn('status', ['pass', 'warn', 'fail'])->count();
    $healthFail = $healthRows->where('status', 'fail')->count();
    $healthWarn = $healthRows->where('status', 'warn')->count();
    $pct = fn (?int $v): string => $v === null ? '–' : (app()->getLocale() === 'tr' ? '%'.$v : $v.'%');
    $share = fn (int $part, int $whole): ?int => $whole > 0 ? (int) round($part / $whole * 100) : null;
    $bytes = function (int $b): string {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $v = (float) $b;
        while ($v >= 1024 && $i < 4) {
            $v /= 1024;
            $i++;
        }

        return number_format($v, $i >= 3 ? 1 : 0).' '.$units[$i];
    };
    $time = fn ($d) => $d ? (\Illuminate\Support\Carbon::parse($d)->isToday() ? \Illuminate\Support\Carbon::parse($d)->isoFormat('HH:mm') : \Illuminate\Support\Carbon::parse($d)->locale(app()->getLocale())->isoFormat('MMM D')) : '';
    $day = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->locale(app()->getLocale())->isoFormat('MMM D') : '';

    // What needs attention: the same items as the Overview's attention strip. A link only for people who may open its page.
    $attention = [];
    if ($killSwitch) { $attention[] = ['The job kill switch is on: no new jobs are sent.', $can('settings.manage') ? route('admin.settings') : null]; }
    if ($failed7 > 0) { $attention[] = [$failed7.' job run(s) failed in the last 7 days.', $can('jobs.read') ? route('admin.jobs') : null]; }
    if ($nonCompliant > 0) { $attention[] = [$nonCompliant.' policy result(s) are not compliant.', $can('policies.read') ? route('admin.policies') : null]; }
    if (($protectionErrors ?? 0) > 0) { $attention[] = [$protectionErrors.' PC(s) report a protection error.', $can('protection.view') ? route('admin.protection.devices') : null]; }
    if ($quarantined > 0) { $attention[] = [$quarantined.' device(s) are quarantined.', $can('devices.read') ? route('admin.devices', ['status' => 'quarantined']) : null]; }
    if ($healthFail > 0) { $attention[] = [$healthFail.' health check(s) failed.', $can('settings.manage') ? route('admin.health-check') : null]; }
    $hour = (int) now()->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
    $firstName = trim(explode(' ', trim((string) ($user?->name ?? '')))[0] ?? '');

    // The control graph: DMS in the middle, one node per area, each with a real number.
    $nodes = [
        ['key' => 'devices', 'icon' => 'monitor', 'title' => 'Devices', 'url' => $can('devices.read') ? route('admin.devices') : null,
            'percent' => $share($online, $total), 'line' => $total > 0 ? $online.' of '.$total.' online' : 'No devices enrolled yet',
            'tone' => $total === 0 ? 'idle' : ($quarantined > 0 ? 'warn' : 'ok')],
        ['key' => 'jobs', 'icon' => 'zap', 'title' => 'Jobs', 'url' => $can('jobs.read') ? route('admin.jobs') : null,
            'percent' => $successRate, 'line' => $running.' running, '.$activeJobs.' active',
            'tone' => $killSwitch ? 'bad' : ($failed7 > 0 ? 'warn' : ($activeJobs > 0 ? 'ok' : 'idle'))],
        ['key' => 'policies', 'icon' => 'shield-check', 'title' => 'Policies', 'url' => $can('policies.read') ? route('admin.policies') : null,
            'percent' => $complianceRate === null ? null : (int) round($complianceRate), 'line' => (int) $m['compliance_total'] === 0 ? 'No compliance results yet' : (int) $m['compliance_compliant'].' of '.(int) $m['compliance_total'].' results compliant',
            'tone' => (int) $m['compliance_total'] === 0 ? 'idle' : ($nonCompliant > 0 ? 'warn' : 'ok')],
        ['key' => 'security', 'icon' => 'lock-keyhole', 'title' => 'Security', 'url' => $can('settings.manage') ? route('admin.settings') : null,
            'percent' => $score, 'line' => 'Security score', 'tone' => $score >= 85 ? 'ok' : ($score >= 65 ? 'warn' : 'bad')],
        ['key' => 'power', 'icon' => 'power', 'title' => 'Power', 'url' => $power !== null ? route('admin.power.index') : null,
            'percent' => $power !== null ? $share((int) $power['pcs'], $total) : null,
            'line' => $power === null ? 'Not available for your role' : ((int) $power['active'] > 0 ? (int) $power['active'].' schedule(s) on, '.(int) $power['pcs'].' PC(s)' : 'No schedule is on'),
            'tone' => $power !== null && (int) $power['active'] > 0 ? 'ok' : 'idle'],
        ['key' => 'health', 'icon' => 'heart-pulse', 'title' => 'Server health', 'url' => $can('settings.manage') ? route('admin.health-check') : null,
            'percent' => $share($healthPass, $healthCounted),
            'line' => $systemHealth === null ? 'Not available for your role' : ($healthCounted === 0 ? 'No health check yet' : $healthPass.' of '.$healthCounted.' checks passed'),
            'tone' => $healthCounted === 0 ? 'idle' : ($healthFail > 0 ? 'bad' : ($healthWarn > 0 ? 'warn' : 'ok'))],
    ];
    $toneWord = ['ok' => 'Healthy', 'warn' => 'Attention', 'bad' => 'Problem', 'idle' => 'Idle'];
    $statusWord = ['success' => 'done', 'failed' => 'failed', 'pending' => 'waiting', 'acked' => 'received', 'running' => 'running', 'cancelled' => 'cancelled'];
    $rail = array_values(array_filter([
        ['layout-dashboard', 'Classic overview', route('admin.dashboard'), true],
        ['monitor', 'Devices', route('admin.devices'), $can('devices.read')],
        ['zap', 'Jobs', route('admin.jobs'), $can('jobs.read')],
        ['shield-check', 'Policies', route('admin.policies'), $can('policies.read')],
        ['package', 'Software', route('admin.packages'), $can('packages.read')],
        ['lock-keyhole', 'Protection', route('admin.protection.overview'), $can('protection.view')],
        ['power', 'Power', route('admin.power.index'), $can('power.view')],
        ['settings', 'Settings', route('admin.settings'), $can('settings.manage')],
        ['book-open', 'Docs', route('admin.docs'), true],
    ], fn ($r) => $r[3]));
    $dots = $fleetDots ?? [];
    // Orbit: one dot per device on rings around the core, grouped by device group, a short gap between groups.
    $orbit = [];
    $orbitGroups = [];
    if ($dots !== []) {
        $sorted = $dots;
        usort($sorted, fn ($a, $b) => [($a['group'] ?? null) === null ? 1 : 0, mb_strtolower((string) ($a['group'] ?? '')), mb_strtolower($a['name'])]
            <=> [($b['group'] ?? null) === null ? 1 : 0, mb_strtolower((string) ($b['group'] ?? '')), mb_strtolower($b['name'])]);
        $rings = [[122, 0], [136, 0], [150, 0]];
        $spacing = 9.0;
        $capacity = fn (float $sp) => array_sum(array_map(fn ($r) => (int) floor(2 * M_PI * $r[0] / $sp), $rings));
        $groupsCount = count(array_unique(array_map(fn ($d) => $d['group'] ?? '', $sorted)));
        $slots = count($sorted) + ($groupsCount > 1 ? $groupsCount : 0);
        while ($spacing > 3.2 && $capacity($spacing) < $slots) { $spacing -= .4; }
        $positions = [];
        foreach ($rings as [$r]) {
            $n = (int) floor(2 * M_PI * $r / $spacing);
            for ($i = 0; $i < $n; $i++) { $positions[] = [$r, $i / $n]; }
        }
        // Inner ring first, clockwise from the top.
        $k = 0;
        $last = false;
        foreach ($sorted as $d) {
            $g = $d['group'] ?? null;
            if ($last !== false && $g !== $last && $groupsCount > 1) { $k++; }
            if (! isset($positions[$k])) { break; }
            [$r, $f] = $positions[$k];
            $a = $f * 2 * M_PI - M_PI / 2;
            $orbit[] = $d + ['x' => round(170 + $r * cos($a), 1), 'y' => round(170 + $r * sin($a), 1)];
            if ($g !== $last) { $orbitGroups[(string) ($g ?? '')] = 0; }
            $orbitGroups[(string) ($g ?? '')]++;
            $last = $g;
            $k++;
        }
    }
    $dotR = count($orbit) > 160 ? 2.4 : (count($orbit) > 60 ? 3 : 3.8);
    // The console panel is one block of fixed-width text, which the page translator cannot match: its words are translated here.
    $tr = fn (string $s): string => app(\App\Support\UiTextLocalizer::class)->translatePlain($s, app()->getLocale())['text'];
    $pad = fn (string $s, int $n): string => $s.str_repeat(' ', max(1, $n - mb_strlen($s)));
    $cut = fn (string $s, int $n): string => mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1).'…' : $s;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <meta name="color-scheme" content="dark" />
    <title>{{ \App\Support\Branding::title('Command Center') }}</title>
    @include('partials.wallpaper-picture')
    <script>
        (() => { try { const f = parseInt(localStorage.getItem('dms.cc.frost') || '0', 10); if (f >= 0 && f <= 100) document.documentElement.style.setProperty('--cc-frost', String(f / 100)); } catch (e) {} let w = 'warm'; try { w = localStorage.getItem('dms.cc.wallpaper') || 'warm'; } catch (e) {} if (!['painting', 'warm', 'lake', 'custom'].includes(w)) w = 'warm'; if (w === 'custom') { if (window.dmsWallpaper && window.dmsWallpaper.has()) window.dmsWallpaper.restore(); else w = 'warm'; } document.documentElement.dataset.ccWall = w; })();
        // Command Center is the home of the modern view: the pages it opens are drawn modern too (Classic view switches back).
        try { localStorage.setItem('dms-ui', 'modern'); } catch (e) {}
    </script>
    <style>@view-transition { navigation: auto; }</style>
    <style>
        :root {
            --cc-bg: #050b18; --cc-panel: rgba(10, 20, 40, .42); --cc-panel-strong: rgba(9, 18, 36, .66); --cc-line: rgba(125, 211, 252, .16);
            --cc-line-strong: rgba(125, 211, 252, .38); --cc-text: #e6f1ff; --cc-dim: #c0d0e6; --cc-faint: #93a7c2; --cc-cyan: #38d3f5;
            --cc-cyan-soft: rgba(56, 211, 245, .14); --cc-ok: #34d399; --cc-warn: #fbbf24; --cc-bad: #fb7185; --cc-idle: #8aa0bf; --cc-r: 16px;
            --cc-font: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            --cc-mono: ui-monospace, "Cascadia Mono", "Segoe UI Mono", Consolas, "Liberation Mono", monospace;
        }
        * { box-sizing: border-box; }
        html, body { margin: 0; min-height: 100%; background: var(--cc-bg); color: var(--cc-text); font-family: var(--cc-font); font-size: 14px; }
        a { color: inherit; text-decoration: none; }
        .cc-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
        :focus-visible { outline: 2px solid var(--cc-cyan); outline-offset: 2px; border-radius: 8px; }

        /* Scenery: night sky, mountains and a lake, drawn in SVG (no image files). */
        .cc-scene { position: fixed; inset: 0; z-index: 0; pointer-events: none; }
        .cc-scene svg { width: 100%; height: 100%; display: block; }
        .cc-scene::after { content: ""; position: absolute; inset: 0; background: radial-gradient(ellipse at 50% 30%, rgba(5, 11, 24, .05), rgba(5, 11, 24, .55) 75%); }
        .cc-star { animation: cc-twinkle 5s ease-in-out infinite; }
        @keyframes cc-twinkle { 50% { opacity: .25; } }

        .cc-app { position: relative; z-index: 1; display: grid; grid-template-columns: 64px 1fr; grid-template-rows: auto 1fr auto; min-height: 100vh; gap: 14px; padding: 12px 16px 14px; }
        .cc-glass { background: var(--cc-panel); border: 1px solid var(--cc-line); border-radius: var(--cc-r); backdrop-filter: blur(14px) saturate(150%); -webkit-backdrop-filter: blur(14px) saturate(150%); box-shadow: 0 10px 40px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .05); }

        /* Top bar */
        .cc-top { grid-column: 1 / -1; display: flex; align-items: center; gap: 18px; padding: 10px 18px; }
        .cc-brand { display: flex; align-items: center; gap: 10px; font-weight: 700; letter-spacing: .08em; font-size: 17px; }
        .cc-brand img { height: 28px; width: auto; }
        .cc-brand svg { color: var(--cc-cyan); filter: drop-shadow(0 0 8px rgba(56, 211, 245, .6)); }
        .cc-tagline { color: var(--cc-dim); font-size: 13px; padding-left: 16px; border-left: 1px solid var(--cc-line); }
        .cc-pill { margin: 0 auto; display: inline-flex; align-items: center; gap: 10px; padding: 7px 18px; border-radius: 999px; border: 1px solid var(--cc-line-strong); background: rgba(56, 211, 245, .06); font-weight: 600; }
        .cc-pill small { font-weight: 600; font-size: 11px; color: var(--cc-cyan); border: 1px solid var(--cc-line-strong); border-radius: 999px; padding: 1px 8px; text-transform: uppercase; letter-spacing: .06em; }
        .cc-top-right { display: flex; align-items: center; gap: 16px; color: var(--cc-dim); }
        .cc-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--cc-ok); box-shadow: 0 0 10px var(--cc-ok); display: inline-block; flex: none; }
        .cc-dot--warn { background: var(--cc-warn); box-shadow: 0 0 10px var(--cc-warn); }
        .cc-dot--bad { background: var(--cc-bad); box-shadow: 0 0 10px var(--cc-bad); }
        .cc-dot--idle { background: var(--cc-idle); box-shadow: none; }
        .cc-clock { color: var(--cc-text); font-variant-numeric: tabular-nums; }
        .cc-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 10px; border: 1px solid var(--cc-line); background: rgba(255, 255, 255, .03); color: var(--cc-text); font: inherit; cursor: pointer; }
        .cc-btn:hover { border-color: var(--cc-line-strong); background: var(--cc-cyan-soft); }

        /* Icon rail */
        .cc-rail { grid-row: 2 / 4; display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 10px 0; }
        .cc-rail a { width: 44px; height: 44px; display: grid; place-items: center; border-radius: 12px; color: var(--cc-dim); border: 1px solid transparent; }
        .cc-rail a:hover, .cc-rail a[aria-current="page"] { color: var(--cc-cyan); border-color: var(--cc-line-strong); background: var(--cc-cyan-soft); box-shadow: 0 0 18px rgba(56, 211, 245, .18); }

        /* Main grid */
        .cc-main { display: grid; grid-template-columns: 280px minmax(0, 1fr) 470px; grid-template-rows: auto 1fr auto; gap: 14px; min-width: 0; }
        .cc-side { grid-row: 1 / 4; display: flex; flex-direction: column; gap: 14px; }
        .cc-center { display: grid; gap: 14px; grid-column: 2; grid-row: 2 / 4; min-width: 0; align-content: start; }
        .cc-panel { padding: 16px 18px; min-width: 0; }
        .cc-h { display: flex; align-items: center; gap: 10px; margin: 0 0 12px; font-size: 16px; font-weight: 600; }
        .cc-h svg { color: var(--cc-cyan); }
        .cc-h .cc-live { margin-left: auto; }
        .cc-sub { color: var(--cc-dim); font-size: 12.5px; margin: -8px 0 12px; }
        .cc-live { display: inline-flex; align-items: center; gap: 7px; font-size: 12px; font-weight: 500; color: var(--cc-text); padding: 4px 11px; border-radius: 999px; border: 1px solid var(--cc-line); background: rgba(52, 211, 153, .06); }

        .cc-nav { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; }
        .cc-nav a, .cc-nav span.cc-nav-row { display: flex; align-items: center; gap: 12px; padding: 9px 10px; border-radius: 10px; color: var(--cc-text); border: 1px solid transparent; }
        .cc-nav a:hover { background: var(--cc-cyan-soft); border-color: var(--cc-line); }
        .cc-nav svg { color: var(--cc-dim); }
        .cc-nav .cc-count { margin-left: auto; font-variant-numeric: tabular-nums; color: var(--cc-dim); font-size: 12.5px; }
        .cc-sep { height: 1px; background: var(--cc-line); margin: 12px 0; }

        .cc-meter { margin: 0 0 14px; }
        .cc-meter-top { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 2px 10px; margin-bottom: 7px; }
        .cc-meter-top .cc-na { font-size: 12px; }
        .cc-meter-top span:last-child { color: var(--cc-dim); font-variant-numeric: tabular-nums; }
        .cc-bar { height: 5px; border-radius: 99px; background: rgba(148, 163, 184, .16); overflow: hidden; }
        .cc-bar i { display: block; height: 100%; border-radius: 99px; background: linear-gradient(90deg, #22d3ee, #38bdf8); box-shadow: 0 0 10px rgba(56, 211, 245, .55); }
        .cc-bar--warn i { background: linear-gradient(90deg, #f59e0b, #fbbf24); box-shadow: 0 0 10px rgba(251, 191, 36, .5); }
        .cc-bar--bad i { background: linear-gradient(90deg, #e11d48, #fb7185); box-shadow: 0 0 10px rgba(251, 113, 133, .5); }
        .cc-na { color: var(--cc-faint); font-size: 12.5px; }

        /* Greeting */
        .cc-hero { grid-column: 2 / 4; display: flex; align-items: center; gap: 22px; padding: 16px 22px; }
        .cc-hero-icon { width: 52px; height: 52px; border-radius: 14px; display: grid; place-items: center; color: var(--cc-cyan); border: 1px solid var(--cc-line-strong); background: var(--cc-cyan-soft); box-shadow: 0 0 24px rgba(56, 211, 245, .25); flex: none; }
        .cc-hero h1 { margin: 0; font-size: 23px; font-weight: 600; }
        .cc-hero p { margin: 4px 0 0; color: var(--cc-dim); }
        .cc-hero-stats { margin-left: auto; display: flex; gap: 0; }
        .cc-stat { display: flex; align-items: center; gap: 12px; padding: 4px 22px; border-left: 1px solid var(--cc-line); }
        .cc-stat svg { color: var(--cc-cyan); }
        .cc-stat b { display: block; font-weight: 600; }
        .cc-stat span { color: var(--cc-dim); font-size: 12.5px; }

        /* Control graph */
        .cc-graph-wrap { position: relative; min-height: 430px; }
        .cc-graph { position: relative; display: grid; grid-template-columns: 1fr 1fr 1fr; grid-template-rows: auto auto auto; gap: 26px 40px; align-items: center; padding: 6px 4px; }
        .cc-wires { position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; overflow: visible; }
        .cc-wires path { fill: none; stroke: rgba(56, 211, 245, .35); stroke-width: 1.4; }
        .cc-wires path.cc-flow { stroke: rgba(56, 211, 245, .9); stroke-dasharray: 4 14; animation: cc-flow 2.4s linear infinite; }
        @keyframes cc-flow { to { stroke-dashoffset: -36; } }
        .cc-node { position: relative; z-index: 1; display: block; padding: 13px 15px; border-radius: 14px; background: var(--cc-panel-strong); border: 1px solid var(--cc-line); transition: border-color .2s, box-shadow .2s; }
        a.cc-node:hover { border-color: var(--cc-line-strong); box-shadow: 0 0 26px rgba(56, 211, 245, .18); }
        .cc-node-top { display: flex; align-items: center; gap: 12px; }
        .cc-node-top svg { color: var(--cc-text); }
        .cc-node-title { font-weight: 600; }
        .cc-node-state { display: flex; align-items: center; gap: 7px; font-size: 12.5px; color: var(--cc-dim); margin-top: 2px; }
        .cc-node-line { margin: 10px 0 8px; color: var(--cc-dim); font-size: 12.5px; }
        .cc-node-bar { display: flex; align-items: center; gap: 12px; }
        .cc-node-bar .cc-bar { flex: 1; }
        .cc-node-bar b { font-size: 12.5px; font-weight: 600; font-variant-numeric: tabular-nums; min-width: 34px; text-align: right; }
        .cc-core { grid-column: 2; grid-row: 2; justify-self: center; position: relative; z-index: 1; width: 178px; height: 178px; border-radius: 50%; display: grid; place-items: center; text-align: center;
            background: radial-gradient(circle at 50% 40%, rgba(56, 211, 245, .22), rgba(8, 16, 32, .92) 70%); border: 2px solid rgba(56, 211, 245, .75);
            box-shadow: 0 0 30px rgba(56, 211, 245, .55), 0 0 80px rgba(56, 211, 245, .25), inset 0 0 30px rgba(56, 211, 245, .25); }
        .cc-core::before { content: ""; position: absolute; inset: -12px; border-radius: 50%; border: 1px solid rgba(56, 211, 245, .25); animation: cc-pulse 3.2s ease-out infinite; }
        @keyframes cc-pulse { from { transform: scale(.92); opacity: 1; } to { transform: scale(1.18); opacity: 0; } }
        .cc-core svg { color: var(--cc-cyan); filter: drop-shadow(0 0 8px rgba(56, 211, 245, .8)); }
        .cc-core b { display: block; font-size: 18px; margin-top: 6px; }
        .cc-core span { color: var(--cc-dim); font-size: 12.5px; }
        .cc-core em { display: inline-flex; align-items: center; gap: 6px; font-style: normal; font-size: 12.5px; margin-top: 6px; }
        .cc-n-devices { grid-column: 1; grid-row: 1; } .cc-n-jobs { grid-column: 3; grid-row: 1; }
        .cc-n-policies { grid-column: 1; grid-row: 2; } .cc-n-security { grid-column: 3; grid-row: 2; }
        .cc-n-power { grid-column: 1; grid-row: 3; } .cc-n-health { grid-column: 3; grid-row: 3; }

        /* Fleet map */
        .cc-fleet { display: grid; grid-template-columns: minmax(0, 1fr) 250px; gap: 16px; }
        .cc-dots { display: flex; flex-wrap: wrap; gap: 6px; align-content: flex-start; min-height: 120px; padding: 12px; border-radius: 12px; background: rgba(2, 8, 20, .45); border: 1px solid var(--cc-line); }
        .cc-dots a { width: 14px; height: 14px; border-radius: 4px; background: var(--cc-idle); opacity: .55; }
        .cc-dots a.on { background: var(--cc-cyan); opacity: 1; box-shadow: 0 0 8px rgba(56, 211, 245, .7); }
        .cc-dots a.pending { background: var(--cc-warn); opacity: .85; }
        .cc-dots a.quarantined { background: var(--cc-bad); opacity: 1; }
        .cc-dots a:hover { transform: scale(1.35); }
        .cc-kv { list-style: none; margin: 0; padding: 12px 14px; border-radius: 12px; background: rgba(2, 8, 20, .45); border: 1px solid var(--cc-line); display: grid; gap: 9px; }
        .cc-kv li { display: flex; align-items: center; gap: 10px; font-size: 13px; }
        .cc-kv li b { margin-left: auto; font-weight: 600; font-variant-numeric: tabular-nums; }
        .cc-legend { display: flex; flex-wrap: wrap; gap: 14px; margin-top: 10px; color: var(--cc-dim); font-size: 12px; }
        .cc-legend span { display: inline-flex; align-items: center; gap: 6px; }
        .cc-sw { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }

        /* Terminal */
        .cc-right { grid-column: 3; grid-row: 2 / 4; display: flex; flex-direction: column; gap: 14px; min-width: 0; }
        .cc-tabs { display: flex; gap: 4px; margin: -4px 0 12px; border-bottom: 1px solid var(--cc-line); }
        .cc-tabs button { font: inherit; color: var(--cc-dim); background: none; border: 1px solid transparent; border-bottom: none; border-radius: 10px 10px 0 0; padding: 8px 14px; cursor: pointer; display: inline-flex; gap: 8px; align-items: center; }
        .cc-tabs button[aria-selected="true"] { color: var(--cc-text); border-color: var(--cc-line-strong); background: var(--cc-cyan-soft); }
        .cc-term { font-family: var(--cc-mono); font-size: 12.3px; line-height: 1.55; background: rgba(1, 6, 15, .72); border: 1px solid var(--cc-line); border-radius: 12px; padding: 12px 14px; min-height: 250px; overflow-x: auto; white-space: pre; color: #cfe3ff; }
        .cc-term .p { color: #7dd3fc; } .cc-term .ok { color: #34d399; } .cc-term .bad { color: #fb7185; } .cc-term .warn { color: #fbbf24; } .cc-term .dim { color: #7088a8; }
        .cc-caret { display: inline-block; width: 8px; height: 15px; background: #cfe3ff; vertical-align: -3px; animation: cc-blink 1.1s steps(1) infinite; }
        @keyframes cc-blink { 50% { opacity: 0; } }

        .cc-stream { list-style: none; margin: 0; padding: 0; }
        .cc-stream li { display: grid; grid-template-columns: 52px 22px 1fr; gap: 8px; align-items: start; padding: 9px 2px; border-bottom: 1px solid rgba(125, 211, 252, .08); }
        .cc-stream li:last-child { border-bottom: none; }
        .cc-stream time { color: var(--cc-dim); font-variant-numeric: tabular-nums; font-size: 12.5px; padding-top: 1px; }
        .cc-stream svg { color: var(--cc-cyan); margin-top: 1px; }
        .cc-stream b { font-weight: 600; }
        .cc-stream .cc-who { color: var(--cc-dim); }
        .cc-empty { color: var(--cc-dim); padding: 10px 2px; }
        .cc-more { display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; color: var(--cc-cyan); font-size: 13px; }

        /* Attention */
        .cc-attn { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
        .cc-attn a { display: flex; gap: 10px; align-items: center; padding: 8px 10px; border-radius: 10px; border: 1px solid rgba(251, 191, 36, .25); background: rgba(251, 191, 36, .06); }
        .cc-attn a:hover { border-color: rgba(251, 191, 36, .55); }
        .cc-attn svg { color: var(--cc-warn); flex: none; }

        /* Command bar */
        .cc-bottom { grid-column: 2; display: flex; align-items: center; gap: 14px; padding: 10px 14px; }
        .cc-search { position: relative; flex: 1; display: flex; align-items: center; gap: 12px; padding: 4px 6px 4px 16px; border-radius: 999px; border: 1px solid var(--cc-line-strong); background: rgba(2, 8, 20, .55); }
        .cc-search svg { color: var(--cc-cyan); flex: none; }
        .cc-search input { flex: 1; background: none; border: 0; color: var(--cc-text); font: inherit; font-size: 15px; padding: 10px 0; outline: none; }
        .cc-search input::placeholder { color: var(--cc-faint); }
        .cc-go { width: 40px; height: 40px; border-radius: 50%; border: 1px solid var(--cc-line-strong); background: rgba(56, 211, 245, .2); color: var(--cc-cyan); display: grid; place-items: center; cursor: pointer; }
        .cc-results { position: absolute; left: 0; right: 0; bottom: calc(100% + 8px); list-style: none; margin: 0; padding: 6px; border-radius: 14px; background: rgba(8, 16, 32, .96); border: 1px solid var(--cc-line-strong); box-shadow: 0 -10px 40px rgba(0, 0, 0, .45); max-height: 340px; overflow: auto; }
        .cc-results a { display: flex; gap: 10px; padding: 9px 12px; border-radius: 10px; }
        .cc-results a:hover, .cc-results a:focus { background: var(--cc-cyan-soft); outline: none; }
        .cc-results small { color: var(--cc-dim); margin-left: auto; }
        .cc-chips { display: flex; gap: 10px; }
        .cc-chip { display: inline-flex; align-items: center; gap: 8px; padding: 9px 14px; border-radius: 12px; border: 1px solid var(--cc-line); background: rgba(2, 8, 20, .45); white-space: nowrap; color: var(--cc-dim); }
        .cc-chip b { color: var(--cc-text); font-weight: 600; }

        @media (max-width: 1500px) { .cc-main { grid-template-columns: 250px minmax(0, 1fr) 400px; } .cc-hero-stats .cc-stat:nth-child(3) { display: none; } }
        @media (max-width: 1240px) {
            .cc-main { grid-template-columns: 1fr; } .cc-side, .cc-right, .cc-hero, .cc-bottom, .cc-center { grid-column: 1; grid-row: auto; }
            .cc-side { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); }
            .cc-hero { flex-wrap: wrap; } .cc-hero-stats { margin-left: 0; flex-wrap: wrap; } .cc-tagline { display: none; }
        }
        @media (max-width: 760px) {
            .cc-app { grid-template-columns: 1fr; } .cc-rail { grid-row: auto; flex-direction: row; overflow-x: auto; } .cc-bottom { grid-column: 1; flex-wrap: wrap; }
            .cc-graph { grid-template-columns: 1fr; } .cc-graph > * { grid-column: 1 !important; grid-row: auto !important; } .cc-wires { display: none; }
            .cc-fleet { grid-template-columns: 1fr; } .cc-pill { display: none; } .cc-chips { flex-wrap: wrap; }
        }
        @media (prefers-reduced-motion: reduce) { *, *::before { animation: none !important; transition: none !important; } }
        /* Glass: see-through frosted panels with a bright rim and a soft sheen (overrides the plainer panel rules above). */
        :root { --cc-glass-fill: linear-gradient(135deg, rgba(255, 255, 255, .13), rgba(255, 255, 255, .04) 45%, rgba(120, 200, 255, .06));
            --cc-glass-rim: rgba(255, 255, 255, .22); --cc-glass-blur: blur(26px) saturate(185%) brightness(1.08); }
        .cc-scene::after { background: radial-gradient(ellipse at 50% 35%, rgba(5, 11, 24, 0), rgba(5, 11, 24, .35) 85%); }
        .cc-glass { position: relative; background: var(--cc-glass-fill); border: 1px solid var(--cc-glass-rim); border-top-color: rgba(255, 255, 255, .34); border-left-color: rgba(255, 255, 255, .28);
            backdrop-filter: var(--cc-glass-blur); -webkit-backdrop-filter: var(--cc-glass-blur);
            box-shadow: 0 18px 50px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .28), inset 0 -1px 0 rgba(255, 255, 255, .05), inset 0 0 30px rgba(255, 255, 255, .03); }
        .cc-glass::before { content: ""; position: absolute; inset: 0; border-radius: inherit; pointer-events: none;
            background: linear-gradient(115deg, rgba(255, 255, 255, .16) 0%, rgba(255, 255, 255, .04) 22%, rgba(255, 255, 255, 0) 38%, rgba(255, 255, 255, 0) 70%, rgba(255, 255, 255, .05) 100%); }
        .cc-glass > * { position: relative; }
        .cc-glass { text-shadow: 0 1px 2px rgba(0, 0, 0, .35); }
        .cc-results { position: absolute; }
        .cc-node, .cc-dots, .cc-kv, .cc-chip, .cc-term { background: linear-gradient(140deg, rgba(255, 255, 255, .10), rgba(255, 255, 255, .025)); border-color: rgba(255, 255, 255, .16);
            border-top-color: rgba(255, 255, 255, .26); backdrop-filter: blur(12px) saturate(160%); -webkit-backdrop-filter: blur(12px) saturate(160%);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, .18), 0 6px 22px rgba(0, 0, 0, .22); }
        .cc-term { background: linear-gradient(140deg, rgba(4, 12, 28, .55), rgba(4, 12, 28, .40)); }
        a.cc-node:hover { border-color: rgba(125, 211, 252, .6); background: linear-gradient(140deg, rgba(125, 211, 252, .16), rgba(255, 255, 255, .04)); }
        .cc-search { background: linear-gradient(135deg, rgba(255, 255, 255, .12), rgba(255, 255, 255, .03)); border-color: rgba(255, 255, 255, .26);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, .25); }
        .cc-results { background: rgba(14, 26, 50, .78); backdrop-filter: blur(24px) saturate(180%); -webkit-backdrop-filter: blur(24px) saturate(180%); border-color: rgba(255, 255, 255, .24); }
        .cc-rail a:hover, .cc-rail a[aria-current="page"], .cc-tabs button[aria-selected="true"], .cc-pill, .cc-hero-icon { background: linear-gradient(140deg, rgba(125, 211, 252, .22), rgba(255, 255, 255, .04)); border-color: rgba(186, 230, 253, .5); }
        .cc-core { background: radial-gradient(circle at 50% 35%, rgba(186, 240, 255, .30), rgba(56, 211, 245, .10) 45%, rgba(8, 16, 32, .55) 75%);
            backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px); }
        .cc-attn a { background: linear-gradient(140deg, rgba(251, 191, 36, .14), rgba(255, 255, 255, .03)); }
        @supports not ((backdrop-filter: blur(1px)) or (-webkit-backdrop-filter: blur(1px))) { .cc-glass { background: rgba(14, 26, 50, .88); } }

        /* Clearer glass: very little fill and a light blur, so the landscape stays visible through every panel. */
        :root { --cc-glass-fill: linear-gradient(135deg, rgba(255, 255, 255, .09), rgba(255, 255, 255, .015) 50%, rgba(140, 210, 255, .035));
            --cc-glass-blur: blur(9px) saturate(175%) brightness(1.05); }
        .cc-scene::after { background: radial-gradient(ellipse at 50% 40%, rgba(5, 11, 24, 0) 40%, rgba(5, 11, 24, .22) 100%); }
        .cc-glass { box-shadow: 0 18px 50px rgba(0, 0, 0, .25), inset 0 1px 0 rgba(255, 255, 255, .32), inset 0 0 24px rgba(255, 255, 255, .025);
            text-shadow: 0 1px 3px rgba(0, 0, 0, .65), 0 0 12px rgba(0, 0, 0, .35); }
        .cc-glass::before { background: linear-gradient(115deg, rgba(255, 255, 255, .14) 0%, rgba(255, 255, 255, .03) 20%, rgba(255, 255, 255, 0) 36%, rgba(255, 255, 255, 0) 72%, rgba(255, 255, 255, .04) 100%); }
        .cc-node, .cc-dots, .cc-kv, .cc-chip { background: linear-gradient(140deg, rgba(255, 255, 255, .07), rgba(255, 255, 255, .01));
            backdrop-filter: blur(4px) saturate(150%); -webkit-backdrop-filter: blur(4px) saturate(150%); }
        .cc-term { background: linear-gradient(140deg, rgba(2, 8, 20, .42), rgba(2, 8, 20, .28)); backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px); }
        .cc-search { background: linear-gradient(135deg, rgba(255, 255, 255, .08), rgba(255, 255, 255, .015)); }
        .cc-core { background: radial-gradient(circle at 50% 35%, rgba(186, 240, 255, .26), rgba(56, 211, 245, .08) 45%, rgba(8, 16, 32, .30) 75%); }
        .cc-bar { background: rgba(255, 255, 255, .14); }

        /* Desktop glass: smoky gray frosted windows over a colorful wallpaper, large corners, room between windows. */
        :root { --cc-r: 22px; --cc-glass-fill: linear-gradient(160deg, rgba(78, 78, 86, .40), rgba(28, 28, 34, .34));
            --cc-glass-blur: blur(30px) saturate(160%); --cc-cyan: #5eead4; --cc-line-strong: rgba(255, 255, 255, .34); --cc-cyan-soft: rgba(255, 255, 255, .10); }
        .cc-app { gap: 18px; padding: 16px 20px 18px; }
        .cc-main { gap: 18px; }
        .cc-glass { border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .30); border-left-color: rgba(255, 255, 255, .22);
            box-shadow: 0 24px 60px rgba(0, 0, 0, .38), inset 0 1px 0 rgba(255, 255, 255, .22); text-shadow: 0 1px 2px rgba(0, 0, 0, .45); }
        .cc-glass::before { background: linear-gradient(160deg, rgba(255, 255, 255, .10) 0%, rgba(255, 255, 255, 0) 30%); }
        .cc-side .cc-glass, .cc-rail { background: linear-gradient(160deg, rgba(120, 120, 128, .42), rgba(70, 70, 78, .36)); }
        .cc-node, .cc-dots, .cc-kv, .cc-chip { background: rgba(255, 255, 255, .07); border-color: rgba(255, 255, 255, .14); backdrop-filter: none; -webkit-backdrop-filter: none; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .10); }
        .cc-term { background: rgba(16, 16, 20, .66); border-color: rgba(255, 255, 255, .14); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px); color: #e8e8ec; }
        .cc-term .p { color: #fca5a5; }
        .cc-search { background: rgba(30, 30, 36, .45); border-color: rgba(255, 255, 255, .22); }
        .cc-rail a:hover, .cc-rail a[aria-current="page"], .cc-tabs button[aria-selected="true"], .cc-pill, .cc-hero-icon { background: rgba(255, 255, 255, .14); border-color: rgba(255, 255, 255, .32); box-shadow: none; }
        .cc-core { background: radial-gradient(circle at 50% 35%, rgba(255, 255, 255, .26), rgba(94, 234, 212, .10) 45%, rgba(20, 20, 26, .45) 75%); border-color: rgba(94, 234, 212, .8); }
        .cc-bar i { background: linear-gradient(90deg, #5eead4, #a7f3d0); box-shadow: 0 0 8px rgba(94, 234, 212, .5); }
        .cc-wires path { stroke: rgba(255, 255, 255, .35); } .cc-wires path.cc-flow { stroke: rgba(94, 234, 212, .95); }
        .cc-bar--warn i { background: linear-gradient(90deg, #f59e0b, #fbbf24); box-shadow: 0 0 8px rgba(251, 191, 36, .5); }
        .cc-bar--bad i { background: linear-gradient(90deg, #e11d48, #fb7185); box-shadow: 0 0 8px rgba(251, 113, 133, .5); }
        .cc-dots a.on { background: #5eead4; box-shadow: 0 0 8px rgba(94, 234, 212, .7); }

        .cc-wall { position: absolute; inset: 0; background-size: cover; background-position: center; display: none; }
        html[data-cc-wall="warm"] .cc-scene svg, html[data-cc-wall="custom"] .cc-scene svg { display: none; }
        html[data-cc-wall="warm"] .cc-wall, html[data-cc-wall="custom"] .cc-wall { display: block; }
        html[data-cc-wall="warm"] .cc-scene::after, html[data-cc-wall="custom"] .cc-scene::after { background: rgba(0, 0, 0, .12); }
        html[data-cc-wall="warm"] .cc-wall { background:
            radial-gradient(ellipse 22% 30% at 50% 22%, rgba(246, 236, 214, .95), rgba(246, 236, 214, 0) 70%),
            radial-gradient(ellipse 30% 22% at 18% 18%, rgba(198, 160, 98, .95), rgba(198, 160, 98, 0) 70%),
            radial-gradient(ellipse 26% 26% at 82% 20%, rgba(215, 182, 120, .9), rgba(215, 182, 120, 0) 70%),
            radial-gradient(ellipse 18% 14% at 50% 6%, rgba(130, 170, 210, .9), rgba(130, 170, 210, 0) 70%),
            radial-gradient(ellipse 14% 20% at 30% 62%, rgba(170, 52, 40, .95), rgba(170, 52, 40, 0) 70%),
            radial-gradient(ellipse 14% 18% at 62% 66%, rgba(60, 96, 150, .95), rgba(60, 96, 150, 0) 70%),
            radial-gradient(ellipse 12% 16% at 78% 60%, rgba(214, 120, 60, .95), rgba(214, 120, 60, 0) 70%),
            radial-gradient(ellipse 12% 16% at 44% 70%, rgba(236, 214, 170, .9), rgba(236, 214, 170, 0) 70%),
            radial-gradient(ellipse 16% 14% at 12% 72%, rgba(70, 110, 72, .9), rgba(70, 110, 72, 0) 70%),
            radial-gradient(ellipse 14% 12% at 90% 78%, rgba(150, 60, 110, .85), rgba(150, 60, 110, 0) 70%),
            radial-gradient(ellipse 60% 22% at 50% 92%, rgba(120, 84, 52, .95), rgba(120, 84, 52, 0) 75%),
            linear-gradient(180deg, #7a6243 0%, #9a7a50 35%, #6e5134 70%, #3e2d1e 100%); }

        .cc-wallpaper { position: relative; }
        .cc-glass.cc-menu { position: absolute; right: 0; top: calc(100% + 10px); z-index: 30; width: 270px; padding: 8px; display: grid; gap: 2px;
            background: linear-gradient(160deg, rgba(70, 70, 78, .78), rgba(30, 30, 36, .78)); }
        .cc-glass.cc-menu[hidden] { display: none; }
        .cc-menu button, .cc-menu-file { display: flex; align-items: center; gap: 10px; width: 100%; padding: 9px 10px; border-radius: 12px; border: 0; background: none; color: var(--cc-text); font: inherit; text-align: left; cursor: pointer; }
        .cc-menu button:hover, .cc-menu-file:hover, .cc-menu-file:focus-within, .cc-menu button[aria-pressed="true"] { background: rgba(255, 255, 255, .12); }
        .cc-menu-note { margin: 6px 10px 4px; color: var(--cc-dim); font-size: 12px; line-height: 1.45; }
        .cc-swatch { width: 26px; height: 18px; border-radius: 6px; border: 1px solid rgba(255, 255, 255, .3); flex: none; }
        .cc-swatch--warm { background: linear-gradient(135deg, #d7b678, #a33b2f 55%, #3c6096); }
        .cc-swatch--lake { background: linear-gradient(180deg, #16244a, #b8645a 60%, #050b18); }
        .cc-swatch--painting { background: url('{{ asset('images/wallpapers/painting-cole-consummation.jpg') }}') 30% 40% / 260% auto; }
        /* Your own picture (partials/wallpaper-picture): full quality, drawn whole and never enlarged, over a blurred copy of itself. */
        html[data-cc-wall="custom"] .cc-wall { background: #2a2118; overflow: hidden; }
        html[data-cc-wall="custom"] .cc-wall::before { content: ""; position: absolute; inset: -60px; background: var(--mu-wall-image, none) center / cover no-repeat; filter: blur(40px) brightness(.62) saturate(1.15); }
        html[data-cc-wall="custom"] .cc-wall::after { content: ""; position: absolute; inset: 0; background: var(--mu-wall-image, none) center / var(--mu-wall-size, contain) no-repeat; }
        html[data-cc-wall="painting"] .cc-scene svg { display: none; }
        html[data-cc-wall="painting"] .cc-wall { display: block; background: url('{{ asset('images/wallpapers/painting-cole-consummation.jpg') }}') center / cover no-repeat, #6b5a44; }
        @media (min-resolution: 1.5dppx), (min-width: 2600px) {
            html[data-cc-wall="painting"] .cc-wall { background-image: url('{{ asset('images/wallpapers/painting-cole-consummation-4k.jpg') }}'); }
        }

        /* Bright clear glass: a light white frost (not smoky), less blur and a little extra light, so the wallpaper stays vivid. */
        :root { --cc-glass-fill: linear-gradient(160deg, rgba(255, 255, 255, .17), rgba(255, 255, 255, .06) 55%, rgba(255, 255, 255, .09));
            --cc-glass-blur: blur(14px) saturate(175%) brightness(1.14); --cc-dim: #e3e9f1; --cc-faint: #c9d2de; }
        html[data-cc-wall="warm"] .cc-scene::after, html[data-cc-wall="custom"] .cc-scene::after { background: none; }
        .cc-scene::after { background: radial-gradient(ellipse at 50% 40%, rgba(5, 11, 24, 0) 50%, rgba(5, 11, 24, .15) 100%); }
        .cc-glass, .cc-side .cc-glass, .cc-rail { background: var(--cc-glass-fill); border-color: rgba(255, 255, 255, .28); border-top-color: rgba(255, 255, 255, .5); border-left-color: rgba(255, 255, 255, .38);
            box-shadow: 0 20px 50px rgba(0, 0, 0, .22), inset 0 1px 0 rgba(255, 255, 255, .45), inset 0 0 0 1px rgba(255, 255, 255, .04);
            text-shadow: 0 1px 3px rgba(0, 0, 0, .55), 0 0 10px rgba(0, 0, 0, .25); }
        .cc-glass::before { background: linear-gradient(150deg, rgba(255, 255, 255, .22) 0%, rgba(255, 255, 255, .05) 25%, rgba(255, 255, 255, 0) 45%); }
        .cc-node, .cc-dots, .cc-kv, .cc-chip { background: rgba(255, 255, 255, .10); border-color: rgba(255, 255, 255, .24); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .25); }
        a.cc-node:hover { background: rgba(255, 255, 255, .18); border-color: rgba(255, 255, 255, .45); }
        .cc-term { background: rgba(12, 14, 20, .40); border-color: rgba(255, 255, 255, .22); backdrop-filter: blur(10px) saturate(150%); -webkit-backdrop-filter: blur(10px) saturate(150%); }
        .cc-search { background: rgba(255, 255, 255, .12); border-color: rgba(255, 255, 255, .38); }
        .cc-search input::placeholder { color: rgba(255, 255, 255, .75); }
        .cc-core { background: radial-gradient(circle at 50% 35%, rgba(255, 255, 255, .34), rgba(94, 234, 212, .12) 45%, rgba(255, 255, 255, .06) 75%); }
        .cc-bar { background: rgba(255, 255, 255, .22); }
        .cc-dots a { opacity: .75; }
        .cc-glass.cc-menu { background: linear-gradient(160deg, rgba(60, 60, 70, .82), rgba(30, 30, 38, .82)); }
        /* Readable on any wallpaper: white accents with a soft shadow, a slightly darker console. */
        :root { --cc-glass-blur: blur(14px) saturate(135%) brightness(1.06); }
        .cc-h svg, .cc-stat svg, .cc-brand svg, .cc-hero-icon, .cc-core svg, .cc-search svg, .cc-stream svg, .cc-more, .cc-pill small { color: #ffffff; filter: drop-shadow(0 1px 2px rgba(0, 0, 0, .55)); }
        .cc-pill small { border-color: rgba(255, 255, 255, .6); background: rgba(255, 255, 255, .14); }
        .cc-tabs button { color: rgba(255, 255, 255, .85); }
        .cc-more { text-decoration: underline; text-underline-offset: 3px; text-decoration-color: rgba(255, 255, 255, .45); }
        .cc-term { background: rgba(10, 12, 18, .58); text-shadow: none; }
        .cc-term .dim { color: #aeb9c8; }
        .cc-live { background: rgba(0, 0, 0, .22); border-color: rgba(255, 255, 255, .3); }
        /* See-through: the wallpaper stays almost sharp behind a thin gray tint (like a desktop window); only the console is darker. */
        :root { --cc-glass-fill: linear-gradient(160deg, rgba(150, 150, 158, .24), rgba(70, 70, 78, .20));
            --cc-glass-blur: blur(3px) saturate(115%); }
        .cc-glass, .cc-side .cc-glass, .cc-rail { text-shadow: 0 1px 2px rgba(0, 0, 0, .85), 0 0 8px rgba(0, 0, 0, .45); }
        .cc-glass::before { background: linear-gradient(150deg, rgba(255, 255, 255, .14) 0%, rgba(255, 255, 255, 0) 30%); }
        .cc-node, .cc-dots, .cc-kv, .cc-chip { background: rgba(20, 20, 26, .22); border-color: rgba(255, 255, 255, .22); }
        a.cc-node:hover { background: rgba(20, 20, 26, .36); }
        .cc-term { background: rgba(14, 14, 18, .72); backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px); }
        .cc-search { background: rgba(20, 20, 26, .30); }
        .cc-core { background: radial-gradient(circle at 50% 35%, rgba(255, 255, 255, .24), rgba(94, 234, 212, .10) 45%, rgba(20, 20, 26, .25) 75%); }
        .cc-bar { background: rgba(0, 0, 0, .30); }
        /* Clearest glass: almost no tint and no blur; the edge, a thin sheen and a strong text shadow mark each window. */
        :root { --cc-glass-fill: linear-gradient(160deg, rgba(160, 160, 168, .12), rgba(60, 60, 68, .10)); --cc-glass-blur: blur(1px) saturate(110%); }
        .cc-glass, .cc-side .cc-glass, .cc-rail { border-color: rgba(255, 255, 255, .34); border-top-color: rgba(255, 255, 255, .55);
            text-shadow: 0 1px 2px rgba(0, 0, 0, .95), 0 0 6px rgba(0, 0, 0, .7), 0 0 14px rgba(0, 0, 0, .45); }
        .cc-node, .cc-dots, .cc-kv, .cc-chip { background: rgba(20, 20, 26, .14); border-color: rgba(255, 255, 255, .30); }
        .cc-term { background: rgba(14, 14, 18, .62); backdrop-filter: blur(4px); -webkit-backdrop-filter: blur(4px); }
        .cc-search { background: rgba(20, 20, 26, .22); }
        /* Glass slider: 0 = clearest (default), 1 = fully frosted. */
        :root { --cc-frost: 0; --cc-glass-fill: linear-gradient(160deg, rgba(160, 160, 168, calc(.12 + var(--cc-frost) * .30)), rgba(60, 60, 68, calc(.10 + var(--cc-frost) * .30)));
            --cc-glass-blur: blur(calc(1px + var(--cc-frost) * 26px)) saturate(calc(110% + var(--cc-frost) * 50%)); }
        /* Smoky black glass (not a light gray tint): the wallpaper shows through a dark window; the Glass slider adds blur and depth. */
        :root { --cc-glass-fill: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--cc-frost) * .30)), rgba(0, 0, 0, calc(.52 + var(--cc-frost) * .30)));
            --cc-glass-blur: blur(calc(2px + var(--cc-frost) * 24px)) saturate(calc(115% + var(--cc-frost) * 40%)); }
        .cc-glass, .cc-side .cc-glass, .cc-rail { border-color: rgba(255, 255, 255, .12); border-top-color: rgba(255, 255, 255, .22); border-left-color: rgba(255, 255, 255, .16);
            box-shadow: 0 24px 60px rgba(0, 0, 0, .45), inset 0 1px 0 rgba(255, 255, 255, .10); text-shadow: 0 1px 2px rgba(0, 0, 0, .8); }
        .cc-glass::before { background: linear-gradient(150deg, rgba(255, 255, 255, .07) 0%, rgba(255, 255, 255, 0) 30%); }
        .cc-node, .cc-dots, .cc-kv, .cc-chip { background: rgba(0, 0, 0, .30); border-color: rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .06); }
        a.cc-node:hover { background: rgba(0, 0, 0, .45); border-color: rgba(94, 234, 212, .45); }
        .cc-term { background: rgba(0, 0, 0, .62); border-color: rgba(255, 255, 255, .10); }
        .cc-search { background: rgba(0, 0, 0, .40); border-color: rgba(255, 255, 255, .16); }
        .cc-search input::placeholder { color: rgba(255, 255, 255, .55); }
        .cc-core { background: radial-gradient(circle at 50% 35%, rgba(94, 234, 212, .16), rgba(0, 0, 0, .55) 60%, rgba(0, 0, 0, .70)); }
        .cc-bar { background: rgba(255, 255, 255, .12); }
        .cc-live { background: rgba(0, 0, 0, .40); border-color: rgba(255, 255, 255, .16); }
        .cc-pill small { border-color: rgba(255, 255, 255, .35); background: rgba(0, 0, 0, .30); }
        /* 90% scale on desktop screens so more fits at once; phones and tablets stay at 100%. */
        @media (min-width: 1100px) { .cc-app { zoom: .9; min-height: calc(100vh / .9); } }
        .cc-glass.cc-top { z-index: 20; }
        .cc-menu [hidden] { display: none; }
        .cc-top .cc-glass.cc-menu { background: rgba(26, 26, 32, .94); backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px); }
        .cc-graph { grid-template-columns: 1fr 1.3fr 1fr; }
        .cc-core { overflow: visible; }
        .cc-core > div { position: relative; z-index: 1; }
        .cc-orbit { position: absolute; left: 50%; top: 50%; width: 340px; height: 340px; transform: translate(-50%, -50%); z-index: 0; overflow: visible; }
        .cc-orbit-ring { fill: none; stroke: rgba(255, 255, 255, .28); stroke-width: 1; }
        .cc-orbit-ring--dash { stroke-dasharray: 2 6; stroke: rgba(94, 234, 212, .45); animation: cc-spin 90s linear infinite reverse; transform-origin: 170px 170px; }
        .cc-orbit-spin { animation: cc-spin 240s linear infinite; transform-origin: 170px 170px; }
        .cc-orbit:hover .cc-orbit-spin, .cc-orbit:focus-within .cc-orbit-spin { animation-play-state: paused; }
        @keyframes cc-spin { to { transform: rotate(360deg); } }
        .cc-od { fill: #8a93a6; stroke: rgba(0, 0, 0, .35); stroke-width: .6; transition: r .15s; }
        .cc-od--on { fill: #5eead4; filter: drop-shadow(0 0 3px rgba(94, 234, 212, .9)); }
        .cc-od--pending { fill: #fbbf24; } .cc-od--quarantined { fill: #fb7185; filter: drop-shadow(0 0 3px rgba(251, 113, 133, .9)); }
        .cc-orbit a:hover .cc-od, .cc-orbit a:focus .cc-od { r: 6; }
        .cc-node { z-index: 2; }
        .cc-sound[aria-pressed="true"] { background: rgba(94, 234, 212, .22); border-color: rgba(94, 234, 212, .6); }
        @media (max-width: 760px) { .cc-orbit { display: none; } }
        .cc-menu-range { display: grid; gap: 6px; padding: 8px 10px 4px; font-size: 13px; }
        .cc-menu-range input { width: 100%; accent-color: #5eead4; }
        .cc-menu-range small { display: flex; justify-content: space-between; color: var(--cc-dim); font-size: 11.5px; }
        /* Views: Overview and Orbit switch in the page with a window-open animation; nothing is loaded. */
        .cc-view[hidden] { display: none !important; }
        .cc-view.is-leaving { animation: cc-view-out .24s ease-in both; pointer-events: none; }
        .cc-view.is-entering .cc-glass { animation: cc-win-in .6s cubic-bezier(.2, .9, .25, 1) both; animation-delay: calc(var(--w, 0) * 70ms); }
        @keyframes cc-win-in { from { opacity: 0; transform: translateY(18px) scale(.965); } to { opacity: 1; transform: none; } }
        @keyframes cc-view-out { to { opacity: 0; transform: scale(.985); } }
        /* Orbit view */
        .cc-main.cc-orbitview { grid-template-columns: minmax(0, 1fr) 380px; grid-template-rows: auto; align-items: start; }
        .cc-ov-stage { grid-column: 1; }
        .cc-ov-side { grid-column: 2; display: flex; flex-direction: column; gap: 18px; min-width: 0; }
        @media (max-width: 1240px) { .cc-main.cc-orbitview { grid-template-columns: 1fr; } .cc-ov-side { grid-column: 1; } }
        .cc-ov-head { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 8px 18px; }
        .cc-ov-head .cc-sub { margin: -6px 0 6px; }
        .cc-ov-tools { margin-left: auto; display: flex; align-items: center; gap: 12px; }
        .cc-ov-find { display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border-radius: 999px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .40); color: var(--cc-dim); }
        .cc-ov-find input { background: none; border: 0; color: var(--cc-text); font: inherit; width: 170px; outline: none; }
        .cc-ov-find input::placeholder { color: rgba(255, 255, 255, .5); }
        .cc-ov { display: block; width: 100%; height: 72vh; min-height: 420px; margin: 0 auto; overflow: visible; }
        .cc-ov-ring { fill: none; stroke: rgba(255, 255, 255, .055); }
        .cc-ov-ring--hub { stroke: rgba(255, 255, 255, .14); stroke-dasharray: 3 5; }
        .cc-ov-ring--spin { stroke: rgba(94, 234, 212, .38); stroke-dasharray: 2 8; animation: cc-spin 140s linear infinite; transform-origin: 500px 410px; }
        .cc-ov-spoke { fill: none; stroke: var(--c); stroke-opacity: .5; stroke-width: 1.4; }
        .cc-ov-flow { fill: none; stroke: var(--c); stroke-width: 2.4; stroke-linecap: round; stroke-dasharray: .05 .95; animation: cc-ov-flow 3.4s linear infinite; }
        @keyframes cc-ov-flow { from { stroke-dashoffset: 1; } to { stroke-dashoffset: 0; } }
        .cc-ov-link { fill: none; stroke: var(--c); stroke-opacity: .17; stroke-width: .8; transition: opacity .3s; }
        .cc-ov-band { fill: none; stroke: var(--c); stroke-width: 3; stroke-linecap: round; opacity: .8; }
        .cc-ov-group { cursor: pointer; outline: none; transition: opacity .3s; }
        .cc-ov-hub { fill: rgba(0, 0, 0, .6); stroke: var(--c); stroke-width: 1.6; filter: drop-shadow(0 0 6px var(--c)); transition: stroke-width .15s; }
        .cc-ov-group:hover .cc-ov-hub, .cc-ov-group:focus-visible .cc-ov-hub, .cc-ov-group.is-sel .cc-ov-hub { stroke-width: 3.2; }
        .cc-ov-group:focus-visible .cc-ov-label { text-decoration: underline; }
        .cc-ov-hubn { fill: #fff; font-size: 11px; font-weight: 700; text-anchor: middle; dominant-baseline: central; pointer-events: none; }
        .cc-ov-label { fill: #f8fafc; font-size: 14px; font-weight: 650; paint-order: stroke; stroke: rgba(0, 0, 0, .65); stroke-width: 3px; stroke-linejoin: round; }
        .cc-ov-labelsub { fill: var(--c); font-size: 11.5px; font-weight: 500; }
        .cc-ov-d { fill: #8a93a6; stroke: rgba(0, 0, 0, .45); stroke-width: .6; cursor: pointer; transition: opacity .3s, r .15s; }
        .cc-ov-d:hover, .cc-ov-d.is-sel { r: 7; }
        .cc-ov-d.is-sel { stroke: #fff; stroke-width: 2; }
        .cc-ov .is-dim { opacity: .12; }
        .cc-ov-d.cc-od--on { fill: #5eead4; } .cc-ov-d.cc-od--pending { fill: #fbbf24; } .cc-ov-d.cc-od--quarantined { fill: #fb7185; }
        .cc-ov-selring { fill: none; stroke: #fff; stroke-width: 1.4; opacity: 0; pointer-events: none; transform-box: fill-box; transform-origin: center; }
        .cc-ov-selring.is-on { animation: cc-ov-ping 1.6s ease-out infinite; }
        @keyframes cc-ov-ping { from { opacity: .9; transform: scale(.7); } to { opacity: 0; transform: scale(2.4); } }
        .cc-ov-core { pointer-events: none; }
        .cc-ov-core-bg { fill: url(#ccOvCore); stroke: rgba(94, 234, 212, .75); stroke-width: 1.6; filter: drop-shadow(0 0 18px rgba(94, 234, 212, .45)); }
        .cc-ov-core-pulse { fill: none; stroke: rgba(94, 234, 212, .55); stroke-width: 1.2; transform-box: fill-box; transform-origin: center; animation: cc-ov-breathe 4s ease-in-out infinite; }
        @keyframes cc-ov-breathe { 50% { transform: scale(1.14); opacity: .15; } }
        .cc-ov-core-big { fill: #fff; font-size: 24px; font-weight: 800; letter-spacing: .1em; text-anchor: middle; }
        .cc-ov-core-small { fill: #cbd5e1; font-size: 11px; text-anchor: middle; }
        .cc-ov-core-num { fill: #5eead4; font-size: 15px; font-weight: 700; text-anchor: middle; font-variant-numeric: tabular-nums; }
        /* Opening the Orbit: the spokes and bands draw, the hubs pop, then the PCs appear around the circle. */
        .cc-ov.is-play .cc-ov-core { animation: cc-ov-pop .6s cubic-bezier(.3, 1.5, .5, 1) both; transform-box: fill-box; transform-origin: center; }
        .cc-ov.is-play .cc-ov-spoke, .cc-ov.is-play .cc-ov-band { stroke-dasharray: 1; animation: cc-ov-draw .7s ease-out both; animation-delay: .15s; }
        .cc-ov.is-play .cc-ov-band { animation-duration: 1s; animation-delay: .35s; }
        .cc-ov.is-play .cc-ov-hub, .cc-ov.is-play .cc-ov-hubn { animation: cc-ov-pop .5s cubic-bezier(.3, 1.6, .5, 1) both; animation-delay: .35s; transform-box: fill-box; transform-origin: center; }
        .cc-ov.is-play .cc-ov-link { stroke-dasharray: 1; animation: cc-ov-draw .5s ease-out both; animation-delay: calc(.45s + var(--t) * .9s); }
        .cc-ov.is-play .cc-ov-d { animation: cc-ov-pop .45s cubic-bezier(.3, 1.6, .5, 1) both; animation-delay: calc(.55s + var(--t) * .9s); transform-box: fill-box; transform-origin: center; }
        .cc-ov.is-play .cc-ov-label { animation: cc-ov-fade .6s ease-out both; animation-delay: 1.1s; }
        @keyframes cc-ov-pop { from { opacity: 0; transform: scale(0); } }
        @keyframes cc-ov-draw { from { stroke-dashoffset: 1; } to { stroke-dashoffset: 0; } }
        @keyframes cc-ov-fade { from { opacity: 0; } }
        .cc-ov-clear { margin-left: auto; display: inline-grid; place-items: center; width: 28px; height: 28px; border-radius: 8px; border: 1px solid rgba(255, 255, 255, .16); background: rgba(0, 0, 0, .3); color: var(--cc-text); cursor: pointer; }
        .cc-ov-clear[hidden] { display: none; }
        .cc-ov-title { margin: 0 0 12px; font-size: 18px; font-weight: 700; word-break: break-word; }
        .cc-ov-dl { display: grid; grid-template-columns: auto 1fr; gap: 8px 16px; margin: 0 0 14px; font-size: 13px; }
        .cc-ov-dl dt { color: var(--cc-dim); }
        .cc-ov-dl dd { margin: 0; text-align: right; word-break: break-word; }
        .cc-ov-members { list-style: none; margin: 12px 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; max-height: 150px; overflow: auto; }
        .cc-ov-members button { font: inherit; font-size: 12px; color: var(--cc-text); background: rgba(0, 0, 0, .35); border: 1px solid rgba(255, 255, 255, .14); border-radius: 999px; padding: 3px 10px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
        .cc-ov-members button:hover { border-color: rgba(94, 234, 212, .6); }
        .cc-ov-members i, .cc-ov-sw { width: 8px; height: 8px; border-radius: 50%; display: inline-block; flex: none; }
        .cc-ov-sw { background: var(--c); box-shadow: 0 0 8px var(--c); }
        .cc-ov-glist { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
        .cc-ov-glist button { width: 100%; display: grid; grid-template-columns: auto 1fr auto; align-items: center; gap: 4px 10px; padding: 8px 10px; border-radius: 12px; font: inherit; color: var(--cc-text); text-align: left; background: rgba(0, 0, 0, .28); border: 1px solid rgba(255, 255, 255, .10); cursor: pointer; }
        .cc-ov-glist button:hover, .cc-ov-glist button[aria-pressed="true"] { border-color: var(--c); background: rgba(0, 0, 0, .45); }
        .cc-ov-gname { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; }
        .cc-ov-gnum { font-size: 12px; color: var(--cc-dim); font-variant-numeric: tabular-nums; }
        .cc-ov-gbar { grid-column: 1 / -1; height: 3px; border-radius: 3px; background: rgba(255, 255, 255, .10); overflow: hidden; }
        .cc-ov-gbar i { display: block; height: 100%; background: var(--c); }
    </style>
</head>
<body>
<div class="cc-scene" aria-hidden="true">
    <svg viewBox="0 0 1600 1000" preserveAspectRatio="xMidYMid slice">
        <defs>
            <linearGradient id="ccSky" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stop-color="#040915" /><stop offset=".38" stop-color="#16244a" /><stop offset=".55" stop-color="#4a3263" /><stop offset=".64" stop-color="#b8645a" />
                <stop offset=".7" stop-color="#e59a6a" /><stop offset=".72" stop-color="#1b2440" /><stop offset="1" stop-color="#050b18" />
            </linearGradient>
            <linearGradient id="ccM1" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#6d6f96" /><stop offset="1" stop-color="#1a2141" /></linearGradient>
            <linearGradient id="ccM2" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#2e3a63" /><stop offset="1" stop-color="#0d1530" /></linearGradient>
            <linearGradient id="ccM3" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#121c38" /><stop offset="1" stop-color="#070d1e" /></linearGradient>
            <linearGradient id="ccLake" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#3d2f52" stop-opacity=".9" /><stop offset=".35" stop-color="#16203d" /><stop offset="1" stop-color="#040812" /></linearGradient>
            <radialGradient id="ccGlow" cx=".5" cy=".7" r=".5"><stop offset="0" stop-color="#ffb07a" stop-opacity=".45" /><stop offset="1" stop-color="#ffb07a" stop-opacity="0" /></radialGradient>
        </defs>
        <rect width="1600" height="1000" fill="url(#ccSky)" />
        <ellipse cx="820" cy="700" rx="900" ry="200" fill="url(#ccGlow)" />
        <g style="filter: blur(40px)" opacity=".55">
            <ellipse cx="300" cy="230" rx="320" ry="90" fill="#22d3ee" opacity=".35" />
            <ellipse cx="820" cy="170" rx="380" ry="80" fill="#818cf8" opacity=".35" />
            <ellipse cx="1300" cy="250" rx="340" ry="100" fill="#2dd4bf" opacity=".3" />
            <ellipse cx="1050" cy="420" rx="300" ry="80" fill="#f472b6" opacity=".18" />
        </g>
        <g fill="#fff">
            @foreach ([[80, 60, 1.2], [210, 140, .8], [330, 40, 1], [470, 110, 1.4], [590, 70, .7], [720, 150, 1], [860, 50, 1.2], [990, 120, .8], [1110, 30, 1], [1240, 100, 1.3], [1380, 60, .9], [1510, 140, 1.1], [150, 220, .7], [400, 240, .9], [650, 210, .6], [940, 230, .8], [1180, 200, .7], [1450, 250, .9], [40, 300, .6], [1560, 40, .8], [770, 290, .6], [1300, 300, .5]] as $i => [$sx, $sy, $sr])
                <circle class="cc-star" cx="{{ $sx }}" cy="{{ $sy }}" r="{{ $sr }}" opacity=".8" style="animation-delay: {{ ($i % 7) * .7 }}s" />
            @endforeach
        </g>
        <path d="M0 640 L120 520 L190 560 L300 420 L380 500 L470 380 L560 470 L640 360 L720 450 L800 330 L880 430 L960 350 L1050 460 L1140 370 L1230 470 L1320 400 L1420 500 L1520 430 L1600 520 L1600 720 L0 720 Z" fill="url(#ccM1)" opacity=".9" />
        <path d="M300 420 L330 452 L312 448 L300 470 L286 446 L270 456 Z M640 360 L672 398 L652 392 L640 414 L626 390 L608 402 Z M800 330 L834 372 L812 364 L800 392 L786 362 L766 376 Z M960 350 L990 386 L970 380 L958 400 L946 380 L930 390 Z M1140 370 L1168 404 L1150 398 L1140 420 L1128 398 L1112 408 Z" fill="#dfe6f5" opacity=".55" />
        <path d="M0 690 L90 610 L200 660 L320 560 L430 640 L540 580 L650 650 L760 590 L880 660 L1000 600 L1120 670 L1240 590 L1360 660 L1480 610 L1600 670 L1600 730 L0 730 Z" fill="url(#ccM2)" />
        <path d="M0 720 L140 680 L260 705 L420 670 L560 712 L720 684 L860 716 L1020 688 L1180 714 L1340 686 L1480 710 L1600 692 L1600 740 L0 740 Z" fill="url(#ccM3)" />
        <rect y="720" width="1600" height="280" fill="url(#ccLake)" />
        <g opacity=".22" transform="translate(0 1440) scale(1 -1)"><path d="M0 720 L140 680 L260 705 L420 670 L560 712 L720 684 L860 716 L1020 688 L1180 714 L1340 686 L1480 710 L1600 692 L1600 740 L0 740 Z" fill="#0a1226" /></g>
        <g fill="#ffcf8a" opacity=".85">
            @foreach ([[1080, 722], [1092, 724], [1104, 721], [1118, 725], [1300, 719], [1312, 722], [380, 724], [392, 726], [400, 722]] as [$lx, $ly])
                <circle cx="{{ $lx }}" cy="{{ $ly }}" r="1.6" />
                <rect x="{{ $lx - .6 }}" y="{{ $ly + 4 }}" width="1.2" height="26" opacity=".35" />
            @endforeach
        </g>
        <rect y="760" width="1600" height="1" fill="#9fb8e8" opacity=".08" /><rect y="820" width="1600" height="1" fill="#9fb8e8" opacity=".06" />
    </svg>
    <div class="cc-wall" data-cc-wall-layer></div>
</div>

<div class="cc-app">
    <header class="cc-top cc-glass">
        <a class="cc-brand" href="{{ route('admin.command-center') }}">
            @if (($brand['logo_url'] ?? '') !== '')<img src="{{ $brand['logo_url'] }}" alt="" />@else<x-icon name="shield" :size="28" />@endif
            <span translate="no">{{ strtoupper((string) $brand['name']) }}</span>
        </a>
        <span class="cc-tagline">Device management command center</span>
        <span class="cc-pill"><x-icon name="layout-grid" :size="18" /> <span>Command Center</span> <small>Test version</small></span>
        <div class="cc-top-right">
            <span class="flex" style="display:inline-flex;align-items:center;gap:8px"><span class="cc-dot {{ $total > 0 && $online === 0 ? 'cc-dot--warn' : '' }}"></span> <span>Connected</span></span>
            <span class="cc-clock" data-cc-clock translate="no">{{ now()->locale(app()->getLocale())->isoFormat('ddd, MMM D, YYYY  HH:mm') }}</span>
            <button type="button" class="cc-btn cc-sound" aria-pressed="false" data-cc-sound-toggle title="Console sounds"><x-icon name="bell" :size="16" /> <span>Sounds</span></button>
            <div class="cc-wallpaper">
                <button type="button" class="cc-btn" aria-haspopup="true" aria-expanded="false" aria-controls="cc-wall-menu" data-cc-wall-btn><x-icon name="palette" :size="16" /> <span>Wallpaper</span></button>
                <div class="cc-menu cc-glass" id="cc-wall-menu" hidden data-cc-wall-menu>
                    <button type="button" data-cc-wall="painting"><span class="cc-swatch cc-swatch--painting"></span> <span>Painting</span></button>
                    <button type="button" data-cc-wall="warm"><span class="cc-swatch cc-swatch--warm"></span> <span>Golden hour</span></button>
                    <button type="button" data-cc-wall="lake"><span class="cc-swatch cc-swatch--lake"></span> <span>Night lake</span></button>
                    <label class="cc-menu-file"><x-icon name="upload" :size="16" /> <span>Your own picture…</span><input type="file" accept="image/png,image/jpeg,image/webp" class="cc-sr" data-cc-wall-file /></label>
                    <button type="button" data-cc-wall="remove" hidden><x-icon name="trash-2" :size="16" /> <span>Remove your picture</span></button>
                    <label class="cc-menu-range"><span>Glass</span><input type="range" min="0" max="100" step="5" value="0" data-cc-frost /><small><span>See-through</span><span>Frosted</span></small></label>
                    <p class="cc-menu-note">Your picture stays in this browser at full quality and is shown whole, never enlarged. It is not uploaded to the server.</p>
                    <p class="cc-menu-note" hidden data-cc-wall-busy role="status">Keeping your picture…</p>
                    <p class="cc-menu-note" hidden data-cc-wall-error role="alert">This picture could not be used. Choose a PNG, JPEG or WebP image of at most 25 MB.</p>
                    <p class="cc-menu-note" hidden data-cc-wall-full role="alert">This browser could not keep the picture. Free some space in the browser or choose a smaller picture.</p>
                </div>
            </div>
            <a class="cc-btn" href="{{ route('admin.dashboard') }}" onclick="try { localStorage.setItem('dms-ui', 'classic'); } catch (e) {}"><x-icon name="layout-dashboard" :size="16" /> <span>Classic view</span></a>
            <form method="POST" action="{{ route('admin.logout') }}" style="margin:0">@csrf<button type="submit" class="cc-btn" title="Sign out"><x-icon name="log-out" :size="16" /><span class="cc-sr">Sign out</span></button></form>
        </div>
    </header>

    <nav class="cc-rail cc-glass" aria-label="Sections">
        <a href="{{ route('admin.command-center') }}" aria-current="page" title="Command Center" data-cc-go="overview"><x-icon name="layout-grid" :size="20" /><span class="cc-sr">Command Center</span></a>
        @if ($orbitView !== null)<a href="#orbit" title="Fleet orbit" data-cc-go="orbit"><x-icon name="circle-dashed" :size="20" /><span class="cc-sr">Fleet orbit</span></a>@endif
        @foreach ($rail as [$icon, $label, $url])
            <a href="{{ $url }}" title="{{ $label }}"><x-icon :name="$icon" :size="20" /><span class="cc-sr">{{ $label }}</span></a>
        @endforeach
    </nav>

    <main class="cc-main cc-view" data-cc-view="overview" data-cc-refresh>
        <aside class="cc-side">
            <section class="cc-panel cc-glass" aria-labelledby="cc-areas">
                <h2 class="cc-h" id="cc-areas"><x-icon name="layers" :size="18" /> <span>Areas</span></h2>
                <ul class="cc-nav">
                    @if ($can('devices.read'))<li><a href="{{ route('admin.devices') }}"><x-icon name="monitor" :size="18" /> <span>Devices</span> <span class="cc-count" translate="no">{{ $total }}</span></a></li>@endif
                    @if ($can('groups.read') || $can('devices.read'))<li><a href="{{ route('admin.groups') }}"><x-icon name="boxes" :size="18" /> <span>Groups</span> <span class="cc-count" translate="no">{{ count($groupOptions ?? []) }}</span></a></li>@endif
                    @if ($can('jobs.read'))<li><a href="{{ route('admin.jobs') }}"><x-icon name="zap" :size="18" /> <span>Jobs</span> <span class="cc-count" translate="no">{{ $activeJobs }}</span></a></li>@endif
                    @if ($can('policies.read'))<li><a href="{{ route('admin.policies') }}"><x-icon name="shield-check" :size="18" /> <span>Policies</span> <span class="cc-count" translate="no">{{ (int) $m['policies_total'] }}</span></a></li>@endif
                    @if ($can('packages.read'))<li><a href="{{ route('admin.packages') }}"><x-icon name="package" :size="18" /> <span>Software</span> <span class="cc-count" translate="no">{{ (int) $m['packages_total'] }}</span></a></li>@endif
                    @if ($power !== null)<li><a href="{{ route('admin.power.index') }}"><x-icon name="power" :size="18" /> <span>Power schedules</span> <span class="cc-count" translate="no">{{ (int) $power['total'] }}</span></a></li>@endif
                </ul>
            </section>

            <section class="cc-panel cc-glass" aria-labelledby="cc-server">
                <h2 class="cc-h" id="cc-server"><x-icon name="activity" :size="18" /> <span>Server resources</span></h2>
                @if ($serverResources === null)
                    <p class="cc-na">Shown to people who manage settings.</p>
                @else
                    @foreach ([['cpu', 'Processor load'], ['memory', 'Memory'], ['disk', 'Disk']] as [$key, $label])
                        @php $r = $serverResources[$key]; $tone = $r === null ? '' : ($r['percent'] >= 90 ? 'cc-bar--bad' : ($r['percent'] >= 75 ? 'cc-bar--warn' : '')); @endphp
                        <div class="cc-meter" data-cc-resource="{{ $key }}">
                            <div class="cc-meter-top"><span>{{ $label }}</span>
                                @if ($r === null)<span class="cc-na">Not available on this server</span>
                                @elseif ($key === 'cpu')<span translate="no">{{ $pct($r['percent']) }}</span>
                                @else<span translate="no">{{ $bytes($r['used']) }} / {{ $bytes($r['total']) }}</span>@endif
                            </div>
                            <div class="cc-bar {{ $tone }}"><i style="width: {{ $r['percent'] ?? 0 }}%"></i></div>
                        </div>
                    @endforeach
                @endif
            </section>

            @if ($attention !== [])
                <section class="cc-panel cc-glass" aria-labelledby="cc-attn">
                    <h2 class="cc-h" id="cc-attn"><x-icon name="triangle-alert" :size="18" /> <span>Needs attention</span></h2>
                    <ul class="cc-attn">
                        @foreach ($attention as [$text, $url])
                            <li>@if ($url)<a href="{{ $url }}"><x-icon name="arrow-right" :size="16" /> <span>{{ $text }}</span></a>@else<a><x-icon name="triangle-alert" :size="16" /> <span>{{ $text }}</span></a>@endif</li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </aside>

        <section class="cc-hero cc-glass" aria-label="Status">
            <span class="cc-hero-icon"><x-icon name="shield" :size="28" /></span>
            <div>
                <h1><span>{{ $greeting }}</span>@if ($firstName !== '')<span>,</span> <span translate="no">{{ $firstName }}</span>@endif</h1>
                <p>@if ($attention === [])DMS is operational and ready.@else{{ count($attention) }} item(s) need attention.@endif</p>
            </div>
            <div class="cc-hero-stats">
                <div class="cc-stat"><span class="cc-dot {{ $attention === [] ? '' : 'cc-dot--warn' }}"></span><div><b>{{ $attention === [] ? 'Operational' : 'Needs attention' }}</b><span>{{ $healthCounted > 0 ? $healthPass.' of '.$healthCounted.' checks passed' : 'No health check yet' }}</span></div></div>
                <div class="cc-stat"><x-icon name="monitor-check" :size="22" /><div><b>{{ $online }} online</b><span>{{ $total }} managed devices</span></div></div>
                <div class="cc-stat"><x-icon name="zap" :size="22" /><div><b>{{ $activeJobs }} active jobs</b><span>{{ $running }} running right now</span></div></div>
            </div>
        </section>

        <div class="cc-center">
            <section class="cc-panel cc-glass" aria-labelledby="cc-graph-h">
                <h2 class="cc-h" id="cc-graph-h"><x-icon name="network" :size="18" /> <span>Control graph</span> <span class="cc-live"><span class="cc-dot"></span> <span>Live</span></span></h2>
                <p class="cc-sub">Every area DMS runs, with its live state. Select an area to open it.</p>
                <div class="cc-graph-wrap">
                    <svg class="cc-wires" data-cc-wires aria-hidden="true"></svg>
                    <div class="cc-graph" data-cc-graph>
                        @foreach ($nodes as $node)
                            @php $tag = $node['url'] ? 'a' : 'div'; $barTone = ['warn' => 'cc-bar--warn', 'bad' => 'cc-bar--bad'][$node['tone']] ?? ''; @endphp
                            <{{ $tag }} class="cc-node cc-n-{{ $node['key'] }}" data-cc-node @if ($node['url']) href="{{ $node['url'] }}" @endif>
                                <div class="cc-node-top">
                                    <x-icon :name="$node['icon']" :size="24" />
                                    <div><div class="cc-node-title">{{ $node['title'] }}</div>
                                        <div class="cc-node-state"><span class="cc-dot cc-dot--{{ $node['tone'] }}"></span> <span>{{ $toneWord[$node['tone']] }}</span></div></div>
                                </div>
                                <p class="cc-node-line">{{ $node['line'] }}</p>
                                <div class="cc-node-bar"><div class="cc-bar {{ $barTone }}"><i style="width: {{ $node['percent'] ?? 0 }}%"></i></div> <b translate="no">{{ $pct($node['percent']) }}</b></div>
                            </{{ $tag }}>
                        @endforeach
                        <div class="cc-core" data-cc-core>
                            @if ($orbit !== [])
                                <svg class="cc-orbit" viewBox="0 0 340 340" aria-label="Devices around the core" role="img">
                                    <circle cx="170" cy="170" r="108" class="cc-orbit-ring" />
                                    <circle cx="170" cy="170" r="158" class="cc-orbit-ring cc-orbit-ring--dash" />
                                    <g class="cc-orbit-spin">
                                        @foreach ($orbit as $o)
                                            <a href="{{ route('admin.devices.show', ['deviceId' => $o['id']]) }}"><circle cx="{{ $o['x'] }}" cy="{{ $o['y'] }}" r="{{ $dotR }}" class="cc-od cc-od--{{ $o['state'] }}"><title translate="no">{{ $o['name'] }}{{ $o['group'] ? ' · '.$o['group'] : '' }}</title></circle></a>
                                        @endforeach
                                    </g>
                                </svg>
                            @endif
                            <div>
                                <x-icon name="shield" :size="34" />
                                <b translate="no">{{ $brand['name'] }}</b>
                                <span>Core</span><br />
                                <em><span class="cc-dot {{ $attention === [] ? '' : 'cc-dot--warn' }}"></span> <span>{{ $attention === [] ? 'Active' : 'Attention' }}</span></em>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="cc-panel cc-glass" aria-labelledby="cc-fleet-h">
                <h2 class="cc-h" id="cc-fleet-h"><x-icon name="layout-grid" :size="18" /> <span>Fleet map</span></h2>
                <p class="cc-sub">One square per device. Select a square to open the device.</p>
                <div class="cc-fleet">
                    <div>
                        <div class="cc-dots" role="list" aria-label="Devices">
                            @if ($fleetDots === null)
                                <span class="cc-empty">Shown to people who may read devices.</span>
                            @endif
                            @forelse ($dots as $dot)
                                <a role="listitem" class="{{ $dot['state'] }}" href="{{ route('admin.devices.show', ['deviceId' => $dot['id']]) }}" title="{{ $dot['name'] }}" translate="no"><span class="cc-sr">{{ $dot['name'] }}</span></a>
                            @empty
                                @if ($fleetDots !== null)<span class="cc-empty">No devices enrolled yet.</span>@endif
                            @endforelse
                        </div>
                        <div class="cc-legend">
                            <span><i class="cc-sw" style="background:var(--cc-cyan)"></i> <span>Online</span></span>
                            <span><i class="cc-sw" style="background:var(--cc-idle);opacity:.6"></i> <span>Offline</span></span>
                            <span><i class="cc-sw" style="background:var(--cc-warn)"></i> <span>Waiting to enroll</span></span>
                            <span><i class="cc-sw" style="background:var(--cc-bad)"></i> <span>Quarantined</span></span>
                            @if ($total > count($dots))<span>{{ count($dots) }} of {{ $total }} devices shown</span>@endif
                        </div>
                    </div>
                    <ul class="cc-kv">
                        <li><span class="cc-dot"></span> <span>Fleet</span> <b>{{ $total === 0 ? 'Empty' : ($quarantined > 0 ? 'Attention' : 'Healthy') }}</b></li>
                        <li><x-icon name="monitor-check" :size="16" /> <span>Online</span> <b translate="no">{{ $online }}</b></li>
                        <li><x-icon name="monitor" :size="16" /> <span>Offline</span> <b translate="no">{{ $offline }}</b></li>
                        <li><x-icon name="clock" :size="16" /> <span>Waiting to enroll</span> <b translate="no">{{ $pending }}</b></li>
                        <li><x-icon name="zap" :size="16" /> <span>Job success, 7 days</span> <b translate="no">{{ $pct($successRate) }}</b></li>
                        <li><x-icon name="refresh-cw" :size="16" /> <span>Check-in window</span> <b>{{ (int) $m['online_window_minutes'] }} min</b></li>
                    </ul>
                </div>
            </section>
        </div>

        <div class="cc-right">
            <section class="cc-panel cc-glass" aria-label="Console">
                <div class="cc-tabs" role="tablist">
                    <button type="button" role="tab" aria-selected="true" aria-controls="cc-t-jobs" id="cc-tab-jobs" data-cc-tab><x-icon name="zap" :size="16" /> <span>Jobs</span></button>
                    <button type="button" role="tab" aria-selected="false" aria-controls="cc-t-health" id="cc-tab-health" data-cc-tab tabindex="-1"><x-icon name="heart-pulse" :size="16" /> <span>Health</span></button>
                    <button type="button" role="tab" aria-selected="false" aria-controls="cc-t-fleet" id="cc-tab-fleet" data-cc-tab tabindex="-1"><x-icon name="monitor" :size="16" /> <span>Fleet</span></button>
                </div>
                <div class="cc-term" role="tabpanel" id="cc-t-jobs" aria-labelledby="cc-tab-jobs" translate="no"><span class="p">dms$</span> jobs --latest
<span class="dim">{{ $pad($tr('TIME'), 7) }}{{ $pad($tr('STATUS'), 11) }}{{ $pad($tr('JOB'), 27) }}{{ $tr('PC') }}</span>
@forelse ($latestRuns as $run)
@php $cls = ['success' => 'ok', 'failed' => 'bad', 'running' => 'p', 'pending' => 'warn', 'acked' => 'warn'][$run['status']] ?? 'dim'; $job = $cut(trim($tr($run['title']).($run['detail'] ? ': '.$run['detail'] : '')), 26); @endphp
{{ $pad($time($run['at']), 7) }}<span class="{{ $cls }}">{{ $pad($tr($statusWord[$run['status']] ?? $run['status']), 11) }}</span>{{ $pad($job, 27) }}{{ $cut((string) ($run['device'] ?? '–'), 18) }}
@empty
<span class="dim">{{ $tr('no job runs yet') }}</span>
@endforelse
<span class="p">dms$</span> <span class="cc-caret"></span></div>
                <div class="cc-term" role="tabpanel" id="cc-t-health" aria-labelledby="cc-tab-health" hidden translate="no"><span class="p">dms$</span> health --last
@if ($systemHealth === null)
<span class="dim">{{ $tr('shown to people who manage settings') }}</span>
@elseif ($healthRows->isEmpty())
<span class="dim">{{ $tr('no health check has run yet') }}</span>
@else
@foreach ($healthRows as $row)
@php $cls = ['pass' => 'ok', 'warn' => 'warn', 'fail' => 'bad'][$row['status']] ?? 'dim'; @endphp
<span class="{{ $cls }}">{{ $pad($tr(strtoupper($row['status'])), 7) }}</span>{{ $cut($tr($row['label']), 46) }}
@endforeach
<span class="dim">{{ $tr('checked') }} {{ $systemHealth['at'] ? $day($systemHealth['at']).' '.$time($systemHealth['at']) : '' }}</span>
@endif
<span class="p">dms$</span> <span class="cc-caret"></span></div>
                <div class="cc-term" role="tabpanel" id="cc-t-fleet" aria-labelledby="cc-tab-fleet" hidden translate="no"><span class="p">dms$</span> fleet --summary
{{ $pad($tr('managed'), 15) }}{{ $total }}
{{ $pad($tr('online'), 15) }}<span class="ok">{{ $online }}</span>
{{ $pad($tr('offline'), 15) }}<span class="dim">{{ $offline }}</span>
{{ $pad($tr('enrolling'), 15) }}<span class="warn">{{ $pending }}</span>
{{ $pad($tr('quarantined'), 15) }}<span class="{{ $quarantined > 0 ? 'bad' : 'dim' }}">{{ $quarantined }}</span>
{{ $pad($tr('compliance'), 15) }}{{ $complianceRate === null ? '–' : round($complianceRate).'%' }}
{{ $pad($tr('security'), 15) }}{{ $score }}%
{{ $pad($tr('policies'), 15) }}{{ (int) $m['policies_total'] }}
{{ $pad($tr('packages'), 15) }}{{ (int) $m['packages_total'] }}
<span class="p">dms$</span> <span class="cc-caret"></span></div>
                @if ($can('jobs.read'))<a class="cc-more" href="{{ route('admin.jobs') }}"><span>Open jobs</span> <x-icon name="arrow-right" :size="14" /></a>@endif
            </section>

            <section class="cc-panel cc-glass" aria-labelledby="cc-stream-h">
                <h2 class="cc-h" id="cc-stream-h"><x-icon name="activity" :size="18" /> <span>Activity stream</span> <span class="cc-live"><span class="cc-dot"></span> <span>Live</span></span></h2>
                @if ($recentActivity === null)
                    <p class="cc-empty">Shown to people who may read the audit log.</p>
                @elseif ($recentActivity === [])
                    <p class="cc-empty">No activity yet. Changes made in DMS are recorded here.</p>
                @else
                    <ul class="cc-stream">
                        @foreach ($recentActivity as $ev)
                            <li>
                                <time translate="no" datetime="{{ $ev['at']?->toIso8601String() }}">{{ $time($ev['at']) }}</time>
                                <x-icon :name="$ev['icon']" :size="16" />
                                <span>
                                    @if ($ev['label'] !== null)<b>{{ $ev['label'] }}</b>@else<b class="font-mono" translate="no">{{ $ev['action'] }}</b>@endif
                                    @if (($ev['count'] ?? 1) > 1)<span class="cc-who" translate="no"> ×{{ $ev['count'] }}</span>@endif
                                    @if ($ev['actor'] !== null)<br /><span class="cc-who" translate="no">{{ $ev['actor'] }}</span>@endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    <a class="cc-more" href="{{ route('admin.audit') }}"><span>View activity history</span> <x-icon name="arrow-right" :size="14" /></a>
                @endif
            </section>
        </div>
    </main>

    @if ($orbitView !== null)
        @php
            $ov = $orbitView;
            $ovCounts = ['on' => 0, 'off' => 0, 'pending' => 0, 'quarantined' => 0];
            foreach ($ov['devices'] as $d) { $ovCounts[$d['state']] = ($ovCounts[$d['state']] ?? 0) + 1; }
            $ovStates = [['on', 'Online', 'var(--cc-cyan)'], ['off', 'Offline', 'var(--cc-idle)'], ['pending', 'Waiting to enroll', 'var(--cc-warn)'], ['quarantined', 'Quarantined', 'var(--cc-bad)']];
            $ovSeen = function (?string $iso): string {
                if ($iso === null || $iso === '') { return ''; }
                $at = \Illuminate\Support\Carbon::parse($iso)->setTimezone(config('app.timezone'))->locale(app()->getLocale());

                return $at->isToday() ? $at->isoFormat('HH:mm') : $at->isoFormat('MMM D, HH:mm');
            };
            $ovGroupName = fn (array $g): string => $g['kind'] === 'group' ? (string) $g['name'] : ($g['kind'] === 'other' ? 'Other groups' : 'No group');
            $ovRings = [];
            for ($r = \App\Services\Dashboard\FleetOrbit::FIRST_RING; $r <= $ov['labelRadius'] - 30; $r += \App\Services\Dashboard\FleetOrbit::RING_STEP) { $ovRings[] = $r; }
            $ovCx = \App\Services\Dashboard\FleetOrbit::CX;
            $ovCy = \App\Services\Dashboard\FleetOrbit::CY;
        @endphp
        <main class="cc-main cc-view cc-orbitview" data-cc-view="orbit" data-cc-orbit-view hidden>
            <section class="cc-panel cc-glass cc-ov-stage" aria-labelledby="cc-ov-h">
                <div class="cc-ov-head">
                    <div>
                        <h2 class="cc-h" id="cc-ov-h"><x-icon name="circle-dashed" :size="18" /> <span>Fleet orbit</span></h2>
                        <p class="cc-sub">Every PC around DMS, grouped by device group. Select a PC or a group to see it here.</p>
                    </div>
                    <div class="cc-ov-tools">
                        <label class="cc-ov-find"><x-icon name="search" :size="16" /><span class="cc-sr">Find a PC</span><input type="search" placeholder="Find a PC…" maxlength="60" autocomplete="off" data-cc-ov-find /></label>
                        <span class="cc-live"><span class="cc-dot"></span> <span>Live</span></span>
                    </div>
                </div>
                @if ($ov['devices'] === [])
                    <p class="cc-empty">No devices enrolled yet.</p>
                @else
                    <svg class="cc-ov" viewBox="{{ $ov['viewBox'] }}" role="group" aria-label="Fleet orbit" data-cc-ov>
                        <defs>
                            <radialGradient id="ccOvCore" cx=".5" cy=".4" r=".6"><stop offset="0" stop-color="#5eead4" stop-opacity=".35" /><stop offset=".55" stop-color="#0b1a22" stop-opacity=".85" /><stop offset="1" stop-color="#000" stop-opacity=".9" /></radialGradient>
                        </defs>
                        @foreach ($ovRings as $r)<circle class="cc-ov-ring" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="{{ $r }}" />@endforeach
                        <circle class="cc-ov-ring cc-ov-ring--spin" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="{{ $ov['labelRadius'] - 14 }}" />
                        <circle class="cc-ov-ring cc-ov-ring--hub" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="{{ \App\Services\Dashboard\FleetOrbit::HUB_R }}" />
                        <g class="cc-ov-links">
                            @foreach ($ov['groups'] as $g)
                                <path class="cc-ov-spoke" data-gk="{{ $g['key'] }}" style="--c: {{ $g['color'] }}" pathLength="1" d="M{{ $ovCx }} {{ $ovCy }} L{{ $g['hub']['x'] }} {{ $g['hub']['y'] }}" />
                                <path class="cc-ov-flow" data-gk="{{ $g['key'] }}" style="--c: {{ $g['color'] }}; animation-delay: {{ $loop->index * .4 }}s" pathLength="1" d="M{{ $ovCx }} {{ $ovCy }} L{{ $g['hub']['x'] }} {{ $g['hub']['y'] }}" />
                            @endforeach
                            @php $ovHub = collect($ov['groups'])->keyBy('key'); @endphp
                            @foreach ($ov['devices'] as $d)
                                <path class="cc-ov-link" data-gk="{{ $d['gk'] }}" style="--c: {{ $ovHub[$d['gk']]['color'] }}; --t: {{ $d['t'] }}" pathLength="1" d="M{{ $ovHub[$d['gk']]['hub']['x'] }} {{ $ovHub[$d['gk']]['hub']['y'] }} L{{ $d['x'] }} {{ $d['y'] }}" />
                            @endforeach
                        </g>
                        @foreach ($ov['groups'] as $g)
                            <g class="cc-ov-group" data-gk="{{ $g['key'] }}" @if ($g['kind'] === 'group' && $can('groups.read')) data-url="{{ route('admin.groups.show', ['groupId' => $g['id']]) }}" @endif style="--c: {{ $g['color'] }}" tabindex="0" role="button" aria-label="{{ $ovGroupName($g) }}">
                                <path class="cc-ov-band" pathLength="1" d="{{ $g['arc'] }}" />
                                <circle class="cc-ov-hub" cx="{{ $g['hub']['x'] }}" cy="{{ $g['hub']['y'] }}" r="15" />
                                <text class="cc-ov-hubn" x="{{ $g['hub']['x'] }}" y="{{ $g['hub']['y'] }}" translate="no">{{ $g['count'] }}</text>
                                <text class="cc-ov-label" x="{{ $g['label']['x'] }}" y="{{ $g['label']['y'] }}" text-anchor="{{ $g['label']['anchor'] }}"><tspan @if ($g['kind'] === 'group') translate="no" @endif>{{ \Illuminate\Support\Str::limit($ovGroupName($g), 24) }}</tspan><tspan class="cc-ov-labelsub" x="{{ $g['label']['x'] }}" dy="16">{{ $g['counts']['on'] }} of {{ $g['count'] }} online</tspan></text>
                            </g>
                        @endforeach
                        <circle class="cc-ov-selring" cx="0" cy="0" r="9" data-cc-ov-selring />
                        <g class="cc-ov-dots">
                            @foreach ($ov['devices'] as $d)
                                <circle class="cc-ov-d cc-od--{{ $d['state'] }}" cx="{{ $d['x'] }}" cy="{{ $d['y'] }}" r="{{ $ov['dot'] }}" style="--t: {{ $d['t'] }}" data-id="{{ $d['id'] }}" data-gk="{{ $d['gk'] }}" data-state="{{ $d['state'] }}" data-name="{{ $d['name'] }}" data-seen="{{ $ovSeen($d['seen'] ?? null) }}" data-os="{{ $d['os'] ?? '' }}" data-agent="{{ $d['agent'] ?? '' }}" data-url="{{ route('admin.devices.show', ['deviceId' => $d['id']]) }}"><title translate="no">{{ $d['name'] }}</title></circle>
                            @endforeach
                        </g>
                        <g class="cc-ov-core" data-cc-ov-core>
                            <circle class="cc-ov-core-pulse" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="64" />
                            <circle class="cc-ov-core-bg" cx="{{ $ovCx }}" cy="{{ $ovCy }}" r="56" />
                            <text class="cc-ov-core-big" x="{{ $ovCx }}" y="{{ $ovCy - 8 }}" translate="no">{{ strtoupper((string) $brand['name']) }}</text>
                            <text class="cc-ov-core-num" x="{{ $ovCx }}" y="{{ $ovCy + 14 }}" translate="no" data-cc-ov-coreline>{{ $ovCounts['on'] }}/{{ count($ov['devices']) }}</text>
                            <text class="cc-ov-core-small" x="{{ $ovCx }}" y="{{ $ovCy + 30 }}">online</text>
                        </g>
                    </svg>
                    <div class="cc-legend">
                        @foreach ($ovStates as [$k, $label, $color])<span><i class="cc-sw" style="background: {{ $color }}"></i> <span>{{ $label }}</span></span>@endforeach
                        @if ($total > count($ov['devices']))<span>{{ count($ov['devices']) }} of {{ $total }} devices shown</span>@endif
                    </div>
                @endif
            </section>

            <div class="cc-ov-side">
                <section class="cc-panel cc-glass" aria-labelledby="cc-ov-sel-h" aria-live="polite" data-cc-ov-insp>
                    <h2 class="cc-h" id="cc-ov-sel-h"><x-icon name="target" :size="18" /> <span>Selected</span> <button type="button" class="cc-ov-clear" data-cc-ov-clear hidden title="Clear selection"><x-icon name="x" :size="16" /><span class="cc-sr">Clear selection</span></button></h2>
                    <div data-cc-ov-none>
                        <p class="cc-na">Select a PC or a group on the orbit.</p>
                        <ul class="cc-kv">
                            <li><x-icon name="monitor" :size="16" /> <span>Devices</span> <b translate="no">{{ count($ov['devices']) }}</b></li>
                            @foreach ($ovStates as [$k, $label, $color])<li><i class="cc-sw" style="background: {{ $color }}"></i> <span>{{ $label }}</span> <b translate="no" data-cc-ov-sum="{{ $k }}">{{ $ovCounts[$k] }}</b></li>@endforeach
                        </ul>
                    </div>
                    <div data-cc-ov-device hidden>
                        <h3 class="cc-ov-title" translate="no" data-v="name"></h3>
                        <dl class="cc-ov-dl">
                            <dt>Status</dt><dd data-v="state"></dd>
                            <dt>Group</dt><dd data-v="group"></dd>
                            <dt>Last seen</dt><dd data-v="seen" translate="no"></dd>
                            <dt>Operating system</dt><dd data-v="os" translate="no"></dd>
                            <dt>Agent version</dt><dd data-v="agent" translate="no"></dd>
                        </dl>
                        <a class="cc-btn" href="#" data-v-href="url"><x-icon name="arrow-right" :size="16" /> <span>Open device</span></a>
                    </div>
                    <div data-cc-ov-group hidden>
                        <h3 class="cc-ov-title" data-v="name"></h3>
                        <ul class="cc-kv">
                            <li><x-icon name="monitor" :size="16" /> <span>Devices</span> <b translate="no" data-v="count"></b></li>
                            @foreach ($ovStates as [$k, $label, $color])<li><i class="cc-sw" style="background: {{ $color }}"></i> <span>{{ $label }}</span> <b translate="no" data-v="{{ $k }}"></b></li>@endforeach
                        </ul>
                        <ul class="cc-ov-members" translate="no" data-v="members"></ul>
                        <a class="cc-btn" href="#" data-v-href="url"><x-icon name="arrow-right" :size="16" /> <span>Open group</span></a>
                    </div>
                    <div hidden data-cc-ov-words>
                        @foreach ($ovStates as [$k, $label])<span data-cc-w="{{ $k }}">{{ $label }}</span>@endforeach
                        <span data-cc-w="never">Never</span>
                    </div>
                </section>

                <section class="cc-panel cc-glass" aria-labelledby="cc-ov-groups-h">
                    <h2 class="cc-h" id="cc-ov-groups-h"><x-icon name="boxes" :size="18" /> <span>Groups</span></h2>
                    @if ($ov['groups'] === [])
                        <p class="cc-na">No devices enrolled yet.</p>
                    @else
                        <ul class="cc-ov-glist" data-cc-ov-glist>
                            @foreach ($ov['groups'] as $g)
                                <li><button type="button" data-cc-ov-pick="{{ $g['key'] }}" style="--c: {{ $g['color'] }}">
                                    <i class="cc-ov-sw"></i>
                                    <span class="cc-ov-gname" @if ($g['kind'] === 'group') translate="no" @endif data-cc-ov-gname>{{ $ovGroupName($g) }}</span>
                                    <span class="cc-ov-gnum" translate="no">{{ $g['counts']['on'] }}/{{ $g['count'] }}</span>
                                    <span class="cc-ov-gbar"><i style="width: {{ $g['count'] > 0 ? round($g['counts']['on'] / $g['count'] * 100) : 0 }}%"></i></span>
                                </button></li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>
        </main>
    @endif

    <div class="cc-bottom cc-glass">
        <form class="cc-search" role="search" @if ($can('devices.read')) action="{{ route('admin.devices') }}" @endif method="GET" data-cc-search data-cc-search-url="{{ route('admin.search') }}" autocomplete="off">
            <x-icon name="sparkles" :size="20" />
            <label for="cc-q" class="cc-sr">Search devices, people, groups and software</label>
            <input id="cc-q" name="q" type="search" placeholder="Search devices, people, groups and software…" maxlength="100" data-cc-q aria-controls="cc-results" aria-autocomplete="list" />
            <button type="submit" class="cc-go" title="Search"><x-icon name="arrow-right" :size="18" /><span class="cc-sr">Search</span></button>
            <ul class="cc-results" id="cc-results" role="listbox" hidden data-cc-results></ul>
        </form>
        <div class="cc-chips">
            <span class="cc-chip"><x-icon name="monitor-check" :size="16" /> <b translate="no">{{ $online }}</b> <span>online</span></span>
            <span class="cc-chip"><x-icon name="zap" :size="16" /> <b translate="no">{{ $running }}</b> <span>running</span></span>
            @if (($serverResources['disk'] ?? null) !== null)<span class="cc-chip"><x-icon name="hard-drive" :size="16" /> <b translate="no">{{ $bytes($serverResources['disk']['total'] - $serverResources['disk']['used']) }}</b> <span>free</span></span>@endif
        </div>
    </div>
</div>

<script>
(() => {
    // Wallpaper: the painting, golden hour, night lake, or a picture of your own that stays in this browser at full quality
    // (partials/wallpaper-picture keeps the file as it is and draws it whole, never enlarged).
    const root = document.documentElement;
    const pictures = window.dmsWallpaper;
    const wallBtn = document.querySelector('[data-cc-wall-btn]');
    const wallMenu = document.querySelector('[data-cc-wall-menu]');
    const wallFile = document.querySelector('[data-cc-wall-file]');
    const wallRemove = document.querySelector('[data-cc-wall="remove"]');
    const wallError = document.querySelector('[data-cc-wall-error]');
    const wallFull = document.querySelector('[data-cc-wall-full]');
    const wallBusy = document.querySelector('[data-cc-wall-busy]');
    const store = { get: (k) => { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: (k, v) => { try { localStorage.setItem(k, v); return true; } catch (e) { return false; } }, del: (k) => { try { localStorage.removeItem(k); } catch (e) {} } };
    const applyWall = (w) => {
        const has = !!(pictures && pictures.has());
        if (w === 'custom' && !has) w = 'warm';
        root.dataset.ccWall = w;
        wallRemove.hidden = !has;
        document.querySelectorAll('[data-cc-wall]').forEach((b) => b.setAttribute('aria-pressed', b.dataset.ccWall === w ? 'true' : 'false'));
    };
    applyWall(root.dataset.ccWall || 'warm');
    const frost = document.querySelector('[data-cc-frost]');
    if (frost) {
        const saved = parseInt(store.get('dms.cc.frost') || '0', 10);
        frost.value = String(saved >= 0 && saved <= 100 ? saved : 0);
        frost.addEventListener('input', () => { root.style.setProperty('--cc-frost', String(frost.value / 100)); store.set('dms.cc.frost', frost.value); });
    }
    wallBtn?.addEventListener('click', () => { const open = wallMenu.hidden; wallMenu.hidden = !open; wallBtn.setAttribute('aria-expanded', open ? 'true' : 'false'); });
    document.addEventListener('click', (e) => { if (!wallMenu.hidden && !wallMenu.contains(e.target) && !wallBtn.contains(e.target)) { wallMenu.hidden = true; wallBtn.setAttribute('aria-expanded', 'false'); } });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !wallMenu.hidden) { wallMenu.hidden = true; wallBtn.setAttribute('aria-expanded', 'false'); wallBtn.focus(); } });
    wallMenu?.querySelectorAll('button[data-cc-wall]').forEach((b) => b.addEventListener('click', () => {
        if (b.dataset.ccWall === 'remove') { store.set('dms.cc.wallpaper', 'warm'); pictures?.remove(); applyWall('warm'); return; }
        store.set('dms.cc.wallpaper', b.dataset.ccWall); applyWall(b.dataset.ccWall);
    }));
    wallFile?.addEventListener('change', () => {
        const file = wallFile.files && wallFile.files[0];
        wallFile.value = '';
        wallError.hidden = true; wallFull.hidden = true;
        if (!file || !pictures) { wallError.hidden = !file; return; }
        wallBusy.hidden = false;
        pictures.save(file).then(() => {
            store.set('dms.cc.wallpaper', 'custom'); applyWall('custom');
        }).catch((e) => {
            (e && e.message === 'storage' ? wallFull : wallError).hidden = false;
        }).finally(() => { wallBusy.hidden = true; });
    });

    // Console sounds: short square-wave blips like an old game console. Off by default; the choice is kept in this browser.
    const soundBtn = document.querySelector('[data-cc-sound-toggle]');
    let audio = null;
    let soundOn = store.get('dms.cc.sounds') === 'on';
    const tone = (freqs, dur = .06, type = 'square', vol = .045) => {
        if (!soundOn) return;
        try {
            audio = audio || new (window.AudioContext || window.webkitAudioContext)();
            let t = audio.currentTime;
            freqs.forEach((f) => {
                const o = audio.createOscillator(); const g = audio.createGain();
                o.type = type; o.frequency.setValueAtTime(f, t);
                g.gain.setValueAtTime(vol, t); g.gain.exponentialRampToValueAtTime(.0001, t + dur);
                o.connect(g).connect(audio.destination); o.start(t); o.stop(t + dur + .02);
                t += dur * .9;
            });
        } catch (e) { /* no audio on this browser */ }
    };
    const sounds = { hover: () => tone([1320], .025, 'square', .02), click: () => tone([880, 1320], .05), tick: () => tone([1760], .02, 'square', .015),
        open: () => tone([660, 880, 1320], .07), on: () => tone([523, 659, 784, 1047], .08, 'square', .04), off: () => tone([784, 523], .08, 'square', .035) };
    const paintSound = () => { soundBtn?.setAttribute('aria-pressed', soundOn ? 'true' : 'false'); };
    paintSound();
    soundBtn?.addEventListener('click', () => {
        if (soundOn) { sounds.off(); soundOn = false; } else { soundOn = true; sounds.on(); }
        store.set('dms.cc.sounds', soundOn ? 'on' : 'off'); paintSound();
    });
    let lastHover = null;
    document.addEventListener('pointerover', (e) => {
        const el = e.target.closest('a.cc-node, .cc-rail a, .cc-nav a, .cc-tabs button, .cc-btn, .cc-orbit a, .cc-dots a, .cc-menu button, .cc-ov-d, .cc-ov-group, .cc-ov-glist button, .cc-ov-members button');
        if (el && el !== lastHover) { lastHover = el; el.closest('.cc-orbit, .cc-dots') || el.classList.contains('cc-ov-d') ? sounds.tick() : sounds.hover(); }
        if (!el) lastHover = null;
    });
    document.addEventListener('click', (e) => {
        if (e.target.closest('[data-cc-sound-toggle]')) return;
        if (e.target.closest('[data-cc-wall-btn], [data-cc-go]')) { sounds.open(); return; }
        if (e.target.closest('.cc-ov-d, .cc-ov-group')) { sounds.click(); return; }
        if (e.target.closest('a, button')) sounds.click();
    }, true);

    // Clock in the top bar (the page language's date format).
    const clock = document.querySelector('[data-cc-clock]');
    const lang = document.documentElement.lang || 'en';
    const tick = () => { if (clock) clock.textContent = new Date().toLocaleString(lang, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' }); };
    tick(); setInterval(tick, 15000);

    // Wires of the control graph: a curve from the core to each node, drawn after layout and again on resize.
    const drawWires = () => {
        const svg = document.querySelector('[data-cc-wires]');
        const core = document.querySelector('[data-cc-core]');
        if (!svg || !core || svg.closest('[hidden]')) return;
        const box = svg.getBoundingClientRect();
        const c = core.getBoundingClientRect();
        // The page may be zoomed (90% on desktops): screen pixels from getBoundingClientRect are divided back into the SVG's own units.
        const k = svg.clientWidth > 0 && box.width > 0 ? svg.clientWidth / box.width : 1;
        const cx = (c.left + c.width / 2 - box.left) * k, cy = (c.top + c.height / 2 - box.top) * k;
        let out = '';
        document.querySelectorAll('[data-cc-node]').forEach((n, i) => {
            const r = n.getBoundingClientRect();
            const left = r.left + r.width / 2 < c.left + c.width / 2;
            const x = ((left ? r.right : r.left) - box.left) * k, y = (r.top + r.height / 2 - box.top) * k;
            const mx = (x + cx) / 2;
            const d = `M${cx.toFixed(1)} ${cy.toFixed(1)} C${mx.toFixed(1)} ${cy.toFixed(1)} ${mx.toFixed(1)} ${y.toFixed(1)} ${x.toFixed(1)} ${y.toFixed(1)}`;
            out += `<path d="${d}"/><path class="cc-flow" d="${d}" style="animation-delay:${(i * .35).toFixed(2)}s"/>`;
        });
        svg.innerHTML = out;
    };
    window.addEventListener('resize', drawWires);
    drawWires();

    // Console tabs (arrow keys move between them).
    const tabs = [...document.querySelectorAll('[data-cc-tab]')];
    const select = (tab) => tabs.forEach((t) => {
        const on = t === tab;
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.tabIndex = on ? 0 : -1;
        document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
    });
    tabs.forEach((t, i) => {
        t.addEventListener('click', () => select(t));
        t.addEventListener('keydown', (e) => {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            const next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
            select(next); next.focus();
        });
    });

    // Search: the same search as the top bar of the classic view (devices, people, groups, software, tickets).
    const form = document.querySelector('[data-cc-search]');
    const q = document.querySelector('[data-cc-q]');
    const list = document.querySelector('[data-cc-results]');
    let timer = null, seq = 0;
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
    q?.addEventListener('input', () => {
        clearTimeout(timer);
        const term = q.value.trim();
        if (term.length < 2) { list.hidden = true; list.innerHTML = ''; return; }
        timer = setTimeout(async () => {
            const mine = ++seq;
            try {
                const res = await fetch(form.dataset.ccSearchUrl + '?q=' + encodeURIComponent(term), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok || mine !== seq) return;
                const rows = (await res.json()).results || [];
                list.innerHTML = rows.length
                    ? rows.map((r) => `<li role="option"><a href="${esc(r.url)}" translate="no"><span>${esc(r.label)}</span><small>${esc(r.hint)}</small></a></li>`).join('')
                    : `<li class="cc-empty" style="padding:9px 12px">${esc(@json(app(\App\Support\UiTextLocalizer::class)->translatePlain('Nothing found.', app()->getLocale())['text']))}</li>`;
                list.hidden = false;
            } catch (e) { /* offline: keep the box as it is */ }
        }, 220);
    });
    q?.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { list.hidden = true; }
        if (e.key === 'ArrowDown') { const first = list.querySelector('a'); if (first) { e.preventDefault(); first.focus(); } }
    });
    document.addEventListener('click', (e) => { if (form && !form.contains(e.target)) list.hidden = true; });
    form?.addEventListener('submit', (e) => {
        const first = list.querySelector('a');
        if (first && !list.hidden) { e.preventDefault(); location.href = first.href; }
        else if (!form.getAttribute('action')) { e.preventDefault(); }
    });

    // Views: Overview and Orbit switch in the page (the address gets #orbit, so Back and a bookmark work); nothing is loaded.
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const viewEl = (name) => document.querySelector(`[data-cc-view="${name}"]`);
    let currentView = 'overview';
    const playOrbit = () => {
        const ov = document.querySelector('[data-cc-ov]');
        if (!ov || reduced) return;
        ov.classList.remove('is-play'); void ov.getBoundingClientRect(); ov.classList.add('is-play');
        clearTimeout(playOrbit.t); playOrbit.t = setTimeout(() => ov.classList.remove('is-play'), 2600);
    };
    const showView = (name, push) => {
        if (!viewEl(name)) name = 'overview';
        const to = viewEl(name), from = viewEl(currentView);
        document.querySelectorAll('[data-cc-go]').forEach((a) => { if (a.dataset.ccGo === name) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
        if (push) history.pushState({ ccView: name }, '', name === 'overview' ? location.pathname + location.search : '#' + name);
        if (to === from && !to.hidden) return;
        const enter = () => {
            if (from && from !== to) { from.hidden = true; from.classList.remove('is-leaving'); }
            to.hidden = false;
            to.querySelectorAll('.cc-glass').forEach((g, i) => g.style.setProperty('--w', String(i)));
            to.classList.remove('is-entering'); void to.getBoundingClientRect();
            if (!reduced) { to.classList.add('is-entering'); clearTimeout(showView.t); showView.t = setTimeout(() => to.classList.remove('is-entering'), 1300); }
            if (name === 'overview') drawWires(); else playOrbit();
        };
        currentView = name;
        if (from && from !== to && !from.hidden && !reduced) { from.classList.add('is-leaving'); setTimeout(enter, 230); } else enter();
    };
    document.querySelectorAll('[data-cc-go]').forEach((a) => a.addEventListener('click', (e) => {
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        e.preventDefault(); showView(a.dataset.ccGo, true);
    }));
    window.addEventListener('popstate', () => showView(location.hash === '#orbit' ? 'orbit' : 'overview', false));
    if (location.hash === '#orbit' && viewEl('orbit')) showView('orbit', false);

    // Orbit: select a PC or a group to see it in the Selected panel; Find a PC dims the others. Escape clears.
    const ovWord = (k) => document.querySelector(`[data-cc-w="${k}"]`)?.textContent.trim() || k;
    const ovGroupName = (gk) => [...document.querySelectorAll('[data-cc-ov-pick]')].find((b) => b.dataset.ccOvPick === gk)?.querySelector('[data-cc-ov-gname]')?.textContent.trim() || '';
    let ovSel = null; // {type: 'device'|'group', key}
    const ovPanels = () => ({ none: document.querySelector('[data-cc-ov-none]'), device: document.querySelector('[data-cc-ov-device]'), group: document.querySelector('[data-cc-ov-group]'), clear: document.querySelector('[data-cc-ov-clear]') });
    const ovSet = (box, key, value) => { const el = box.querySelector(`[data-v="${key}"]`); if (el) el.textContent = value; };
    const ovHref = (box, url) => { const a = box.querySelector('[data-v-href]'); if (a) { a.hidden = !url; if (url) a.href = url; } };
    const ovDim = (keep) => {
        const ov = document.querySelector('[data-cc-ov]');
        if (!ov) return;
        ov.querySelectorAll('.cc-ov-d').forEach((d) => d.classList.toggle('is-dim', keep !== null && !keep.dot(d)));
        ov.querySelectorAll('.cc-ov-link').forEach((l) => l.classList.toggle('is-dim', keep !== null && !keep.group(l.dataset.gk)));
        ov.querySelectorAll('.cc-ov-group').forEach((g) => g.classList.toggle('is-dim', keep !== null && !keep.group(g.dataset.gk)));
    };
    const ovPaint = () => {
        const ov = document.querySelector('[data-cc-ov]');
        const p = ovPanels();
        if (!ov || !p.none) return;
        const ring = ov.querySelector('[data-cc-ov-selring]');
        ov.querySelectorAll('.cc-ov-d.is-sel, .cc-ov-group.is-sel').forEach((el) => el.classList.remove('is-sel'));
        document.querySelectorAll('[data-cc-ov-pick]').forEach((b) => b.setAttribute('aria-pressed', ovSel && ovSel.type === 'group' && b.dataset.ccOvPick === ovSel.key ? 'true' : 'false'));
        ring?.classList.remove('is-on');
        const dot = ovSel && ovSel.type === 'device' ? [...ov.querySelectorAll('.cc-ov-d')].find((d) => d.dataset.id === ovSel.key) : null;
        if (ovSel && ovSel.type === 'device' && !dot) ovSel = null;
        p.none.hidden = ovSel !== null; p.device.hidden = !dot; p.group.hidden = !(ovSel && ovSel.type === 'group'); p.clear.hidden = ovSel === null;
        if (ovSel === null) { ovDim(null); return; }
        if (dot) {
            dot.classList.add('is-sel');
            if (ring) { ring.setAttribute('cx', dot.getAttribute('cx')); ring.setAttribute('cy', dot.getAttribute('cy')); void ring.getBoundingClientRect(); ring.classList.add('is-on'); }
            ovSet(p.device, 'name', dot.dataset.name);
            ovSet(p.device, 'state', ovWord(dot.dataset.state));
            ovSet(p.device, 'group', ovGroupName(dot.dataset.gk));
            ovSet(p.device, 'seen', dot.dataset.seen || ovWord('never'));
            ovSet(p.device, 'os', dot.dataset.os || '–');
            ovSet(p.device, 'agent', dot.dataset.agent || '–');
            ovHref(p.device, dot.dataset.url);
            ovDim({ dot: (d) => d === dot || d.dataset.gk === dot.dataset.gk, group: (gk) => gk === dot.dataset.gk });
            return;
        }
        const gk = ovSel.key;
        const g = [...ov.querySelectorAll('.cc-ov-group')].find((x) => x.dataset.gk === gk);
        g?.classList.add('is-sel');
        const members = [...ov.querySelectorAll('.cc-ov-d')].filter((d) => d.dataset.gk === gk);
        ovSet(p.group, 'name', ovGroupName(gk));
        ovSet(p.group, 'count', String(members.length));
        ['on', 'off', 'pending', 'quarantined'].forEach((k) => ovSet(p.group, k, String(members.filter((d) => d.dataset.state === k).length)));
        const list = p.group.querySelector('[data-v="members"]');
        list.innerHTML = members.slice(0, 40).map((d) => `<li><button type="button" data-cc-ov-dev="${esc(d.dataset.id)}"><i class="cc-ov-d-sw" style="background:${d.dataset.state === 'on' ? '#5eead4' : d.dataset.state === 'pending' ? '#fbbf24' : d.dataset.state === 'quarantined' ? '#fb7185' : '#8a93a6'}"></i>${esc(d.dataset.name)}</button></li>`).join('');
        ovHref(p.group, g?.dataset.url || '');
        ovDim({ dot: (d) => d.dataset.gk === gk, group: (k) => k === gk });
    };
    const ovSelect = (sel) => { ovSel = sel; const find = document.querySelector('[data-cc-ov-find]'); if (find) find.value = ''; ovPaint(); };
    document.addEventListener('click', (e) => {
        if (!e.target.closest) return;
        const dot = e.target.closest('.cc-ov-d');
        if (dot) { ovSelect({ type: 'device', key: dot.dataset.id }); return; }
        const grp = e.target.closest('.cc-ov-group, [data-cc-ov-pick]');
        if (grp) { const gk = grp.dataset.gk ?? grp.dataset.ccOvPick; ovSelect(ovSel && ovSel.type === 'group' && ovSel.key === gk ? null : { type: 'group', key: gk }); return; }
        const dev = e.target.closest('[data-cc-ov-dev]');
        if (dev) { ovSelect({ type: 'device', key: dev.dataset.ccOvDev }); return; }
        if (e.target.closest('[data-cc-ov-clear]')) { ovSelect(null); return; }
        if (e.target.closest('[data-cc-ov]') && !e.target.closest('.cc-ov-d, .cc-ov-group')) ovSelect(null);
    });
    document.addEventListener('keydown', (e) => {
        const g = e.target.closest && e.target.closest('.cc-ov-group');
        if (g && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); g.dispatchEvent(new MouseEvent('click', { bubbles: true })); }
        if (e.key === 'Escape' && currentView === 'orbit' && ovSel) ovSelect(null);
    });
    document.addEventListener('input', (e) => {
        if (!e.target.matches || !e.target.matches('[data-cc-ov-find]')) return;
        const term = e.target.value.trim().toLowerCase();
        ovSel = null; ovPaint();
        if (term === '') return;
        const hit = (d) => d.dataset.name.toLowerCase().includes(term);
        const groups = new Set([...document.querySelectorAll('[data-cc-ov] .cc-ov-d')].filter(hit).map((d) => d.dataset.gk));
        ovDim({ dot: hit, group: (gk) => groups.has(gk) });
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' || !e.target.matches || !e.target.matches('[data-cc-ov-find]')) return;
        e.preventDefault();
        const term = e.target.value.trim().toLowerCase();
        const first = term && [...document.querySelectorAll('[data-cc-ov] .cc-ov-d')].find((d) => d.dataset.name.toLowerCase().includes(term));
        if (first) { ovSel = { type: 'device', key: first.dataset.id }; ovPaint(); }
    });

    // Live: read the page again every 60 seconds and swap the panels (only while the tab is visible and nobody is typing).
    setInterval(async () => {
        if (document.hidden || document.activeElement === q || document.activeElement?.matches('[data-cc-ov-find]')) return;
        try {
            const res = await fetch(location.href, { headers: { Accept: 'text/html' }, credentials: 'same-origin' });
            if (!res.ok || res.redirected) return;
            const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
            const fresh = doc.querySelector('[data-cc-refresh]');
            const current = document.querySelector('[data-cc-refresh]');
            if (!fresh || !current) return;
            const selected = document.querySelector('[data-cc-tab][aria-selected="true"]')?.id;
            fresh.hidden = current.hidden;
            current.replaceWith(fresh);
            // The Orbit view: swapped whole when it is not on screen or the PCs changed; otherwise only the states move.
            const ovFresh = doc.querySelector('[data-cc-orbit-view]');
            const ovNow = document.querySelector('[data-cc-orbit-view]');
            if (ovFresh && ovNow) {
                const ids = (root) => [...root.querySelectorAll('.cc-ov-d')].map((d) => d.dataset.id + d.dataset.gk).join(',');
                if (ovNow.hidden || ids(ovFresh) !== ids(ovNow)) {
                    ovFresh.hidden = ovNow.hidden;
                    ovNow.replaceWith(ovFresh);
                    if (!ovFresh.hidden) { ovPaint(); playOrbit(); }
                } else {
                    const byId = new Map([...ovFresh.querySelectorAll('.cc-ov-d')].map((d) => [d.dataset.id, d]));
                    ovNow.querySelectorAll('.cc-ov-d').forEach((d) => {
                        const f = byId.get(d.dataset.id);
                        if (!f) return;
                        ['state', 'seen', 'os', 'agent', 'name'].forEach((k) => { d.dataset[k] = f.dataset[k] || ''; });
                        d.setAttribute('class', f.getAttribute('class'));
                    });
                    [['[data-cc-ov-glist]'], ['[data-cc-ov-none]'], ['[data-cc-ov-coreline]']].forEach(([sel]) => {
                        const a = ovNow.querySelector(sel), b = ovFresh.querySelector(sel);
                        if (a && b) a.innerHTML = b.innerHTML;
                    });
                    ovNow.querySelectorAll('.cc-ov-label').forEach((l, i) => { const b = ovFresh.querySelectorAll('.cc-ov-label')[i]; if (b) l.innerHTML = b.innerHTML; });
                    ovPaint();
                }
            }
            document.querySelectorAll('[data-cc-tab]').forEach((t) => t.addEventListener('click', () => {
                document.querySelectorAll('[data-cc-tab]').forEach((o) => { const on = o === t; o.setAttribute('aria-selected', on ? 'true' : 'false'); o.tabIndex = on ? 0 : -1; document.getElementById(o.getAttribute('aria-controls')).hidden = !on; });
            }));
            if (selected) document.getElementById(selected)?.click();
            drawWires();
        } catch (e) { /* offline: keep the last numbers */ }
    }, 60000);
})();
</script>
</body>
</html>

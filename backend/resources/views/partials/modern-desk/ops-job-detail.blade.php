{{--
    Modern view, Job detail: "The run log". One object view: a hero lens with a ring that fills as the devices finish, the job facts, a strip
    with one chip per device run (each jumps to its log), and a floating action dock (Re-run with the same confirmation, back to Jobs, jump to
    the first failure). The classic approval box (password confirmation), the protection notice, the payload and the run logs stay underneath
    and are skinned as glass and a console. Included by admin/job-detail.blade.php, which hides its classic header, hero, tiles and metadata
    card in this view (data-ops-classic). Reads the view's $job, $runs, $approval, $targetName, $targetUrl, $deviceNames.
--}}
@php
    $opsS = strtolower((string) ($job->status ?? ''));
    $opsTone = match ($opsS) { 'completed', 'success' => 'ok', 'failed', 'non_compliant' => 'bad', 'running', 'acked' => 'run', 'cancelled', 'canceled', 'expired' => 'off', default => 'warn' };
    $opsTotalRuns = $runs->count();
    $opsOkRuns = $runs->filter(fn ($r) => strtolower((string) $r->status) === 'success')->count();
    $opsBadRuns = $runs->filter(fn ($r) => in_array(strtolower((string) $r->status), ['failed', 'non_compliant'], true))->count();
    $opsLiveRuns = $runs->filter(fn ($r) => in_array(strtolower((string) $r->status), ['pending', 'acked', 'running'], true))->count();
    $opsFrac = $opsTotalRuns > 0 ? $opsOkRuns / $opsTotalRuns : ($opsTone === 'ok' ? 1 : 0);
    $opsCirc = 2 * M_PI * 52;
    $opsFirstBad = $runs->first(fn ($r) => in_array(strtolower((string) $r->status), ['failed', 'non_compliant'], true));
    $opsProtJob = \App\Services\Protection\ProtectionActionCatalog::isProtectionJobType($job->job_type);
    $opsHeroIcon = ['ok' => 'circle-check', 'bad' => 'circle-x', 'run' => 'refresh-cw', 'warn' => 'clock', 'off' => 'ban'][$opsTone];
    $opsSub = $opsBadRuns > 0 ? 'Open a failed run below to see what went wrong.' : ($opsLiveRuns > 0 ? 'Devices pick this up when they next check in.' : ($opsTotalRuns === 0 ? 'No device has reported on this job yet.' : 'Every run has finished.'));
@endphp

<section class="mu-only ops-app ops-jd" data-mu-desk="ops-job-detail" data-s="{{ $opsTone }}" aria-label="Job Detail">
    <div class="ops-jd__hero mu-lg" data-job-summary-modern>
        <div class="ops-ring" data-s="{{ $opsTone }}" role="img" aria-label="{{ $opsOkRuns }} / {{ $opsTotalRuns }}">
            <svg viewBox="0 0 120 120" aria-hidden="true" focusable="false">
                <circle class="ops-ring__track" cx="60" cy="60" r="52"></circle>
                <circle class="ops-ring__fill" cx="60" cy="60" r="52" stroke-dasharray="{{ number_format($opsCirc, 2, '.', '') }}" style="--c: {{ number_format($opsCirc, 2, '.', '') }}; --o: {{ number_format($opsCirc * (1 - $opsFrac), 2, '.', '') }}"></circle>
            </svg>
            <div class="ops-ring__n"><x-icon :name="$opsHeroIcon" :size="26" /><strong translate="no">{{ $opsOkRuns }}/{{ $opsTotalRuns }}</strong><em>Runs Success</em></div>
        </div>
        <div class="ops-jd__id">
            <p class="ops-title__eyebrow">{{ match ((string) ($job->target_type ?? '')) { 'group' => 'Group job', 'device' => 'Device job', default => 'Job' } }}</p>
            <h2>{{ \App\Support\Admin\JobTypeLabel::label($job->job_type) }}</h2>
            <p class="ops-jd__line">
                <span class="ops-pill" data-s="{{ $opsTone }}">{{ \App\Support\Admin\JobTypeLabel::statusLabel($job->status) }}</span>
                <span>{{ $opsSub }}</span>
            </p>
            <p class="ops-jd__ids"><span class="ops-mono" translate="no">{{ $job->id }}</span></p>
        </div>
        <dl class="ops-jd__facts">
            @if (filled($targetName ?? null))
                <div><dt>{{ (string) $job->target_type === 'group' ? 'Group' : 'Device' }}</dt><dd><a href="{{ $targetUrl }}" translate="no">{{ $targetName }}</a></dd></div>
            @endif
            <div><dt>Target ID</dt><dd class="ops-mono" translate="no">{{ $job->target_id }}</dd></div>
            <div><dt>Priority</dt><dd translate="no">{{ $job->priority }}</dd></div>
            <div><dt>Created</dt><dd translate="no">{{ $job->created_at?->isoFormat('YYYY-MM-DD HH:mm') }}</dd></div>
            <div><dt>Updated</dt><dd translate="no">{{ $job->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}</dd></div>
            <div><dt>Runs Failed</dt><dd translate="no" @if ($opsBadRuns > 0) data-s="bad" @endif>{{ $opsBadRuns }}</dd></div>
        </dl>
    </div>

    @if ($opsTotalRuns > 0)
        <nav class="ops-jd__strip" aria-label="{{ \App\Support\Admin\UiText::t('Run Outcomes') }}">
            @foreach ($runs as $r)
                @php
                    $rs = strtolower((string) $r->status);
                    $rt = match ($rs) { 'success' => 'ok', 'failed', 'non_compliant' => 'bad', 'running', 'acked' => 'run', default => 'warn' };
                @endphp
                <a href="#run-{{ $r->id }}" class="ops-chip" data-s="{{ $rt }}" style="--i: {{ min($loop->index, 20) }}">
                    <span class="ops-chip__dot" aria-hidden="true"></span>
                    <span translate="no">{{ $deviceNames[$r->device_id] ?? \Illuminate\Support\Str::limit((string) $r->device_id, 8, '') }}</span>
                    <small>{{ \App\Support\Admin\JobTypeLabel::statusLabel($r->status) }}</small>
                </a>
            @endforeach
        </nav>
    @endif

    <div class="ops-dock mu-lg" role="toolbar" aria-label="{{ \App\Support\Admin\UiText::t('Actions') }}">
        <a class="ops-btn" href="{{ route('admin.jobs') }}"><x-icon name="arrow-left" :size="16" /> <span>Back to Jobs</span></a>
        @if ($opsFirstBad)
            <a class="ops-btn ops-btn--danger" href="#run-{{ $opsFirstBad->id }}"><x-icon name="triangle-alert" :size="16" /> <span>Failure Diagnostics</span></a>
        @endif
        @unless ($opsProtJob)
            <form method="POST" action="{{ route('admin.jobs.rerun', $job->id) }}" onsubmit="return confirm('Re-run this job with the same payload and target?');">
                @csrf
                <button type="submit" class="ops-btn ops-btn--primary"><x-icon name="refresh-cw" :size="16" /> <span>Re-run Job</span></button>
            </form>
        @endunless
    </div>
</section>

@include('partials.modern-desk.ops-base')
<style>
    html[data-ui="modern"] [data-ops-classic] { display: none !important; }
    html[data-ui="modern"] .jd-shell { padding-bottom: 96px; }
    html[data-ui="modern"] .jd-shell > * + * { margin-top: 0; }
    html[data-ui="modern"] .jd-shell .jd-reveal { animation: ops-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .jd-shell section.jd-reveal.grid > .xl\:col-span-2 { grid-column: 1 / -1; }

    html[data-ui="modern"] .ops-jd__hero { display: grid; grid-template-columns: 170px minmax(0, 1fr); gap: 10px 28px; align-items: center; padding: 26px 30px; border-radius: var(--lg-r-xl); animation: ops-rise .7s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ops-ring { position: relative; width: 160px; height: 160px; grid-row: span 2; }
    html[data-ui="modern"] .ops-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
    html[data-ui="modern"] .ops-ring__track { fill: none; stroke: var(--lg-control); stroke-width: 9; }
    html[data-ui="modern"] .ops-ring__fill { fill: none; stroke: var(--lg-text); stroke-width: 9; stroke-linecap: round; stroke-dashoffset: var(--o); animation: ops-draw 1.3s var(--lg-spring) backwards .25s; }
    html[data-ui="modern"] .ops-ring[data-s="ok"] .ops-ring__fill { stroke: var(--lg-ok); }
    html[data-ui="modern"] .ops-ring[data-s="bad"] .ops-ring__fill { stroke: var(--lg-bad); }
    html[data-ui="modern"] .ops-ring[data-s="warn"] .ops-ring__fill { stroke: var(--lg-warn); }
    html[data-ui="modern"] .ops-ring[data-s="run"] svg { animation: ops-spin 6s linear infinite; }
    html[data-ui="modern"] .ops-ring__n { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; gap: 1px; text-align: center; }
    html[data-ui="modern"] .ops-ring__n strong { font-size: 1.9rem; font-weight: 800; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ops-ring__n em { font-style: normal; font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-ring[data-s="ok"] .ops-ring__n svg { color: var(--lg-ok); }
    html[data-ui="modern"] .ops-ring[data-s="bad"] .ops-ring__n svg { color: var(--lg-bad); }
    html[data-ui="modern"] .ops-ring__n svg { width: 26px; height: 26px; transform: none; animation: none; }
    @keyframes ops-draw { from { stroke-dashoffset: var(--c); } }
    @keyframes ops-spin { to { transform: rotate(270deg); } }
    html[data-ui="modern"] .ops-jd__id { min-width: 0; align-self: end; }
    html[data-ui="modern"] .ops-jd__id h2 { margin: 0; font-size: clamp(1.9rem, 3.2vw, 2.8rem); font-weight: 800; letter-spacing: -.04em; line-height: 1.05; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-jd__line { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin: 10px 0 0; font-size: 14.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .ops-jd__ids { margin: 8px 0 0; font-size: 12px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-jd__facts { grid-column: 2; margin: 6px 0 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 1px; border-radius: var(--lg-r-md); overflow: hidden; background: var(--lg-sep); align-self: start; }
    html[data-ui="modern"] .ops-jd__facts > div { display: grid; gap: 3px; padding: 11px 16px; background: rgba(0, 0, 0, .22); min-width: 0; }
    html[data-ui="modern"] .ops-jd__facts dt { font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-jd__facts dd { margin: 0; font-size: 14px; font-weight: 600; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-jd__facts dd[data-s="bad"] { color: var(--lg-bad); }
    html[data-ui="modern"] .ops-jd__facts a { color: var(--lg-text) !important; text-decoration: underline; text-underline-offset: 3px; }

    html[data-ui="modern"] .ops-jd__strip { display: flex; flex-wrap: wrap; gap: 8px; animation: ops-rise .6s var(--lg-spring) backwards .12s; }
    html[data-ui="modern"] .ops-chip { display: inline-flex; align-items: center; gap: 8px; max-width: 100%; padding: 7px 14px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-control); font-size: 13px; font-weight: 600; color: var(--lg-text) !important; text-decoration: none; transition: transform .3s var(--lg-spring), background .2s; animation: ops-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 30ms + .15s); }
    html[data-ui="modern"] .ops-chip:hover { background: rgba(255, 255, 255, .22); transform: translateY(-2px); }
    html[data-ui="modern"] .ops-chip small { font-size: 11.5px; font-weight: 600; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-chip__dot { width: 9px; height: 9px; border-radius: 50%; background: var(--lg-text-3); flex: none; }
    html[data-ui="modern"] .ops-chip[data-s="ok"] .ops-chip__dot { background: var(--lg-ok); }
    html[data-ui="modern"] .ops-chip[data-s="bad"] .ops-chip__dot { background: var(--lg-bad); }
    html[data-ui="modern"] .ops-chip[data-s="warn"] .ops-chip__dot { background: var(--lg-warn); }
    html[data-ui="modern"] .ops-chip[data-s="run"] .ops-chip__dot { background: var(--lg-text); animation: ops-pulse 1.6s ease-in-out infinite; }

    html[data-ui="modern"] .ops-dock { position: fixed; z-index: 40; left: 50%; bottom: 22px; display: flex; flex-wrap: wrap; justify-content: center; gap: 8px; padding: 8px; width: max-content; max-width: calc(100vw - 32px); border-radius: 99px; transform: translateX(-50%); animation: ops-dock .7s var(--lg-spring) backwards .3s; }
    html[data-ui="modern"] .ops-dock.mu-lg { background: rgba(20, 20, 26, .9); }
    html[data-ui="modern"] .ops-dock form { margin: 0; display: inline-flex; }
    @keyframes ops-dock { from { opacity: 0; transform: translate(-50%, 30px); } }

    {{-- The classic sections underneath, as glass and a console. --}}
    html[data-ui="modern"] .jd-shell [data-job-approval], html[data-ui="modern"] .jd-shell .jd-notice { border-radius: var(--lg-r-lg) !important; border: 1px solid var(--lg-border) !important; background: var(--lg-fill), var(--lg-tint) !important; color: var(--lg-text) !important; box-shadow: var(--lg-edge) !important; }
    html[data-ui="modern"] .jd-shell [data-job-approval="pending"], html[data-ui="modern"] .jd-shell .jd-notice { border-color: rgba(251, 191, 36, .55) !important; }
    html[data-ui="modern"] .jd-shell :is([data-job-approval], .jd-notice) :is(.text-amber-900, .text-slate-800, .text-amber-800) { color: var(--lg-text) !important; }
    html[data-ui="modern"] .jd-shell pre { border-radius: var(--lg-r-sm) !important; border: 1px solid var(--lg-sep) !important; background: rgba(0, 0, 0, .42) !important; color: #e4e4e7 !important; }
    html[data-ui="modern"] .jd-shell .jd-run-card { border-radius: var(--lg-r-lg) !important; border: 1px solid var(--lg-border) !important; background: var(--lg-fill), var(--lg-tint) !important; scroll-margin-top: 90px; }
    html[data-ui="modern"] .jd-shell .jd-run-card:target { border-color: var(--lg-text) !important; box-shadow: 0 0 0 3px rgba(245, 245, 247, .25); }
    html[data-ui="modern"] .jd-shell .jd-run-card summary { color: var(--lg-text); }
    html[data-ui="modern"] .jd-shell .jd-failure { border-color: rgba(251, 113, 133, .5) !important; background: rgba(251, 113, 133, .08) !important; }
    html[data-ui="modern"] .jd-shell .jd-failure :is(.text-rose-800, .text-rose-700, .text-rose-900) { color: var(--lg-text) !important; }
    html[data-ui="modern"] .jd-shell .jd-block { background: rgba(0, 0, 0, .22) !important; border-color: var(--lg-sep) !important; }
    html[data-ui="modern"] .jd-shell .jd-chip { color: var(--lg-text-2); }
    @media (max-width: 760px) {
        html[data-ui="modern"] .ops-jd__hero { grid-template-columns: minmax(0, 1fr); justify-items: center; text-align: center; padding: 22px 18px; }
        html[data-ui="modern"] .ops-ring { grid-row: auto; width: 140px; height: 140px; }
        html[data-ui="modern"] .ops-jd__line { justify-content: center; }
        html[data-ui="modern"] .ops-jd__facts { grid-column: 1; width: 100%; text-align: left; }
        html[data-ui="modern"] .ops-dock { border-radius: var(--lg-r-lg); bottom: 14px; }
    }
</style>

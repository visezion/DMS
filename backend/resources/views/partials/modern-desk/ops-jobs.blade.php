{{--
    Modern view, Jobs: "The run timeline". Every job is a node on a live rail: the dot carries the state (pulsing while it is waiting or
    running), jobs are grouped by day, and a pulse bar on top shows how the loaded jobs split into active, done and failed. Dispatching
    a job is a sheet that slides in from the right: it is the classic Queue New Job form itself (same route, fields and password
    confirmations). Re-run, Details and the two Archive and clear forms keep their routes and confirmations. Included by admin/jobs.blade.php,
    which hides its classic header, hero, tiles, timeline table and policy card in this view (data-ops-classic).
--}}
@php
    $opsSummary = is_array($job_summary ?? null) ? $job_summary : [];
    $opsTotal = (int) ($opsSummary['total'] ?? $jobs->total());
    $opsActive = (int) ($opsSummary['active'] ?? 0);
    $opsDone = (int) ($opsSummary['completed'] ?? 0);
    $opsFailed = (int) ($opsSummary['failed'] ?? 0);
    $opsOther = max(0, $opsTotal - $opsActive - $opsDone - $opsFailed);
    $opsPct = fn (int $n): string => $opsTotal > 0 ? number_format($n / $opsTotal * 100, 2, '.', '') : '0';
    $opsKill = (bool) ($ops['kill_switch'] ?? false);
    $opsFilter = (string) ($status_filter ?? '');
    $opsOpen = $errors->any() || session('warning') || old('job_type') !== null;
    $opsFilters = ['' => 'All'] + [
        'pending' => 'Waiting', 'acked' => 'Received', 'running' => 'Running', 'completed' => 'Done', 'failed' => 'Failed',
        'non_compliant' => 'Non-compliant', 'awaiting_approval' => 'Approval', 'cancelled' => 'Canceled',
    ];
    $opsIcons = [
        'install_package' => 'download', 'install_msi' => 'download', 'install_exe' => 'download', 'install_custom' => 'download', 'install_archive' => 'download',
        'uninstall_package' => 'trash-2', 'uninstall_msi' => 'trash-2', 'uninstall_exe' => 'trash-2', 'uninstall_archive' => 'trash-2', 'uninstall_agent' => 'trash-2',
        'run_command' => 'wrench', 'apply_policy' => 'shield-check', 'create_snapshot' => 'history', 'restore_snapshot' => 'rotate-ccw',
        'update_agent' => 'upload', 'reconcile_software_inventory' => 'refresh-cw',
    ];
    $opsGroups = $jobs->getCollection()->groupBy(fn ($j) => $j->created_at?->format('Y-m-d') ?? '-');
    $opsToday = now()->format('Y-m-d');
    $opsYesterday = now()->subDay()->format('Y-m-d');
    $opsIndex = 0;
@endphp

<section class="mu-only ops-app ops-jobs" data-mu-desk="ops-jobs" data-ops-open="{{ $opsOpen ? '1' : '0' }}" aria-label="Jobs">
    <div class="ops-title">
        <div>
            <p class="ops-title__eyebrow">Actions sent to devices</p>
            <h2>Jobs</h2>
        </div>
        <div class="ops-actions">
            <span class="ops-pill" data-s="{{ $opsKill ? 'bad' : 'ok' }}">{{ $opsKill ? 'Dispatch paused' : 'Dispatch on' }}</span>
            <details class="ops-more">
                <summary class="ops-btn" aria-label="{{ \App\Support\Admin\UiText::t('Archive and clear') }}"><x-icon name="history" :size="16" /> <span>Archive and clear</span></summary>
                <div class="ops-more__list mu-lg">
                    <form method="POST" action="{{ route('admin.jobs.store-clear') }}" onsubmit="return confirm('Store snapshot and clear completed jobs?');">
                        @csrf
                        <input type="hidden" name="scope" value="completed">
                        <input type="hidden" name="store_snapshot" value="1">
                        <button type="submit" class="ops-btn ops-btn--sm"><x-icon name="history" :size="14" /> <span>Archive and clear completed</span></button>
                    </form>
                    <form method="POST" action="{{ route('admin.jobs.store-clear') }}" onsubmit="return confirm('Store snapshot and clear ALL jobs? This cannot be undone in UI.');">
                        @csrf
                        <input type="hidden" name="scope" value="all">
                        <input type="hidden" name="store_snapshot" value="1">
                        <button type="submit" class="ops-btn ops-btn--sm ops-btn--danger"><x-icon name="trash-2" :size="14" /> <span>Archive and clear all</span></button>
                    </form>
                </div>
            </details>
            <button type="button" class="ops-btn ops-btn--primary" data-ops-compose-open><x-icon name="plus" :size="16" /> <span>Dispatch a job</span></button>
        </div>
    </div>

    @if ($opsKill)
        <div class="ops-alert" data-s="bad" role="status"><strong>Job dispatch is paused.</strong> The kill switch is on, so no new job reaches a device. Turn it off in Operations Controls.</div>
    @endif

    {{-- The pulse bar: the jobs of this view split into active, done, failed. --}}
    <div class="ops-pulse mu-lg" data-ops-summary>
        <div class="ops-pulse__nums">
            <div><strong translate="no">{{ number_format($opsTotal) }}</strong><span>Jobs in view</span></div>
            <div data-s="run"><strong translate="no">{{ number_format($opsActive) }}</strong><span>Active</span></div>
            <div data-s="ok"><strong translate="no">{{ number_format($opsDone) }}</strong><span>Completed</span></div>
            <div data-s="{{ $opsFailed > 0 ? 'bad' : 'off' }}"><strong translate="no">{{ number_format($opsFailed) }}</strong><span>Failed</span></div>
        </div>
        <div class="ops-pulse__bar" role="img" aria-label="{{ \App\Support\Admin\UiText::t('Jobs in view') }}">
            <i data-s="run" style="--w: {{ $opsPct($opsActive) }}%"></i><i data-s="ok" style="--w: {{ $opsPct($opsDone) }}%"></i><i data-s="bad" style="--w: {{ $opsPct($opsFailed) }}%"></i><i data-s="off" style="--w: {{ $opsPct($opsOther) }}%"></i>
        </div>
        <p class="ops-pulse__facts">
            <span>Retry: {{ $ops['max_retries'] }} attempts</span>
            <span>Backoff: {{ $ops['base_backoff_seconds'] }}s</span>
            <span>Script Hashes: <span translate="no">{{ count($ops['allowed_script_hashes']) }}</span></span>
            <span>Change these in Overview > Operations Controls.</span>
        </p>
    </div>

    <div class="ops-bar">
        <nav class="ops-seg" aria-label="{{ \App\Support\Admin\UiText::t('Status') }}">
            @foreach ($opsFilters as $key => $label)
                <a href="{{ $key === '' ? route('admin.jobs') : route('admin.jobs', ['status' => $key]) }}" class="{{ $opsFilter === $key ? 'is-on' : '' }}" @if ($opsFilter === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <label class="ops-field"><x-icon name="search" :size="18" /><input type="search" id="ops-jobs-q" autocomplete="off" aria-label="{{ \App\Support\Admin\UiText::t('Quick filter by type/target/status') }}" placeholder="{{ \App\Support\Admin\UiText::t('Quick filter by type/target/status') }}"></label>
    </div>

    @if ($jobs->total() === 0)
        <div class="ops-empty mu-lg">
            <x-icon name="list-checks" :size="40" />
            <h3>{{ $opsFilter !== '' ? 'No jobs match this filter.' : 'No jobs have been queued yet.' }}</h3>
            <p>Fill in the form to send an action to a device or a group.</p>
            <div class="ops-actions">
                @if ($opsFilter !== '')<a class="ops-btn" href="{{ route('admin.jobs') }}"><x-icon name="x" :size="16" /> <span>Show all statuses</span></a>@endif
                <button type="button" class="ops-btn ops-btn--primary" data-ops-compose-open><x-icon name="plus" :size="16" /> <span>Dispatch a job</span></button>
            </div>
        </div>
    @else
        <div class="ops-rail" data-ops-rail>
            @foreach ($opsGroups as $day => $dayJobs)
                <section class="ops-day">
                    <h3 class="ops-day__h">{{ $day === $opsToday ? 'Today' : ($day === $opsYesterday ? 'Yesterday' : ($dayJobs->first()->created_at?->isoFormat('dddd, MMM D, YYYY') ?? '-')) }}</h3>
                    <ol class="ops-day__list">
                        @foreach ($dayJobs as $job)
                            @php
                                $s = strtolower((string) $job->status);
                                $tone = match ($s) { 'success', 'completed' => 'ok', 'failed', 'non_compliant', 'error' => 'bad', 'running', 'acked' => 'run', 'queued', 'pending', 'awaiting_approval' => 'warn', default => 'off' };
                                $tType = strtolower((string) ($job->target_type ?? ''));
                                $tName = match ($tType) { 'device' => (string) $deviceNameMap->get((string) $job->target_id, ''), 'group' => (string) $groupNameMap->get((string) $job->target_id, ''), default => '' };
                                $opsIndex++;
                            @endphp
                            <li class="ops-job" data-s="{{ $tone }}" data-status="{{ $s }}" style="--i: {{ min($opsIndex, 14) }}"
                                data-filter="{{ strtolower($job->job_type.' '.\App\Support\Admin\JobTypeLabel::label($job->job_type).' '.$job->target_type.' '.$job->target_id.' '.$tName.' '.$job->status.' '.$job->id) }}">
                                <span class="ops-job__dot" aria-hidden="true"><x-icon :name="$opsIcons[$job->job_type] ?? 'list-checks'" :size="15" /></span>
                                <div class="ops-job__card mu-lg">
                                    <div class="ops-job__main">
                                        <a class="ops-job__title" href="{{ route('admin.jobs.show', $job->id) }}">{{ \App\Support\Admin\JobTypeLabel::label($job->job_type) }}</a>
                                        <p class="ops-job__target">
                                            <span>{{ \App\Support\Admin\JobTypeLabel::targetTypeLabel($job->target_type) }}</span>
                                            @if ($tName !== '')<strong translate="no">{{ $tName }}</strong>@else<span class="ops-mono" translate="no">{{ $job->target_id }}</span>@endif
                                        </p>
                                    </div>
                                    <div class="ops-job__meta">
                                        <span class="ops-pill" data-s="{{ $tone }}">{{ \App\Support\Admin\JobTypeLabel::statusLabel($job->status) }}</span>
                                        @if (($job->skipped_runs ?? 0) > 0)<span class="ops-pill" data-s="ok">{{ 'Skipped installed: '.$job->skipped_runs }}</span>@endif
                                        <span class="ops-job__time"><time translate="no">{{ $job->created_at?->isoFormat('HH:mm') }}</time> <span class="ops-job__pri"><span>Priority</span> <span translate="no">{{ $job->priority }}</span></span></span>
                                    </div>
                                    <div class="ops-job__actions">
                                        <a class="ops-btn ops-btn--sm" href="{{ route('admin.jobs.show', $job->id) }}"><x-icon name="eye" :size="14" /> <span>Details</span></a>
                                        @unless (\App\Services\Protection\ProtectionActionCatalog::isProtectionJobType($job->job_type))
                                            <form method="POST" action="{{ route('admin.jobs.rerun', $job->id) }}" onsubmit="return confirm('Re-run this job with the same payload and target?');">
                                                @csrf
                                                <button type="submit" class="ops-btn ops-btn--sm"><x-icon name="refresh-cw" :size="14" /> <span>Re-run</span></button>
                                            </form>
                                        @endunless
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endforeach
        </div>
        <p class="ops-none" id="ops-jobs-none" hidden><x-icon name="search" :size="16" /> <span>No jobs match your quick filter.</span></p>
        <div class="ops-pages">{{ $jobs->links() }}</div>
    @endif

    <button type="button" class="ops-scrim" data-ops-compose-close aria-label="{{ \App\Support\Admin\UiText::t('Close') }}" tabindex="-1"></button>
</section>

<script>
    (function () {
        var app = document.querySelector('[data-mu-desk="ops-jobs"]');
        if (!app) return;
        var sheet = document.querySelector('[data-ops-compose]');
        function setOpen(on) {
            document.documentElement.toggleAttribute('data-ops-sheet', on);
            if (sheet) { sheet.setAttribute('aria-hidden', on ? 'false' : 'true'); if ('inert' in sheet) sheet.inert = !on; }
            if (on && sheet) { sheet.scrollTop = 0; var f = sheet.querySelector('select, input, textarea'); if (f) setTimeout(function () { f.focus({ preventScroll: true }); }, 250); }
        }
        document.addEventListener('click', function (e) {
            if (e.target.closest('[data-ops-compose-open]')) { setOpen(true); }
            else if (e.target.closest('[data-ops-compose-close]')) { setOpen(false); }
        });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
        setOpen(app.getAttribute('data-ops-open') === '1');

        var q = document.getElementById('ops-jobs-q');
        var none = document.getElementById('ops-jobs-none');
        if (q) q.addEventListener('input', function () {
            var v = q.value.trim().toLowerCase(), shown = 0;
            document.querySelectorAll('.ops-job').forEach(function (el) {
                var ok = v === '' || (el.getAttribute('data-filter') || '').indexOf(v) !== -1;
                el.hidden = !ok; if (ok) shown++;
            });
            document.querySelectorAll('.ops-day').forEach(function (d) { d.hidden = !d.querySelector('.ops-job:not([hidden])'); });
            if (none) none.hidden = shown !== 0;
        });
    })();
</script>

@include('partials.modern-desk.ops-base')
<style>
    html[data-ui="modern"] [data-ops-classic] { display: none !important; }
    html[data-ui="modern"] .jobs-shell .jobs-reveal { display: block; animation: none !important; transform: none !important; opacity: 1 !important; }

    html[data-ui="modern"] .ops-more { position: relative; }
    html[data-ui="modern"] .ops-more > summary { list-style: none; }
    html[data-ui="modern"] .ops-more > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .ops-more__list { position: absolute; right: 0; top: calc(100% + 8px); z-index: 20; display: grid; gap: 8px; padding: 12px; width: max-content; max-width: 86vw; border-radius: var(--lg-r-md); animation: ops-rise .35s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ops-more__list .ops-btn { width: 100%; justify-content: flex-start; }

    html[data-ui="modern"] .ops-pulse { display: grid; gap: 14px; padding: 20px 24px; border-radius: var(--lg-r-xl); animation: ops-rise .6s var(--lg-spring) backwards .06s; }
    html[data-ui="modern"] .ops-pulse__nums { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
    html[data-ui="modern"] .ops-pulse__nums > div { display: grid; gap: 2px; }
    html[data-ui="modern"] .ops-pulse__nums strong { font-size: clamp(1.6rem, 3vw, 2.4rem); font-weight: 800; letter-spacing: -.04em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ops-pulse__nums span { font-size: 12.5px; color: var(--lg-text-3); text-transform: uppercase; letter-spacing: .06em; }
    html[data-ui="modern"] .ops-pulse__nums [data-s="ok"] strong { color: var(--lg-ok); }
    html[data-ui="modern"] .ops-pulse__nums [data-s="bad"] strong { color: var(--lg-bad); }
    html[data-ui="modern"] .ops-pulse__bar { display: flex; height: 10px; border-radius: 99px; overflow: hidden; background: var(--lg-control); }
    html[data-ui="modern"] .ops-pulse__bar i { display: block; width: var(--w); transform-origin: left; animation: ops-grow 1s var(--lg-spring) backwards .3s; }
    html[data-ui="modern"] .ops-pulse__bar i[data-s="run"] { background: var(--lg-text); }
    html[data-ui="modern"] .ops-pulse__bar i[data-s="ok"] { background: var(--lg-ok); }
    html[data-ui="modern"] .ops-pulse__bar i[data-s="bad"] { background: var(--lg-bad); }
    html[data-ui="modern"] .ops-pulse__bar i[data-s="off"] { background: var(--lg-text-3); opacity: .5; }
    html[data-ui="modern"] .ops-pulse__facts { display: flex; flex-wrap: wrap; gap: 6px 18px; margin: 0; font-size: 12.5px; color: var(--lg-text-3); }
    @keyframes ops-grow { from { transform: scaleX(0); } to { transform: none; } }

    html[data-ui="modern"] .ops-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
    html[data-ui="modern"] .ops-bar .ops-field { flex: 1 1 260px; max-width: 420px; }

    html[data-ui="modern"] .ops-rail { display: grid; gap: 22px; }
    html[data-ui="modern"] .ops-day { display: grid; gap: 10px; }
    html[data-ui="modern"] .ops-day[hidden], html[data-ui="modern"] .ops-job[hidden], html[data-ui="modern"] .ops-none[hidden] { display: none; }
    html[data-ui="modern"] .ops-day__h { margin: 0 0 0 46px; font-size: 13px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-day__list { list-style: none; margin: 0; padding: 0; position: relative; display: grid; gap: 10px; }
    html[data-ui="modern"] .ops-day__list::before { content: ""; position: absolute; left: 17px; top: 18px; bottom: 18px; width: 2px; border-radius: 2px; background: linear-gradient(var(--lg-sep), var(--lg-sep)); }
    html[data-ui="modern"] .ops-job { position: relative; padding-left: 46px; animation: ops-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 40ms + .1s); }
    html[data-ui="modern"] .ops-job__dot { position: absolute; left: 0; top: 14px; display: grid; place-items: center; width: 36px; height: 36px; border-radius: 50%; color: var(--lg-text); background: var(--lg-fill), var(--lg-tint); border: 2px solid var(--lg-border); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] .ops-job[data-s="ok"] .ops-job__dot { border-color: var(--lg-ok); color: var(--lg-ok); }
    html[data-ui="modern"] .ops-job[data-s="bad"] .ops-job__dot { border-color: var(--lg-bad); color: var(--lg-bad); }
    html[data-ui="modern"] .ops-job[data-s="warn"] .ops-job__dot { border-color: var(--lg-warn); color: var(--lg-warn); }
    html[data-ui="modern"] .ops-job[data-s="run"] .ops-job__dot { animation: ops-pulse 1.8s ease-in-out infinite; }
    html[data-ui="modern"] .ops-job__card { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr) auto; align-items: center; gap: 10px 18px; padding: 14px 18px; border-radius: var(--lg-r-lg); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .ops-job__card:hover { transform: translateX(4px); }
    html[data-ui="modern"] .ops-job__main { min-width: 0; display: grid; gap: 3px; }
    html[data-ui="modern"] .ops-job__title { font-size: 1.05rem; font-weight: 700; letter-spacing: -.02em; color: var(--lg-text) !important; text-decoration: none; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-job__title:hover { text-decoration: underline; }
    html[data-ui="modern"] .ops-job__target { margin: 0; display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 8px; font-size: 13px; color: var(--lg-text-2); min-width: 0; }
    html[data-ui="modern"] .ops-job__target strong { color: var(--lg-text); font-weight: 650; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-job__target .ops-mono { font-size: 11.5px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-job__meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; }
    html[data-ui="modern"] .ops-job__time { font-size: 13px; color: var(--lg-text-2); font-variant-numeric: tabular-nums; display: inline-flex; gap: 10px; }
    html[data-ui="modern"] .ops-job__pri { color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-job__actions { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; }
    html[data-ui="modern"] .ops-job__actions form { margin: 0; }
    html[data-ui="modern"] .ops-none { display: flex; align-items: center; gap: 10px; margin: 0; color: var(--lg-text-2); }
    html[data-ui="modern"] .ops-pages { display: flex; justify-content: center; }

    {{-- The dispatch sheet: the classic Queue New Job card, slid in from the right. --}}
    html[data-ui="modern"] .ops-scrim { position: fixed; inset: 0; z-index: 65; border: 0; padding: 0; background: rgba(0, 0, 0, .45); opacity: 0; pointer-events: none; transition: opacity .35s var(--lg-spring); -webkit-backdrop-filter: blur(3px); backdrop-filter: blur(3px); }
    html[data-ui="modern"][data-ops-sheet] .ops-scrim { opacity: 1; pointer-events: auto; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell section.ds-card[data-ops-compose] { position: fixed !important; z-index: 70; top: 108px; right: 24px; bottom: 24px; width: min(560px, calc(100vw - 48px)); margin: 0 !important; overflow-y: auto; overscroll-behavior: contain; border-radius: var(--lg-r-xl) !important; background: var(--lg-sheen), var(--lg-fill), rgba(14, 14, 18, .9) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border) !important; box-shadow: var(--lg-edge), 0 30px 80px rgba(0, 0, 0, .55) !important; transform: translateX(calc(100% + 40px)); visibility: hidden; transition: transform .5s var(--lg-spring), visibility 0s linear .5s; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ops-compose] > .ds-card__header { display: none; }
    html[data-ui="modern"][data-theme][data-ops-sheet] body.admin-layout-shell section.ds-card[data-ops-compose] { transform: none; visibility: visible; transition: transform .5s var(--lg-spring), visibility 0s; }
    html[data-ui="modern"] .ops-sheet-head { display: flex !important; align-items: center; justify-content: space-between; gap: 10px; position: sticky; top: 0; z-index: 2; margin: -4px -4px 8px; padding: 6px 4px; font-size: 1.1rem; }
    @media (max-width: 900px) {
        html[data-ui="modern"] .ops-job__card { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .ops-job__actions { justify-content: flex-start; }
        html[data-ui="modern"] .ops-pulse__nums { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        html[data-ui="modern"] .ops-job { padding-left: 40px; }
        html[data-ui="modern"] .ops-job__dot { width: 30px; height: 30px; }
        html[data-ui="modern"] .ops-day__list::before { left: 14px; }
        html[data-ui="modern"] .ops-day__h { margin-left: 40px; }
    }
</style>

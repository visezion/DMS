{{--
    Modern view, Updates > Patch runs: "The window lanes". A lens counts the runs by state and shows the next window opening; every run
    below is a lane whose left bar carries the state (it flows while the run is live). Scheduling is the classic Schedule a patch run
    card (same route, fields, password confirmation), slid in from the right with the Schedule capsule. Included by
    admin/patch/runs.blade.php, which passes $opsSheetOpen. Reads $runs, $can.
--}}
@php
    $opsBy = $runs->groupBy('status')->map->count();
    $opsLive = (int) ($opsBy['running'] ?? 0) + (int) ($opsBy['scheduled'] ?? 0);
    $opsWait = (int) ($opsBy['awaiting_approval'] ?? 0);
    $opsAttn = (int) ($opsBy['needs_attention'] ?? 0);
    $opsDone = (int) ($opsBy['completed'] ?? 0);
    $opsNext = $runs->filter(fn ($r) => in_array($r->status, ['scheduled', 'awaiting_approval'], true) && $r->window_start && $r->window_start->isFuture())->sortBy('window_start')->first();
@endphp

<section class="mu-only ops-app ops-runs" data-mu-desk="ops-patch-runs" aria-label="Patch runs">
    <div class="ops-runs__lens mu-lg">
        <div class="ops-runs__tiles">
            <div data-s="run"><strong translate="no">{{ $opsLive }}</strong><span>Running</span></div>
            <div data-s="warn"><strong translate="no">{{ $opsWait }}</strong><span>Waiting for a decision</span></div>
            <div data-s="{{ $opsAttn > 0 ? 'bad' : 'off' }}"><strong translate="no">{{ $opsAttn }}</strong><span>Needs attention</span></div>
            <div data-s="ok"><strong translate="no">{{ $opsDone }}</strong><span>Completed</span></div>
        </div>
        <div class="ops-runs__next">
            @if ($opsNext)
                <p class="ops-title__eyebrow">Window opens</p>
                <a href="{{ route('admin.patch.runs.show', ['runId' => $opsNext->id]) }}" translate="no">{{ $opsNext->name }}</a>
                <span class="ops-mono" translate="no">{{ $opsNext->window_start?->format('Y-m-d H:i') }}</span>
            @else
                <p class="ops-title__eyebrow">Installs inside a time window</p>
                <span>Protected PCs are thawed first, checked after the install, and frozen again only when everything is fine.</span>
            @endif
            @if ($can['run'])
                <div class="ops-actions"><button type="button" class="ops-btn ops-btn--primary" data-ops-compose-open><x-icon name="calendar-clock" :size="16" /> <span>Schedule</span></button></div>
            @endif
        </div>
    </div>
</section>
@include('partials.modern-desk.ops-sheet')

<style>
    html[data-ui="modern"] .ops-runs__lens { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); gap: 22px; align-items: stretch; padding: 22px 28px; border-radius: var(--lg-r-xl); animation: ops-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ops-runs__tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
    html[data-ui="modern"] .ops-runs__tiles > div { display: grid; align-content: center; gap: 2px; padding: 12px 14px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .2); }
    html[data-ui="modern"] .ops-runs__tiles strong { font-size: 2.2rem; font-weight: 800; letter-spacing: -.04em; line-height: 1; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .ops-runs__tiles span { font-size: 11.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .ops-runs__tiles [data-s="warn"] strong { color: var(--lg-warn); }
    html[data-ui="modern"] .ops-runs__tiles [data-s="bad"] strong { color: var(--lg-bad); }
    html[data-ui="modern"] .ops-runs__tiles [data-s="ok"] strong { color: var(--lg-ok); }
    html[data-ui="modern"] .ops-runs__next { display: grid; align-content: center; gap: 6px; justify-items: start; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .ops-runs__next a { font-size: 1.3rem; font-weight: 750; letter-spacing: -.03em; color: var(--lg-text) !important; text-decoration: none; }
    @media (max-width: 900px) {
        html[data-ui="modern"] .ops-runs__lens { grid-template-columns: minmax(0, 1fr); padding: 18px; }
        html[data-ui="modern"] .ops-runs__tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
</style>

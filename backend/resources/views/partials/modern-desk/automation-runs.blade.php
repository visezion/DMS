{{--
    Modern view, Automation > Runs and one run: the flight recorder. The runs page is a lane: every run is a stop on a vertical line grouped by day, lit by
    its outcome (green done, amber waiting, red failed; a dashed ring marks a dry run). One run is a hero with its outcome and numbers above the chain of
    its steps; the approval form (password confirmation), Cancel and the alerts stay the classic ones. Included by admin/automation/runs.blade.php
    (part "runs") and run-show.blade.php (part "run"); reads that view's $runs or $run, $steps, $L. Modern view only (.mu-only).
--}}
@php
    $auPart = $part ?? 'runs';
    $auTone = static fn (?string $status): string => match (strtolower((string) $status)) {
        'succeeded', 'completed', 'success' => 'ok',
        'failed', 'timed_out', 'rejected', 'cancelled', 'canceled' => 'bad',
        'awaiting_approval', 'running', 'pending', 'waiting' => 'warn',
        default => '',
    };
@endphp
@if ($auPart === 'runs')
    <section class="mu-only au-root" data-mu-desk="automation-runs" aria-label="Runs">
        <div class="au-head">
            <div>
                <p class="au-eyebrow"><x-icon name="history" :size="14" /> <span>Automation</span></p>
                <h2>Runs</h2>
                <p>Every workflow run</p>
            </div>
            <a class="au-capsule" href="{{ route('admin.automation.index') }}"><x-icon name="arrow-left" :size="15" /><span>Back to workflows</span></a>
        </div>
        @if ($runs->isEmpty())
            <div class="au-empty au-glass"><x-icon name="history" :size="40" /><h3>No runs yet.</h3><p>Runs appear here as soon as a workflow starts.</p></div>
        @else
            @foreach ($runs->groupBy(fn ($r) => $r->created_at->format('Y-m-d')) as $day => $dayRuns)
                <div class="au-day">
                    <p class="au-cap">@if ($dayRuns->first()->created_at->isToday())<span>Today</span>@elseif ($dayRuns->first()->created_at->isYesterday())<span>Yesterday</span>@else<span translate="no">{{ $day }}</span>@endif</p>
                    <ol class="au-lane au-glass">
                        @foreach ($dayRuns as $run)
                            <li data-tone="{{ $auTone($run->status) }}" @if ($run->dry_run) data-dry @endif style="--i: {{ $loop->index }}">
                                <i aria-hidden="true"></i>
                                <a href="{{ route('admin.automation.runs.show', $run->id) }}" data-run-row>
                                    <strong>@if ($run->workflow?->name ?? ($run->definition['name'] ?? null))<span translate="no">{{ $run->workflow->name ?? $run->definition['name'] }}</span>@else<span>Workflow</span>@endif</strong>
                                    <span class="au-dim"><span>{{ \App\Support\AutomationLabels::trigger($run->trigger_type) }}</span> &middot; <span translate="no">{{ $run->device_count }}</span> <span>device(s)</span>@if ($run->dry_run) &middot; <span>dry run</span>@endif</span>
                                    <span class="au-side"><span class="au-chip" data-tone="{{ $auTone($run->status) }}"><i></i><span>{{ \App\Support\AutomationLabels::status($run->status) }}</span></span><span class="au-dim" translate="no">{{ $run->created_at->format('H:i') }}</span></span>
                                </a>
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endforeach
        @endif
    </section>
@else
    <section class="mu-only au-root" data-mu-desk="automation-run" aria-label="Automation run" data-state="{{ $run->status }}">
        <div class="au-hero au-glass">
            <span class="au-ring" data-tone="{{ $auTone($run->status) }}" aria-hidden="true"><x-icon :name="$auTone($run->status) === 'ok' ? 'check' : ($auTone($run->status) === 'bad' ? 'x' : 'history')" :size="30" /></span>
            <div>
                <p class="au-eyebrow"><x-icon name="history" :size="14" /> <span>Workflow run</span></p>
                <h2><span @if (! empty($run->definition['name'])) translate="no" @endif>{{ $runName }}</span></h2>
                <div class="au-chips">
                    <span class="au-chip" data-tone="{{ $auTone($run->status) }}"><i></i><span>{{ $L::status($run->status) }}</span></span>
                    @if ($run->dry_run)<span class="au-chip"><span>dry run</span></span>@endif
                    <span class="au-chip"><span>Steps</span> <b>{{ $steps->count() }}</b></span>
                    <span class="au-chip"><span>Devices</span> <b>{{ $run->device_count }}</b></span>
                </div>
            </div>
            <a class="au-capsule" href="{{ route('admin.automation.runs') }}"><span>All runs</span></a>
        </div>
        <p class="au-cap">Steps</p>
        @if ($steps->isEmpty())
            <div class="au-empty au-glass"><x-icon name="list-checks" :size="36" /><h3>No step has run yet.</h3><p>Steps appear here as the run reaches them.</p></div>
        @else
            <ol class="au-chain" data-au-chain>
                @foreach ($steps as $s)
                    <li data-tone="{{ $auTone($s->status) }}" style="--i: {{ $loop->index }}" data-step-row>
                        <b aria-hidden="true">{{ $loop->iteration }}</b>
                        <div class="au-glass au-step">
                            <div class="au-step__top"><span><code>{{ $s->step_id }}</code> <code class="au-dim">{{ $s->action }}</code></span>
                                <span class="au-chips">@if ($s->simulated)<span class="au-chip"><span>Simulated</span></span>@endif<span class="au-chip" data-tone="{{ $auTone($s->status) }}"><i></i><span>{{ $L::status($s->status) }}</span></span>@if ($s->attempt > 1)<span class="au-chip"><span>attempt</span> <span translate="no">{{ $s->attempt }}</span></span>@endif</span></div>
                            @if ($s->message)<p class="au-dim">{{ $s->message }}</p>@endif
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>
@endif

@once
<style>
    html[data-ui="modern"] [data-au-classic] { display: none !important; }
    html[data-ui="modern"] .mu-only.au-root { display: grid !important; gap: 14px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .au-root :is(h2, h3, p, ol) { margin: 0; }
    html[data-ui="modern"] .au-glass { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .au-glass::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .au-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px; animation: au-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] .au-head h2, html[data-ui="modern"] .au-hero h2 { font-size: clamp(1.9rem, 1.3rem + 1.8vw, 2.6rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.04; overflow-wrap: anywhere; }
    html[data-ui="modern"] .au-head p:not(.au-eyebrow) { margin-top: 6px; color: var(--lg-text-2); font-size: 15px; }
    html[data-ui="modern"] .au-eyebrow { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 6px; font-size: 12px; font-weight: 600; color: var(--lg-text-3); }
    html[data-ui="modern"] .au-cap { font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); padding: 0 6px; }
    html[data-ui="modern"] .au-capsule { display: inline-flex; align-items: center; gap: 7px; min-height: 36px; padding: 0 15px; border-radius: 999px; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text); font: 600 13px/1 var(--lg-font); text-decoration: none; transition: transform .25s var(--lg-spring), background .2s ease; }
    html[data-ui="modern"] .au-capsule:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .au-capsule:active { transform: scale(.97); }
    html[data-ui="modern"] .au-capsule:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .au-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: var(--lg-control); font-size: 12px; font-weight: 600; color: var(--lg-text-2); white-space: nowrap; }
    html[data-ui="modern"] .au-chip b { color: var(--lg-text); }
    html[data-ui="modern"] .au-chip i { width: 7px; height: 7px; border-radius: 50%; background: var(--lg-text-3); }
    html[data-ui="modern"] .au-chip[data-tone="ok"] i { background: var(--lg-ok); }
    html[data-ui="modern"] .au-chip[data-tone="warn"] i { background: var(--lg-warn); }
    html[data-ui="modern"] .au-chip[data-tone="bad"] i { background: var(--lg-bad); }
    html[data-ui="modern"] .au-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    html[data-ui="modern"] .au-dim { font-size: 13px; color: var(--lg-text-2); font-weight: 400; overflow-wrap: anywhere; }
    html[data-ui="modern"] .au-empty { display: grid; justify-items: center; gap: 8px; padding: 34px 20px; text-align: center; }
    html[data-ui="modern"] .au-empty p { color: var(--lg-text-2); font-size: 14px; }
    html[data-ui="modern"] .au-day { display: grid; gap: 6px; }

    html[data-ui="modern"] .au-lane { list-style: none; padding: 6px 0; }
    html[data-ui="modern"] .au-lane li { position: relative; animation: au-rise .4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 28ms); }
    html[data-ui="modern"] .au-lane li::before { content: ""; position: absolute; left: 28px; top: 0; bottom: 0; width: 2px; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .au-lane li:first-child::before { top: 50%; }
    html[data-ui="modern"] .au-lane li:last-child::before { bottom: 50%; }
    html[data-ui="modern"] .au-lane li:only-child::before { display: none; }
    html[data-ui="modern"] .au-lane li > i { position: absolute; z-index: 1; left: 22px; top: 50%; width: 14px; height: 14px; margin-top: -7px; border-radius: 50%; background: rgba(255, 255, 255, .5); box-shadow: 0 0 0 4px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .au-lane li[data-tone="ok"] > i { background: var(--lg-ok); }
    html[data-ui="modern"] .au-lane li[data-tone="warn"] > i { background: var(--lg-warn); }
    html[data-ui="modern"] .au-lane li[data-tone="bad"] > i { background: var(--lg-bad); }
    html[data-ui="modern"] .au-lane li[data-dry] > i { background: transparent; border: 2px dashed rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .au-lane li > a { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 2px 14px; align-items: center; padding: 13px 20px 13px 58px; color: inherit; text-decoration: none; transition: background .2s ease; }
    html[data-ui="modern"] .au-lane li > a:hover { background: rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .au-lane li > a:focus-visible { outline: 2px solid #fff; outline-offset: -3px; }
    html[data-ui="modern"] .au-lane strong { font-size: 15.5px; font-weight: 650; letter-spacing: -.01em; }
    html[data-ui="modern"] .au-lane a > .au-dim { grid-column: 1; }
    html[data-ui="modern"] .au-side { grid-column: 2; grid-row: 1 / span 2; display: grid; gap: 4px; justify-items: end; }

    html[data-ui="modern"] .au-hero { display: flex; flex-wrap: wrap; align-items: center; gap: 22px; padding: 24px 28px; border-radius: var(--lg-r-xl); animation: au-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] .au-hero > div { flex: 1 1 260px; min-width: 0; }
    html[data-ui="modern"] .au-ring { display: grid; place-items: center; flex: none; width: 76px; height: 76px; border-radius: 50%; border: 3px solid rgba(255, 255, 255, .5); background: var(--lg-control); }
    html[data-ui="modern"] .au-ring[data-tone="ok"] { border-color: var(--lg-ok); }
    html[data-ui="modern"] .au-ring[data-tone="warn"] { border-color: var(--lg-warn); animation: au-pulse 1.8s ease-in-out infinite; }
    html[data-ui="modern"] .au-ring[data-tone="bad"] { border-color: var(--lg-bad); }
    html[data-ui="modern"] .au-chain { list-style: none; padding: 0; display: grid; gap: 10px; position: relative; }
    html[data-ui="modern"] .au-chain li { position: relative; display: grid; grid-template-columns: 34px minmax(0, 1fr); gap: 12px; align-items: start; animation: au-rise .45s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 50ms); }
    html[data-ui="modern"] .au-chain li::before { content: ""; position: absolute; left: 16px; top: 34px; bottom: -12px; width: 2px; background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .au-chain li:last-child::before { display: none; }
    html[data-ui="modern"] .au-chain li > b { display: grid; place-items: center; width: 34px; height: 34px; border-radius: 50%; background: rgba(40, 40, 46, .9); border: 2px solid var(--lg-border); font-size: 13px; }
    html[data-ui="modern"] .au-chain li[data-tone="ok"] > b { background: #f5f5f7; color: var(--lg-on-light); border-color: var(--lg-ok); }
    html[data-ui="modern"] .au-chain li[data-tone="warn"] > b { border-color: var(--lg-warn); }
    html[data-ui="modern"] .au-chain li[data-tone="bad"] > b { border-color: var(--lg-bad); }
    html[data-ui="modern"] .au-step { padding: 12px 16px; display: grid; gap: 4px; min-width: 0; }
    html[data-ui="modern"] .au-step__top { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px 12px; align-items: center; }
    html[data-ui="modern"] .au-step .au-chips { margin-top: 0; }
    @keyframes au-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes au-pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(251, 191, 36, .4); } 50% { box-shadow: 0 0 0 8px rgba(251, 191, 36, 0); } }
    @media (max-width: 640px) {
        html[data-ui="modern"] .au-lane li > a { grid-template-columns: minmax(0, 1fr); padding-left: 52px; }
        html[data-ui="modern"] .au-side { grid-column: 1; grid-row: auto; justify-items: start; }
        html[data-ui="modern"] .au-hero { padding: 18px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.au-head, .au-lane li, .au-hero, .au-chain li, .au-ring) { animation: none !important; }
        html[data-ui="modern"] .au-capsule { transition: none; }
    }
</style>
@endonce

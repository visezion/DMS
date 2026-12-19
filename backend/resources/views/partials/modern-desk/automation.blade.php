{{--
    Modern view, Automation: a "flow canvas". Included by admin/automation/index.blade.php, so it reads that view's data
    ($workflows, $runs, $waiting, $templates, $can). Every workflow is a chain of nodes (trigger, its steps, its state) drawn on a
    dotted grid; the latest runs sit on a timeline lane. Real data only. The classic cards below it are hidden in this view only
    where the canvas shows the same thing (the workflow list, the waiting list, the templates, the recent runs).
--}}
@php
    $muL = \App\Support\AutomationLabels::class;
    // The words of a step action key: "notify" becomes "Send a notification" (the label of the action registry), or the key made readable.
    $muRegistry = app(\App\Services\Automation\ActionRegistry::class);
    $muActionLabel = fn (string $action): string => $muRegistry->has($action) ? $muRegistry->get($action)->label() : ucfirst(str_replace(['.', '_'], ' ', $action));
    $muTriggerIcon = ['schedule' => 'clock', 'event' => 'zap', 'manual' => 'play'];
    $muStepIcon = function (string $action): string {
        return match (true) {
            in_array($action, ['approval', 'approval.require'], true) => 'user-check',
            $action === 'notify' => 'bell',
            str_starts_with($action, 'ticket') => 'ticket',
            str_starts_with($action, 'patch') => 'refresh-cw',
            str_starts_with($action, 'package') => 'package',
            str_starts_with($action, 'protection') => 'shield-check',
            str_starts_with($action, 'device') || str_starts_with($action, 'find') => 'monitor',
            $action === 'wait' => 'history',
            $action === 'end' => 'flag',
            default => 'zap',
        };
    };
    $muFlows = $workflows->map(function ($w) use ($muL, $muTriggerIcon, $muStepIcon, $muActionLabel): array {
        $def = is_array($w->definition) ? $w->definition : [];
        $steps = collect(is_array($def['steps'] ?? null) ? $def['steps'] : [])->filter(fn ($s) => is_array($s))->values();
        $shown = $steps->take(4)->map(fn (array $s): array => [
            'id' => (string) ($s['id'] ?? ''),
            'action' => (string) ($s['action'] ?? ''),
            'icon' => $muStepIcon((string) ($s['action'] ?? '')),
            'approval' => in_array(($s['action'] ?? ''), ['approval', 'approval.require'], true),
            'label' => $muActionLabel((string) ($s['action'] ?? '')),
        ])->all();
        $type = (string) ($w->trigger_type ?: 'manual');

        return [
            'id' => $w->id,
            'name' => (string) $w->name,
            'status' => (string) $w->status,
            'published' => $w->status === 'published',
            'trigger' => $muL::trigger($type),
            'event' => $w->trigger_event ? $muL::event($w->trigger_event) : null,
            'tIcon' => $muTriggerIcon[$type] ?? 'zap',
            'steps' => $shown,
            'more' => max(0, $steps->count() - 4),
            'count' => $steps->count(),
            'version' => $w->version,
            'ai' => $w->origin === 'ai',
            'pre' => (bool) $w->pre_approved,
            'url' => route('admin.automation.workflows.show', $w->id),
        ];
    })->values();

    // Run lane: the latest runs, oldest on the left so time flows with the lines.
    $muRunTone = fn (string $s): string => match ($s) {
        'succeeded' => 'ok', 'failed', 'timed_out', 'rejected' => 'bad', 'awaiting_approval' => 'wait', 'cancelled' => 'idle', default => 'live',
    };
    $muRuns = $runs->reverse()->values();
    $muPublished = $workflows->where('status', 'published')->count();
    $muTemplates = collect($templates ?? [])->take(3);
@endphp

<section class="mu-only mu-desk-automation mu-automation" data-mu-desk="automation" aria-label="Flow canvas">
    <header class="mu-automation-top">
        <div class="mu-automation-stats">
            <span class="mu-automation-stat"><x-icon name="bot" :size="16" /> <strong translate="no">{{ $workflows->count() }}</strong> <span>Workflows</span></span>
            <span class="mu-automation-stat"><x-icon name="circle-check" :size="16" /> <strong translate="no">{{ $muPublished }}</strong> <span>Published</span></span>
            <span class="mu-automation-stat @if ($waiting->count() > 0) is-wait @endif"><x-icon name="user-check" :size="16" /> <strong translate="no">{{ $waiting->count() }}</strong> <span>Waiting for an approval</span></span>
            <span class="mu-automation-stat"><x-icon name="history" :size="16" /> <strong translate="no">{{ $runs->count() }}</strong> <span>Recent runs</span></span>
        </div>
    </header>

    <div class="mu-automation-canvas" data-count="{{ $muFlows->count() }}">
        @if ($muFlows->isEmpty())
            {{-- Empty: an example flow that draws itself, then pulses. --}}
            <div class="mu-automation-ghost" aria-label="Example workflow">
                <p class="mu-automation-ghost__tag"><x-icon name="sparkles" :size="15" /> <span>Example</span></p>
                <div class="mu-automation-chain is-ghost" aria-hidden="true">
                    <div class="mu-automation-node is-trigger" style="--n: 0"><x-icon name="clock" :size="22" /><span class="mu-automation-node__t">Trigger</span><span class="mu-automation-node__s">On a schedule</span></div>
                    <span class="mu-automation-link" style="--n: 1"></span>
                    <div class="mu-automation-node" style="--n: 2"><x-icon name="monitor" :size="22" /><span class="mu-automation-node__t">Step</span><span class="mu-automation-node__s">Steps</span></div>
                    <span class="mu-automation-link" style="--n: 3"></span>
                    <div class="mu-automation-node is-approval" style="--n: 4"><x-icon name="user-check" :size="22" /><span class="mu-automation-node__t">Approval</span><span class="mu-automation-node__s">Waiting for approval</span></div>
                    <span class="mu-automation-link" style="--n: 5"></span>
                    <div class="mu-automation-node is-end" style="--n: 6"><x-icon name="circle-check" :size="22" /><span class="mu-automation-node__t">Published</span><span class="mu-automation-node__s">Recent runs</span></div>
                </div>
                <h3>No workflows yet. Start from a template below.</h3>
                <p>A workflow is a list of steps that runs on a schedule, on an event or by hand.</p>
                @if ($can['edit'])
                    <div class="mu-automation-ghost__go"><a class="mu-automation-new" href="{{ route('admin.automation.workflows.create') }}"><x-icon name="plus" :size="16" /> <span>New workflow</span></a></div>
                @endif
            </div>
        @else
            @foreach ($muFlows as $muI => $f)
                <article class="mu-automation-flow" style="--i: {{ $muI }}" data-workflow-flow>
                    <div class="mu-automation-flow__head">
                        <a href="{{ $f['url'] }}" translate="no">{{ $f['name'] }}</a>
                        <span class="mu-automation-flow__meta"><span>version</span> <span translate="no">{{ $f['version'] }}</span>@if ($f['ai']) <span>·</span> <span>drafted by AI</span>@endif @if ($f['pre']) <span>·</span> <span>pre-approved</span>@endif</span>
                    </div>
                    <div class="mu-automation-chain">
                        <div class="mu-automation-node is-trigger" style="--n: 0"><x-icon :name="$f['tIcon']" :size="22" /><span class="mu-automation-node__t">{{ $f['trigger'] }}</span>@if ($f['event'])<span class="mu-automation-node__s">{{ $f['event'] }}</span>@endif</div>
                        @foreach ($f['steps'] as $muS => $s)
                            <span class="mu-automation-link" style="--n: {{ $muS * 2 + 1 }}"></span>
                            <div class="mu-automation-node @if ($s['approval']) is-approval @endif" style="--n: {{ $muS * 2 + 2 }}" @if ($s['id'] !== '') data-step-id="{{ $s['id'] }}" @endif><x-icon :name="$s['icon']" :size="22" /><span class="mu-automation-node__t">{{ $s['label'] }}</span></div>
                        @endforeach
                        @if ($f['more'] > 0)
                            <span class="mu-automation-link" style="--n: 9"></span>
                            <div class="mu-automation-node is-more" style="--n: 10"><span class="mu-automation-node__t" translate="no">+{{ $f['more'] }}</span><span class="mu-automation-node__s">Steps</span></div>
                        @endif
                        <span class="mu-automation-link" style="--n: 11"></span>
                        <div class="mu-automation-node is-end @if ($f['published']) is-live @endif" style="--n: 12"><x-icon :name="$f['published'] ? 'circle-check' : 'flag'" :size="22" /><span class="mu-automation-node__t">{{ $muL::status($f['status']) }}</span></div>
                    </div>
                </article>
            @endforeach
        @endif
    </div>

    @if ($waiting->isNotEmpty())
        {{-- Waiting for an approval: the runs that stopped at an approval step. --}}
        <div class="mu-automation-wait">
            <p class="mu-automation-wait__t"><x-icon name="user-check" :size="17" /> <span>Waiting for an approval</span></p>
            @foreach ($waiting as $wr)
                <a class="mu-automation-wait__chip" href="{{ route('admin.automation.runs.show', $wr->id) }}">@if (! empty($wr->definition['name']))<span translate="no">{{ $wr->definition['name'] }}</span>@else<span>Workflow</span>@endif <span class="mu-automation-wait__ago" translate="no">{{ $wr->created_at->diffForHumans() }}</span></a>
            @endforeach
        </div>
    @endif

    {{-- Run lane: a pulse for each recent run. --}}
    <section class="mu-automation-lane" aria-label="Recent runs">
        <p class="mu-automation-lane__t"><x-icon name="history" :size="17" /> <span>Recent runs</span></p>
        @if ($muRuns->isEmpty())
            <div class="mu-automation-lane__track is-empty"><span class="mu-automation-lane__line"></span><span class="mu-automation-lane__none">Nothing has run yet.</span></div>
        @else
            <div class="mu-automation-lane__track">
                <span class="mu-automation-lane__line" aria-hidden="true"></span>
                @foreach ($muRuns as $muR => $r)
                    <a class="mu-automation-pulse" data-tone="{{ $muRunTone((string) $r->status) }}" style="--r: {{ $muR }}" href="{{ route('admin.automation.runs.show', $r->id) }}">
                        <span class="mu-automation-pulse__dot"></span>
                        <span class="mu-automation-pulse__name">@if (! empty($r->definition['name']))<span translate="no">{{ $r->definition['name'] }}</span>@else<span>Workflow</span>@endif @if ($r->dry_run)<span>(<span>dry run</span>)</span>@endif</span>
                        <span class="mu-automation-pulse__st">{{ $muL::status($r->status) }}</span>
                        <span class="mu-automation-pulse__ago" translate="no">{{ $r->created_at->diffForHumans() }}</span>
                    </a>
                @endforeach
            </div>
        @endif
    </section>

    @if ($can['edit'] && $muTemplates->isNotEmpty())
        {{-- Templates: the same starting points as the classic cards. --}}
        <div class="mu-automation-tpl" aria-label="Templates">
            <p class="mu-automation-lane__t"><x-icon name="layers" :size="17" /> <span>Templates</span></p>
            <div class="mu-automation-tpl__row">
                @foreach ($templates as $muKey => $muT)
                    <a class="mu-automation-tpl__card" href="{{ route('admin.automation.workflows.create', ['template' => $muKey]) }}"><strong>{{ $muT['name'] }}</strong><span>{{ $muT['summary'] }}</span><em><x-icon name="plus" :size="14" /> <span>Use this template</span></em></a>
                @endforeach
            </div>
        </div>
    @endif
</section>

<style>
    {{-- Hidden in the modern view only where the canvas shows the same thing: the counters, the workflow list, the waiting list, the templates and the recent runs. The AI line, alerts and the header with New workflow stay. --}}
    html[data-ui="modern"] .ds-page > .ds-stats,
    html[data-ui="modern"] [data-waiting-approvals],
    html[data-ui="modern"] [data-workflows],
    html[data-ui="modern"] [data-templates],
    html[data-ui="modern"] [data-recent-runs] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-automation { display: grid !important; gap: 18px; margin: 0 0 120px; color: #e8eef5; animation: mu-automation-in .5s cubic-bezier(.2, .8, .2, 1) backwards; }
    @keyframes mu-automation-in { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }

    html[data-ui="modern"] .mu-automation-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
    html[data-ui="modern"] .mu-automation-stats { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-automation-stat { display: inline-flex; align-items: center; gap: 8px; padding: 6px 14px; border-radius: 10px; font-size: 13px; color: #cbd5e1; background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .3); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mu-automation-stat .ds-icon { color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-automation-stat strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-automation-stat.is-wait { border-color: rgba(255, 255, 255, .4); animation: mu-automation-glow 2s ease-in-out infinite; }
    html[data-ui="modern"] .mu-automation-stat.is-wait .ds-icon { color: #fbbf24; }
    @keyframes mu-automation-glow { 50% { border-color: rgba(255, 255, 255, .22); } }
    html[data-ui="modern"] .mu-automation-new { display: inline-flex; align-items: center; gap: 8px; padding: 9px 20px; border-radius: 12px; font-size: 14px; font-weight: 700; text-decoration: none; color: #fff !important; background: rgba(255, 255, 255, .16); border: 1px solid rgba(255, 255, 255, .4); box-shadow: 0 8px 24px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .28); transition: transform .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-automation-new:hover { transform: translateY(-2px); box-shadow: 0 12px 30px rgba(0, 0, 0, .4), inset 0 1px 0 rgba(255, 255, 255, .28); }

    html[data-ui="modern"] .mu-automation-canvas { position: relative; display: grid; gap: 14px; padding: 22px; border-radius: 22px; overflow: hidden; min-height: 240px; background-color: var(--mu-panel-fill); background-image: radial-gradient(rgba(255, 255, 255, .16) 1.2px, transparent 1.3px); background-size: 24px 24px; border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .3); box-shadow: 0 18px 44px rgba(0, 0, 0, .35); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); animation: mu-automation-pan 40s linear infinite; }
    @keyframes mu-automation-pan { to { background-position: 240px 120px; } }

    html[data-ui="modern"] .mu-automation-flow { padding: 14px 16px 18px; border-radius: 18px; background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .28); box-shadow: 0 10px 26px rgba(0, 0, 0, .3); animation: mu-automation-flow-in .6s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(var(--i, 0) * 110ms); transition: border-color .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-automation-flow:hover { border-color: rgba(255, 255, 255, .4); box-shadow: 0 14px 34px rgba(0, 0, 0, .4); }
    @keyframes mu-automation-flow-in { from { opacity: 0; transform: translateX(-26px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-automation-flow__head { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 14px; margin-bottom: 12px; }
    html[data-ui="modern"] .mu-automation-flow__head a { font-size: 1.1rem; font-weight: 650; color: #fff !important; text-decoration: none; }
    html[data-ui="modern"] .mu-automation-flow__head a:hover { color: #e2e8f0 !important; text-decoration: underline; }
    html[data-ui="modern"] .mu-automation-flow__meta { font-size: 12.5px; color: #94a3b8; }

    html[data-ui="modern"] .mu-automation-chain { display: flex; align-items: center; gap: 0; overflow-x: auto; padding: 4px 2px 6px; }
    html[data-ui="modern"] .mu-automation-node { flex: none; display: grid; justify-items: center; gap: 3px; width: 142px; padding: 12px 10px; border-radius: 16px; text-align: center; position: relative; background: rgba(255, 255, 255, .07); border: 1px solid rgba(255, 255, 255, .18); border-top-color: rgba(255, 255, 255, .34); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); box-shadow: 0 8px 20px rgba(0, 0, 0, .3); animation: mu-automation-node-in .5s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(var(--n, 0) * 90ms + var(--i, 0) * 110ms); transition: transform .2s, border-color .2s; }
    html[data-ui="modern"] .mu-automation-node:hover { transform: translateY(-3px); border-color: rgba(255, 255, 255, .45); }
    @keyframes mu-automation-node-in { from { opacity: 0; transform: scale(.7); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-automation-node .ds-icon { color: rgba(255, 255, 255, .9); }
    html[data-ui="modern"] .mu-automation-node__t { max-width: 100%; font-size: 13.5px; font-weight: 650; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-automation-node__s { max-width: 100%; font-size: 11.5px; color: #94a3b8; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-automation-node.is-trigger { background: rgba(255, 255, 255, .13); border-color: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-automation-node.is-approval::after, html[data-ui="modern"] .mu-automation-node.is-end.is-live::after { content: ""; position: absolute; top: 9px; right: 9px; width: 7px; height: 7px; border-radius: 50%; background: #fbbf24; }
    html[data-ui="modern"] .mu-automation-node.is-end.is-live::after { background: #34d399; }
    html[data-ui="modern"] .mu-automation-node.is-more { width: 86px; border-style: dashed; }

    html[data-ui="modern"] .mu-automation-link { position: relative; flex: none; width: 54px; height: 2px; overflow: visible; background: repeating-linear-gradient(90deg, rgba(255, 255, 255, .55) 0 6px, transparent 6px 11px); background-size: 22px 2px; animation: mu-automation-dash .9s linear infinite; }
    @keyframes mu-automation-dash { to { background-position: 22px 0; } }
    html[data-ui="modern"] .mu-automation-link::after { content: ""; position: absolute; left: 0; top: -3px; width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .9); animation: mu-automation-spark 2.2s ease-in-out infinite; animation-delay: calc(var(--n, 0) * 180ms); }
    @keyframes mu-automation-spark { 0% { left: 0; opacity: 0; } 15%, 85% { opacity: 1; } 100% { left: calc(100% - 8px); opacity: 0; } }

    html[data-ui="modern"] .mu-automation-ghost { display: grid; justify-items: center; gap: 10px; padding: 14px 6px 8px; text-align: center; }
    html[data-ui="modern"] .mu-automation-ghost__tag { display: inline-flex; align-items: center; gap: 7px; margin: 0; font-size: 12px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; color: #cbd5e1; }
    html[data-ui="modern"] .mu-automation-ghost h3 { margin: 8px 0 0; font-size: 1.4rem; font-weight: 650; color: #fff; }
    html[data-ui="modern"] .mu-automation-ghost p { margin: 0; font-size: 14px; color: #b6c2d0; max-width: 520px; }
    html[data-ui="modern"] .mu-automation-ghost__go { margin-top: 10px; }
    html[data-ui="modern"] .mu-automation-chain.is-ghost { max-width: 100%; margin-top: 4px; padding-inline: 8px; }
    html[data-ui="modern"] .is-ghost .mu-automation-node { background: rgba(255, 255, 255, .03); border: 1.5px dashed rgba(255, 255, 255, .4); box-shadow: none; opacity: .85; animation-duration: .7s; animation-delay: calc(var(--n, 0) * 380ms); }
    html[data-ui="modern"] .is-ghost .mu-automation-link { transform-origin: left; animation: mu-automation-draw .6s ease-out backwards, mu-automation-dash .9s linear infinite; animation-delay: calc(var(--n, 0) * 380ms), 0s; }
    @keyframes mu-automation-draw { from { transform: scaleX(0); opacity: 0; } to { transform: none; opacity: 1; } }
    html[data-ui="modern"] .is-ghost .mu-automation-link::after { animation-delay: calc(var(--n, 0) * 380ms + 1.2s); }

    html[data-ui="modern"] .mu-automation-wait { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 12px 16px; border-radius: 16px; background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .3); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mu-automation-wait__t { display: inline-flex; align-items: center; gap: 8px; margin: 0; font-size: 13.5px; font-weight: 650; color: #f1f5f9; }
    html[data-ui="modern"] .mu-automation-wait__t .ds-icon { color: #fbbf24; }
    html[data-ui="modern"] .mu-automation-wait__chip { display: inline-flex; align-items: center; gap: 8px; padding: 5px 14px; border-radius: 99px; font-size: 13px; color: #fff !important; text-decoration: none; background: rgba(255, 255, 255, .08); border: 1px solid rgba(255, 255, 255, .22); transition: transform .2s, box-shadow .2s, border-color .2s; }
    html[data-ui="modern"] .mu-automation-wait__chip:hover { transform: translateY(-2px); border-color: rgba(255, 255, 255, .5); box-shadow: 0 8px 20px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mu-automation-wait__ago { font-size: 11.5px; color: #94a3b8; }

    html[data-ui="modern"] .mu-automation-lane { padding: 14px 18px 12px; border-radius: 18px; background: var(--mu-panel-fill); border: 1px solid rgba(255, 255, 255, .14); border-top-color: rgba(255, 255, 255, .28); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); }
    html[data-ui="modern"] .mu-automation-lane__t { display: inline-flex; align-items: center; gap: 8px; margin: 0 0 8px; font-size: 13.5px; font-weight: 650; color: #f1f5f9; }
    html[data-ui="modern"] .mu-automation-lane__t .ds-icon { color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-automation-lane__track { position: relative; display: flex; align-items: flex-start; justify-content: space-between; gap: 6px; padding: 10px 0 2px; overflow-x: auto; }
    html[data-ui="modern"] .mu-automation-lane__line { position: absolute; left: 0; right: 0; top: 20px; height: 2px; background: linear-gradient(90deg, transparent, rgba(255, 255, 255, .3), transparent); }
    html[data-ui="modern"] .mu-automation-lane__none { position: relative; font-size: 14px; color: #94a3b8; padding-top: 8px; }
    html[data-ui="modern"] .mu-automation-lane__track.is-empty { min-height: 50px; }
    html[data-ui="modern"] .mu-automation-pulse { position: relative; flex: 1 1 0; min-width: 96px; display: grid; justify-items: center; gap: 2px; text-align: center; text-decoration: none; color: #e2e8f0 !important; --tone: 161, 161, 170; animation: mu-automation-node-in .5s cubic-bezier(.2, .8, .2, 1) backwards; animation-delay: calc(var(--r, 0) * 70ms + .3s); }
    html[data-ui="modern"] .mu-automation-pulse[data-tone="ok"] { --tone: 52, 211, 153; }
    html[data-ui="modern"] .mu-automation-pulse[data-tone="bad"] { --tone: 251, 113, 133; }
    html[data-ui="modern"] .mu-automation-pulse[data-tone="wait"] { --tone: 251, 191, 36; }
    html[data-ui="modern"] .mu-automation-pulse[data-tone="live"] { --tone: 244, 244, 245; }
    html[data-ui="modern"] .mu-automation-pulse__dot { position: relative; width: 11px; height: 11px; margin: 3px 0 8px; border-radius: 50%; background: rgb(var(--tone)); transition: transform .2s; }
    html[data-ui="modern"] .mu-automation-pulse__dot::after { content: ""; position: absolute; inset: -4px; border-radius: 50%; border: 2px solid rgba(var(--tone), .8); opacity: 0; animation: mu-automation-ring 2.4s ease-out infinite; animation-delay: calc(var(--r, 0) * 260ms); }
    html[data-ui="modern"] .mu-automation-pulse[data-tone="idle"] .mu-automation-pulse__dot::after { display: none; }
    @keyframes mu-automation-ring { 0% { transform: scale(.8); opacity: .9; } 100% { transform: scale(2.6); opacity: 0; } }
    html[data-ui="modern"] .mu-automation-pulse:hover .mu-automation-pulse__dot { transform: scale(1.35); }
    html[data-ui="modern"] .mu-automation-pulse__name { max-width: 120px; font-size: 12.5px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-automation-pulse__st { font-size: 11.5px; color: #cbd5e1; }
    html[data-ui="modern"] .mu-automation-pulse__ago { font-size: 11px; color: #94a3b8; }

    html[data-ui="modern"] .mu-automation-tpl__row { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; }
    html[data-ui="modern"] .mu-automation-tpl__card { display: grid; gap: 6px; padding: 14px 16px; border-radius: 16px; text-decoration: none; color: #e2e8f0 !important; background: var(--mu-panel-fill); border: 1px dashed rgba(255, 255, 255, .3); -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); transition: transform .2s, border-color .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-automation-tpl__card:hover { transform: translateY(-3px); border-style: solid; border-color: rgba(255, 255, 255, .5); box-shadow: 0 12px 28px rgba(0, 0, 0, .4); }
    html[data-ui="modern"] .mu-automation-tpl__card strong { color: #fff; font-size: 14.5px; }
    html[data-ui="modern"] .mu-automation-tpl__card span { font-size: 13px; color: #b6c2d0; }
    html[data-ui="modern"] .mu-automation-tpl__card em { display: inline-flex; align-items: center; gap: 6px; font-style: normal; font-size: 12.5px; font-weight: 650; color: #e2e8f0; }

    @media (max-width: 760px) {
        html[data-ui="modern"] .mu-automation-canvas { padding: 12px; }
        html[data-ui="modern"] .mu-automation-node { width: 118px; }
        html[data-ui="modern"] .mu-automation-link { width: 34px; }
        html[data-ui="modern"] .mu-automation-new { justify-content: center; width: 100%; }
        html[data-ui="modern"] .mu-automation-lane__track { justify-content: flex-start; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-automation, html[data-ui="modern"] .mu-desk-automation *, html[data-ui="modern"] .mu-desk-automation *::after { animation: none !important; transition: none !important; }
    }
</style>

{{--
    Modern view, Printing overview: "The Paper Path". The setup steps are stations on a sheet's path through the machine (a line that draws itself
    and lights each finished station), and the sync status of the PCs is a row of output trays whose fill shows how many PCs sit in each one.
    Included by admin/printing/index.blade.php, so it reads that view's $setup, $setupSummary, $noServer, $can and $summary (all already computed
    there, nothing extra is queried). Same routes and field names as the classic cards, which stay underneath and are hidden only in the modern
    view (data-printing-setup, data-sync-status). Shown only in the modern view (.mu-only).
--}}
@php
    $poDone = (int) $setupSummary['done'];
    $poTotal = max(1, (int) $setupSummary['total']);
    $poPct = (int) round($poDone / $poTotal * 100);
    $poLabels = ['idle' => 'Waiting', 'queued' => 'Sent to the PC', 'applied' => 'Done', 'partial' => 'Partly done', 'failed' => 'Failed', 'refused' => 'Refused'];
    $poTone = ['applied' => 'ok', 'partial' => 'warn', 'refused' => 'warn', 'failed' => 'bad', 'idle' => 'idle', 'queued' => 'idle'];
    $poSum = max(1, (int) array_sum($summary['by_status']));
    $poNext = $setupSummary['next']['key'] ?? null;
@endphp
<section class="mu-only mu-lg po" data-pr-overview aria-label="Printing setup and sync">
    <div class="po-head">
        <div>
            <h2>The paper path</h2>
            <p>@if ($setupSummary['next'])<span>Next step:</span> {{ $setupSummary['next']['todo'] }}@else<span>Printing is set up. The optional step below is for PaperCut.</span>@endif</p>
        </div>
        <div class="po-ring" style="--p: {{ $poPct }}" data-pr-progress="{{ $poDone }}/{{ $poTotal }}" role="img" aria-label="{{ $poDone }} / {{ $poTotal }}">
            <svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="15.5" class="po-ring__bg"/><circle cx="18" cy="18" r="15.5" class="po-ring__fg" pathLength="100"/></svg>
            <b translate="no">{{ $poDone }}/{{ $poTotal }}</b>
        </div>
    </div>
    <ol class="po-path" style="--n: {{ count($setup) }}">
        @foreach ($setup as $step)
            <li class="po-stop" data-pr-step="{{ $step['key'] }}" data-done="{{ $step['done'] ? '1' : '0' }}" @if ($poNext === $step['key']) data-next @endif style="--i: {{ $loop->index }}">
                <span class="po-dot" aria-hidden="true"><x-icon :name="$step['done'] ? 'circle-check' : ($step['optional'] ? 'circle-dashed' : 'circle-x')" :size="22" /></span>
                <div class="po-card">
                    <strong>{{ $step['title'] }}@if ($step['optional']) <em>(optional)</em>@endif</strong>
                    <span>{{ $step['detail'] }}</span>
                    @if (! empty($step['items']))<ul>@foreach ($step['items'] as $item)<li>{{ $item }}</li>@endforeach</ul>@endif
                    <div class="po-acts">
                        @if (! $step['done'] && $step['url'])<a class="po-btn po-btn--main" href="{{ $step['url'] }}">{{ $step['action'] }}</a>@endif
                        @if ($step['key'] === 'server' && ! $step['done'] && $can['manage'])
                            <form method="post" action="{{ route('admin.printing.servers.no-server') }}">@csrf<input type="hidden" name="value" value="1"><button type="submit" class="po-btn" data-pr-no-server>I only use direct network printers</button></form>
                        @endif
                        @if ($step['key'] === 'server' && $noServer && $can['manage'])
                            <form method="post" action="{{ route('admin.printing.servers.no-server') }}">@csrf<input type="hidden" name="value" value="0"><button type="submit" class="po-btn">I use a print server after all</button></form>
                        @endif
                    </div>
                </div>
            </li>
        @endforeach
    </ol>

    <div class="po-trays" data-pr-trays>
        <h3>PCs by printer sync status</h3>
        @if (array_sum($summary['by_status']) === 0)
            <p class="po-empty">No PC has been given a printer yet.</p>
        @else
            <ul>
                @foreach ($poLabels as $key => $label)
                    @php $n = (int) ($summary['by_status'][$key] ?? 0); @endphp
                    <li style="--i: {{ $loop->index }}">
                        <a href="{{ route('admin.printing.pcs', ['status' => $key]) }}" class="po-tray" data-tone="{{ $n > 0 ? $poTone[$key] : 'zero' }}" data-pr-tray="{{ $key }}" style="--f: {{ round($n / $poSum * 100) }}%">
                            <span class="po-tray__fill" aria-hidden="true"></span>
                            <b translate="no">{{ $n }}</b>
                            <span>{{ $label }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>

<style>
html[data-ui="modern"] [data-printing-setup], html[data-ui="modern"] [data-sync-status] { display: none !important; }
html[data-ui="modern"] .po { padding: 24px 26px 26px; border-radius: var(--lg-r-xl); color: var(--lg-text); font-family: var(--lg-font); }
html[data-ui="modern"] .po-head { display: flex; align-items: center; justify-content: space-between; gap: 18px; margin-bottom: 20px; }
html[data-ui="modern"] .po-head h2 { margin: 0; font-size: 1.6rem; font-weight: 800; letter-spacing: -.04em; }
html[data-ui="modern"] .po-head p { margin: 4px 0 0; color: var(--lg-text-2); font-size: .9rem; }
html[data-ui="modern"] .po-ring { position: relative; width: 72px; height: 72px; flex: none; display: grid; place-items: center; }
html[data-ui="modern"] .po-ring svg { position: absolute; inset: 0; transform: rotate(-90deg); }
html[data-ui="modern"] .po-ring__bg { fill: none; stroke: var(--lg-control); stroke-width: 3; }
html[data-ui="modern"] .po-ring__fg { fill: none; stroke: var(--lg-control-on); stroke-width: 3; stroke-linecap: round; stroke-dasharray: 100; stroke-dashoffset: calc(100 - var(--p)); animation: po-draw 1.4s var(--lg-spring) both; }
html[data-ui="modern"] .po-ring b { font-size: .95rem; letter-spacing: -.02em; }
@keyframes po-draw { from { stroke-dashoffset: 100; } }

html[data-ui="modern"] .po-path { list-style: none; margin: 0; padding: 0 0 0 4px; position: relative; display: grid; gap: 12px; }
html[data-ui="modern"] .po-path::before { content: ""; position: absolute; left: 21px; top: 18px; bottom: 18px; width: 2px; background: linear-gradient(var(--lg-control-on), var(--lg-control-on)) top / 100% 100% no-repeat; opacity: .35; transform-origin: top; animation: po-line 1.2s var(--lg-spring) both; }
@keyframes po-line { from { transform: scaleY(0); } }
html[data-ui="modern"] .po-stop { position: relative; display: flex; gap: 14px; align-items: flex-start; animation: pr-rise .6s var(--lg-spring) backwards; animation-delay: calc(.12s + var(--i) * .07s); }
html[data-ui="modern"] .po-dot { position: relative; z-index: 1; flex: none; display: grid; place-items: center; width: 34px; height: 34px; border-radius: 50%; background: var(--lg-control); color: var(--lg-text-3); backdrop-filter: blur(6px); }
html[data-ui="modern"] .po-stop[data-done="1"] .po-dot { background: var(--lg-ok); color: #06231a; }
html[data-ui="modern"] .po-stop[data-next] .po-dot { background: var(--lg-control-on); color: var(--lg-on-light); animation: pr-pulse-w 2.2s ease-out infinite; }
@keyframes pr-pulse-w { 0% { box-shadow: 0 0 0 0 rgba(245, 245, 247, .5); } 100% { box-shadow: 0 0 0 12px rgba(245, 245, 247, 0); } }
html[data-ui="modern"] .po-card { flex: 1; min-width: 0; display: grid; gap: 3px; padding: 12px 16px; border-radius: var(--lg-r-md); background: var(--lg-control); border: 1px solid transparent; transition: border-color .3s, transform .35s var(--lg-spring); }
html[data-ui="modern"] .po-stop[data-next] .po-card { border-color: var(--lg-edge); }
html[data-ui="modern"] .po-stop[data-done="1"] .po-card { opacity: .78; }
html[data-ui="modern"] .po-card strong { font-size: .98rem; letter-spacing: -.015em; }
html[data-ui="modern"] .po-card em { font-style: normal; font-weight: 500; color: var(--lg-text-3); font-size: .8rem; }
html[data-ui="modern"] .po-card > span { font-size: .84rem; color: var(--lg-text-2); }
html[data-ui="modern"] .po-card ul { margin: 4px 0 0; padding-left: 18px; font-size: .8rem; color: var(--lg-text-2); }
html[data-ui="modern"] .po-acts { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
html[data-ui="modern"] .po-acts:empty { display: none; }
html[data-ui="modern"] .po-acts form { margin: 0; }
html[data-ui="modern"] .po-btn { display: inline-flex; align-items: center; padding: 8px 16px; border: 0; border-radius: 999px; background: var(--lg-control); color: var(--lg-text); font: 600 .82rem var(--lg-font); text-decoration: none; cursor: pointer; transition: transform .25s var(--lg-spring), background .25s; }
html[data-ui="modern"] .po-btn:hover { background: rgba(255, 255, 255, .24); }
html[data-ui="modern"] .po-btn:active { transform: scale(.97); }
html[data-ui="modern"] .po-btn:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
html[data-ui="modern"] .po-btn--main { background: var(--lg-control-on); color: var(--lg-on-light); }
html[data-ui="modern"] .po-btn--main:hover { background: #fff; }

html[data-ui="modern"] .po-trays { margin-top: 26px; padding-top: 22px; border-top: 1px solid var(--lg-sep); }
html[data-ui="modern"] .po-trays h3 { margin: 0 0 12px; font-size: 1.05rem; font-weight: 700; letter-spacing: -.02em; }
html[data-ui="modern"] .po-trays ul { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 10px; }
html[data-ui="modern"] .po-empty { margin: 0; color: var(--lg-text-2); font-size: .9rem; }
html[data-ui="modern"] .po-tray { position: relative; overflow: hidden; display: grid; gap: 2px; align-content: end; min-height: 108px; padding: 14px 16px; border-radius: var(--lg-r-md); background: var(--lg-control); color: var(--lg-text); text-decoration: none; transition: transform .35s var(--lg-spring); animation: pr-rise .6s var(--lg-spring) backwards; animation-delay: calc(.2s + var(--i) * .06s); }
html[data-ui="modern"] .po-tray:hover { transform: translateY(-3px); }
html[data-ui="modern"] .po-tray:active { transform: scale(.97); }
html[data-ui="modern"] .po-tray:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
html[data-ui="modern"] .po-tray b { position: relative; font-size: 1.9rem; font-weight: 800; letter-spacing: -.04em; line-height: 1; }
html[data-ui="modern"] .po-tray > span:last-child { position: relative; font-size: .8rem; color: var(--lg-text-2); }
html[data-ui="modern"] .po-tray__fill { position: absolute; left: 0; right: 0; bottom: 0; height: max(var(--f), 6px); background: rgba(255, 255, 255, .13); transform-origin: bottom; animation: po-fill 1s var(--lg-spring) both; }
@keyframes po-fill { from { transform: scaleY(0); } }
html[data-ui="modern"] .po-tray[data-tone="ok"] .po-tray__fill { background: rgba(52, 211, 153, .4); }
html[data-ui="modern"] .po-tray[data-tone="warn"] .po-tray__fill { background: rgba(251, 191, 36, .4); }
html[data-ui="modern"] .po-tray[data-tone="bad"] .po-tray__fill { background: rgba(251, 113, 133, .45); }
html[data-ui="modern"] .po-tray[data-tone="zero"] { opacity: .6; }
html[data-ui="modern"] .po-tray[data-tone="zero"] .po-tray__fill { display: none; }
@media (max-width: 1100px) { html[data-ui="modern"] .po-trays ul { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 560px) {
    html[data-ui="modern"] .po { padding: 18px 14px 20px; }
    html[data-ui="modern"] .po-trays ul { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    html[data-ui="modern"] .po-head h2 { font-size: 1.35rem; }
}
@media (prefers-reduced-motion: reduce) {
    html[data-ui="modern"] .po *, html[data-ui="modern"] .po-path::before { animation: none !important; transition: none !important; }
}
</style>

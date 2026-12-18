{{--
    Modern view, Inventory > Asset register > Reports: "Report sheets". The same counts as the classic page (register totals, status, kind, age,
    warranty, license compliance), laid out as loose printed sheets on a desk: each sheet has a big serif headline number and a small chart whose
    strokes draw themselves. Included by admin/assets/register/reports.blade.php, so it reads that view's $summary (AssetReports) and $licenceStatus
    (SoftwareCompliance), both already built by the controller; no extra reads. Shown only in the modern view (.mu-only). There it replaces the
    classic number cards and the three report blocks (data-reports-classic). The links keep the route's own assets.view permission.
--}}
@php
    $muSum = $summary;
    $muTotal = (int) ($muSum['total'] ?? 0);
    $muManaged = (int) ($muSum['managed'] ?? 0);
    $muUnmanaged = (int) ($muSum['unmanaged'] ?? 0);
    $muStatus = $muSum['by_status'] ?? [];
    $muStatusMax = max(1, ...array_map('intval', array_merge([0], array_values($muStatus))));
    $muKinds = collect($muSum['by_kind'] ?? [])->map(fn ($n) => (int) $n)->sortDesc();
    $muKindMax = max(1, (int) $muKinds->max());
    $muAge = collect($muSum['age'] ?? [])->map(fn ($n) => (int) $n);
    $muAgeMax = max(1, (int) $muAge->max());
    $muAgeN = $muAge->count();
    $muPts = [];
    foreach ($muAge->values() as $muI => $muV) {
        $muPts[] = [round(($muI + .5) / max($muAgeN, 1) * 100, 2), round(54 - 44 * $muV / $muAgeMax, 2)];
    }
    $muLine = collect($muPts)->map(fn ($p, $i) => ($i === 0 ? 'M' : 'L').$p[0].' '.$p[1])->implode(' ');
    $muArea = $muPts === [] ? '' : $muLine.' L'.end($muPts)[0].' 58 L'.$muPts[0][0].' 58 Z';
    $muW = $muSum['warranty'] ?? ['valid' => 0, 'expired' => 0, 'unknown' => 0];
    $muWTotal = (int) $muW['valid'] + (int) $muW['expired'] + (int) $muW['unknown'];
    $muArcs = [];
    $muStart = 0.0;
    foreach (['valid', 'expired', 'unknown'] as $muKey) {
        $muLen = $muWTotal > 0 ? round((int) $muW[$muKey] / $muWTotal * 100, 2) : 0;
        if ($muLen > 0) {
            $muGap = $muLen < 100 ? 1.2 : 0;
            $muArcs[$muKey] = ['len' => max(round($muLen - $muGap, 2), .1), 'rest' => round(100 - max($muLen - $muGap, .1), 2), 'off' => -round($muStart, 2)];
        }
        $muStart += $muLen;
    }
    $muValidPct = $muWTotal > 0 ? (int) round((int) $muW['valid'] / $muWTotal * 100) : 0;
    $muLic = ['compliant' => 'Compliant', 'over' => 'Over', 'expiring' => 'Expiring', 'expired' => 'Expired'];
    $muLicTotal = 0;
    foreach (array_keys($muLic) as $muLk) {
        $muLicTotal += (int) ($licenceStatus[$muLk] ?? 0);
    }
@endphp

<section class="mu-only mu-desk-areports" data-mu-desk="asset-reports" aria-label="Asset reports">
    <header class="mu-ar-head">
        <div class="mu-ar-head__title">
            <span class="mu-ar-kicker">Asset reports</span>
            <h2>Reports on your desk</h2>
            <p>Counts from the register and from agent inventory. Use them for audits and budgeting.</p>
        </div>
        <div class="mu-ar-head__side">
            <span class="mu-ar-asof"><span>As of</span> <strong translate="no">{{ now()->timezone(config('app.timezone'))->format('Y-m-d') }}</strong></span>
            <button type="button" class="mu-ar-print" data-mu-ar-print><x-icon name="file-text" :size="15" /> <span>Print the desk</span></button>
        </div>
    </header>

    <div class="mu-ar-desk" data-mu-ar-desk>
        {{-- Sheet 1: the register, with the managed split and one stroke per status. --}}
        <article class="mu-ar-sheet mu-ar-sheet--register" style="--i: 0; --r: -1.6deg">
            <span class="mu-ar-tape" aria-hidden="true"></span>
            <h3>Assets in the register</h3>
            <p class="mu-ar-big"><strong translate="no">{{ $muTotal }}</strong> <span>Assets</span></p>
            <div class="mu-ar-split" aria-hidden="true">
                <svg viewBox="0 0 100 6" preserveAspectRatio="none">
                    <line class="mu-ar-split__base" x1="2" y1="3" x2="98" y2="3" />
                    @if ($muTotal > 0 && $muManaged > 0)
                        <line class="mu-ar-split__on" x1="2" y1="3" x2="{{ round(2 + 96 * $muManaged / $muTotal, 2) }}" y2="3" pathLength="1" />
                    @endif
                </svg>
            </div>
            <p class="mu-ar-split__text"><strong translate="no">{{ $muManaged }}</strong> <span>managed</span> <i aria-hidden="true">/</i> <strong translate="no">{{ $muUnmanaged }}</strong> <span>unmanaged</span></p>
            <ul class="mu-ar-skyline">
                @foreach (\App\Models\Assets\Asset::STATUSES as $muSk => $muSl)
                    @php
                        $muSn = (int) ($muStatus[$muSk] ?? 0);
                        $muTop = $muSn > 0 ? round(60 - max(4, 56 * $muSn / $muStatusMax), 2) : 60;
                    @endphp
                    <li style="--k: {{ $loop->index }}" data-zero="{{ $muSn === 0 ? 1 : 0 }}">
                        <svg viewBox="0 0 14 64" aria-hidden="true"><line x1="7" y1="60" x2="7" y2="{{ $muTop }}" pathLength="1" /></svg>
                        <strong translate="no">{{ $muSn }}</strong>
                        <span>{{ $muSl }}</span>
                    </li>
                @endforeach
            </ul>
            <a class="mu-ar-go" href="{{ route('admin.assets.register') }}"><span>Open register</span> <x-icon name="arrow-right" :size="14" /></a>
        </article>

        {{-- Sheet 2: kinds as ruled lines, a pen stroke drawn along each line. --}}
        <article class="mu-ar-sheet mu-ar-sheet--kind" style="--i: 1; --r: 1.2deg">
            <span class="mu-ar-tape" aria-hidden="true"></span>
            <h3>By kind</h3>
            @if ($muKinds->isNotEmpty())
                <ul class="mu-ar-ruled">
                    @foreach ($muKinds as $muKk => $muKn)
                        <li style="--k: {{ $loop->index }}">
                            <span class="mu-ar-ruled__name">{{ \App\Models\Assets\Asset::KINDS[$muKk] ?? $muKk }}</span>
                            <svg viewBox="0 0 100 6" preserveAspectRatio="none" aria-hidden="true"><line x1="2" y1="3" x2="{{ round(2 + 96 * $muKn / $muKindMax, 2) }}" y2="3" pathLength="1" /></svg>
                            <strong translate="no">{{ $muKn }}</strong>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="mu-ar-none">No assets yet</p>
            @endif
        </article>

        {{-- Sheet 3: warranty ring. --}}
        <article class="mu-ar-sheet mu-ar-sheet--warranty" style="--i: 2; --r: -.9deg">
            <span class="mu-ar-tape" aria-hidden="true"></span>
            <h3>Warranty (in service)</h3>
            <div class="mu-ar-ring">
                <svg viewBox="0 0 100 100" aria-hidden="true">
                    <circle class="mu-ar-ring__track" cx="50" cy="50" r="36" />
                    @foreach ($muArcs as $muAk => $muArc)
                        <circle class="mu-ar-ring__arc" data-k="{{ $muAk }}" cx="50" cy="50" r="36" pathLength="100" stroke-dasharray="{{ $muArc['len'] }} {{ $muArc['rest'] }}" stroke-dashoffset="{{ $muArc['off'] }}" />
                    @endforeach
                    @if ($muWTotal > 0)
                        <g class="mu-ar-ring__orbit"><circle cx="50" cy="12" r="2.6" /></g>
                    @endif
                </svg>
                <p class="mu-ar-ring__mid"><strong translate="no">{{ $muValidPct }}%</strong> <span>under warranty</span></p>
            </div>
            <ul class="mu-ar-legend">
                <li data-k="valid"><i aria-hidden="true"></i> <strong translate="no">{{ $muW['valid'] }}</strong> <span>Valid</span></li>
                <li data-k="expired"><i aria-hidden="true"></i> <strong translate="no">{{ $muW['expired'] }}</strong> <span>Expired</span></li>
                <li data-k="unknown"><i aria-hidden="true"></i> <strong translate="no">{{ $muW['unknown'] }}</strong> <span>No end date recorded</span></li>
            </ul>
        </article>

        {{-- Sheet 4: age as a hand-drawn line over the years in service. --}}
        <article class="mu-ar-sheet mu-ar-sheet--age" style="--i: 3; --r: .8deg">
            <span class="mu-ar-tape" aria-hidden="true"></span>
            <h3>By age (in service)</h3>
            @if ($muAgeN > 0)
                <div class="mu-ar-age" style="--n: {{ $muAgeN }}">
                    <svg viewBox="0 0 100 60" preserveAspectRatio="none" aria-hidden="true">
                        <g class="mu-ar-age__grid"><line x1="0" y1="58" x2="100" y2="58" /><line x1="0" y1="34" x2="100" y2="34" /><line x1="0" y1="10" x2="100" y2="10" /></g>
                        @if ($muAgeN > 1)<path class="mu-ar-age__area" d="{{ $muArea }}" />@endif
                        @if ($muAgeN > 1)<path class="mu-ar-age__line" d="{{ $muLine }}" pathLength="1" />@endif
                    </svg>
                    <ol class="mu-ar-age__cols">
                        @foreach ($muAge as $muAl => $muAn)
                            <li style="--k: {{ $loop->index }}; --y: {{ $muPts[$loop->index][1] }}">
                                <b aria-hidden="true"></b>
                                <strong translate="no">{{ $muAn }}</strong>
                                @if (preg_match('/^(\d+-\d+) years$/', (string) $muAl, $muM))
                                    <span translate="no">{{ $muM[1] }}</span> <em>years</em>
                                @else
                                    <span>Unknown date</span>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </div>
            @else
                <p class="mu-ar-none">No assets in service.</p>
            @endif
        </article>

        {{-- Sheet 5: license compliance as four rubber stamps. --}}
        <article class="mu-ar-sheet mu-ar-sheet--licence" style="--i: 4; --r: -1.1deg">
            <span class="mu-ar-tape" aria-hidden="true"></span>
            <h3>Software license compliance</h3>
            <ul class="mu-ar-stamps">
                @foreach ($muLic as $muLs => $muLl)
                    <li class="mu-ar-stamp" data-k="{{ $muLs }}" style="--k: {{ $loop->index }}; --t: {{ [-5, 4, -3, 6][$loop->index] }}deg">
                        <i aria-hidden="true"></i>
                        <strong translate="no">{{ (int) ($licenceStatus[$muLs] ?? 0) }}</strong>
                        <span>{{ $muLl }}</span>
                    </li>
                @endforeach
            </ul>
            @if ($muLicTotal === 0)
                <p class="mu-ar-none">No licenses recorded yet.</p>
            @endif
            <a class="mu-ar-go" href="{{ route('admin.assets.licences') }}"><span>Open licenses</span> <x-icon name="arrow-right" :size="14" /></a>
        </article>
    </div>
</section>

<script>
    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-mu-ar-print]');
        if (b) { window.print(); }
    });
</script>

<style>
    {{-- The report sheets replace the classic number cards and the three report blocks. --}}
    html[data-ui="modern"] [data-reports-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-areports {
        --mu-ok: 129, 240, 190; --mu-bad: 252, 165, 165; --mu-warn: 251, 191, 36;
        display: grid !important; gap: 22px; margin-bottom: 20px; padding: 22px; border-radius: 20px; color: #f1f3f6;
        border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .38);
        background: var(--mu-panel-fill); -webkit-backdrop-filter: blur(22px) saturate(1.2); backdrop-filter: blur(22px) saturate(1.2);
        box-shadow: 0 24px 60px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .18);
        animation: mu-ar-in .55s cubic-bezier(.2, .8, .2, 1) backwards;
    }
    @keyframes mu-ar-in { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-desk-areports h2, html[data-ui="modern"] .mu-desk-areports h3 { margin: 0; color: #f8fafc; }
    html[data-ui="modern"] .mu-desk-areports a:is(:link, :visited) { color: inherit !important; text-decoration: none; }
    html[data-ui="modern"] .mu-desk-areports ul, html[data-ui="modern"] .mu-desk-areports ol { list-style: none; margin: 0; padding: 0; }

    {{-- Masthead --}}
    html[data-ui="modern"] .mu-ar-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; flex-wrap: wrap; padding-bottom: 14px; border-bottom: 3px double rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-ar-kicker { display: block; font-size: 11.5px; letter-spacing: .22em; text-transform: uppercase; color: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .mu-ar-head h2 { font: 600 clamp(1.7rem, 3.2vw, 2.5rem)/1.1 Georgia, "Times New Roman", serif; letter-spacing: -.01em; margin-top: 4px; }
    html[data-ui="modern"] .mu-ar-head p { margin: 6px 0 0; font-size: 13.5px; color: rgba(255, 255, 255, .7); max-width: 56ch; }
    html[data-ui="modern"] .mu-ar-head__side { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-ar-asof { font-size: 13px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .mu-ar-asof strong { color: #fff; font-variant-numeric: tabular-nums; margin-left: 4px; }
    html[data-ui="modern"] .mu-ar-print { display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 99px; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; color: #fff; background: rgba(255, 255, 255, .12); border: 1px solid rgba(255, 255, 255, .3); border-top-color: rgba(255, 255, 255, .55); transition: transform .18s, background .18s; }
    html[data-ui="modern"] .mu-ar-print:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .22); }

    {{-- The desk: sheets overlap a little, each tilted its own way, and straighten when lifted. --}}
    html[data-ui="modern"] .mu-ar-desk { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 26px 22px; padding: 6px 4px 10px; align-items: start; }
    html[data-ui="modern"] .mu-ar-sheet {
        position: relative; display: grid; gap: 12px; align-content: start; padding: 24px 20px 18px; border-radius: 3px; color: rgba(255, 255, 255, .92);
        border: 1px solid rgba(255, 255, 255, .26); border-top-color: rgba(255, 255, 255, .5); background: rgba(255, 255, 255, .075);
        background-image: repeating-linear-gradient(to bottom, transparent 0 27px, rgba(255, 255, 255, .06) 27px 28px);
        -webkit-backdrop-filter: blur(14px); backdrop-filter: blur(14px); overflow: hidden;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .16), 0 14px 30px rgba(0, 0, 0, .26), 0 2px 0 rgba(255, 255, 255, .05);
        transform: rotate(var(--r, 0deg)); transform-origin: 50% 0;
        animation: mu-ar-deal .8s cubic-bezier(.2, .85, .25, 1) backwards; animation-delay: calc(.15s + var(--i, 0) * 120ms);
        transition: transform .3s cubic-bezier(.2, .8, .2, 1), box-shadow .3s, background-color .3s, border-color .3s;
    }
    @keyframes mu-ar-deal { from { opacity: 0; transform: translate(-46px, 38px) rotate(calc(var(--r, 0deg) - 7deg)) scale(.94); } 60% { opacity: 1; } }
    html[data-ui="modern"] .mu-ar-sheet:hover, html[data-ui="modern"] .mu-ar-sheet:focus-within {
        transform: translateY(-8px) rotate(0deg) scale(1.012); z-index: 3; background-color: rgba(255, 255, 255, .13); border-color: rgba(255, 255, 255, .5);
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, .24), 0 26px 46px rgba(0, 0, 0, .38);
    }
    html[data-ui="modern"] .mu-ar-sheet::after { content: ""; position: absolute; inset: 0; pointer-events: none; background: linear-gradient(105deg, transparent 38%, rgba(255, 255, 255, .13) 50%, transparent 62%); transform: translateX(-120%); animation: mu-ar-glint 9s ease-in-out infinite; animation-delay: calc(2.4s + var(--i, 0) * 1.7s); }
    @keyframes mu-ar-glint { 0%, 70% { transform: translateX(-120%); } 100% { transform: translateX(120%); } }
    html[data-ui="modern"] .mu-ar-tape { position: absolute; top: -2px; left: 50%; width: 74px; height: 17px; margin-left: -37px; transform: rotate(-2deg); background: rgba(255, 255, 255, .2); border: 1px solid rgba(255, 255, 255, .26); border-top: 0; border-radius: 0 0 4px 4px; }
    html[data-ui="modern"] .mu-ar-sheet h3 { font: 600 .78rem/1.2 system-ui, sans-serif; letter-spacing: .16em; text-transform: uppercase; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-ar-sheet--register { grid-column: 1 / span 5; }
    html[data-ui="modern"] .mu-ar-sheet--kind { grid-column: 6 / span 4; margin-top: 18px; }
    html[data-ui="modern"] .mu-ar-sheet--warranty { grid-column: 10 / span 3; margin-top: 6px; }
    html[data-ui="modern"] .mu-ar-sheet--age { grid-column: 1 / span 7; }
    html[data-ui="modern"] .mu-ar-sheet--licence { grid-column: 8 / span 5; margin-top: -4px; }
    html[data-ui="modern"] .mu-ar-none { margin: 0; font-size: 14px; color: rgba(255, 255, 255, .6); font-style: italic; }
    html[data-ui="modern"] .mu-ar-go { justify-self: start; display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: #fff !important; padding-bottom: 2px; border-bottom: 1px solid rgba(255, 255, 255, .45); transition: gap .2s, border-color .2s; }
    html[data-ui="modern"] .mu-ar-go:hover { gap: 10px; border-color: #fff; }

    {{-- Register sheet --}}
    html[data-ui="modern"] .mu-ar-big { margin: 0; display: flex; align-items: baseline; gap: 12px; }
    html[data-ui="modern"] .mu-ar-big strong { font: 600 clamp(3.4rem, 6vw, 5.2rem)/1 Georgia, "Times New Roman", serif; color: #fff; letter-spacing: -.03em; font-variant-numeric: lining-nums; }
    html[data-ui="modern"] .mu-ar-big span { font-size: 15px; color: rgba(255, 255, 255, .72); }
    html[data-ui="modern"] .mu-ar-split svg { display: block; width: 100%; height: 12px; overflow: visible; }
    html[data-ui="modern"] .mu-ar-split line { fill: none; stroke-linecap: round; vector-effect: non-scaling-stroke; }
    html[data-ui="modern"] .mu-ar-split__base { stroke: rgba(255, 255, 255, .25); stroke-width: 3; stroke-dasharray: 1 7; }
    html[data-ui="modern"] .mu-ar-split__on { stroke: #fff; stroke-width: 4; animation: mu-ar-draw 1.4s cubic-bezier(.4, 0, .2, 1) backwards .6s; }
    @keyframes mu-ar-draw { from { stroke-dasharray: 0 1; } }
    html[data-ui="modern"] .mu-ar-split__text { margin: 0; font-size: 13.5px; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .mu-ar-split__text strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-ar-split__text i { font-style: normal; opacity: .45; margin: 0 4px; }
    html[data-ui="modern"] .mu-ar-skyline { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 6px; align-items: end; padding-top: 4px; }
    html[data-ui="modern"] .mu-ar-skyline li { display: grid; justify-items: center; gap: 2px; text-align: center; min-width: 0; }
    html[data-ui="modern"] .mu-ar-skyline svg { width: 100%; max-width: 30px; height: 64px; overflow: visible; }
    html[data-ui="modern"] .mu-ar-skyline line { stroke: #fff; stroke-width: 8; stroke-linecap: round; animation: mu-ar-rise 1s cubic-bezier(.3, .8, .3, 1) backwards; animation-delay: calc(.7s + var(--k, 0) * 90ms); }
    html[data-ui="modern"] .mu-ar-skyline li[data-zero="1"] line { stroke-opacity: .28; }
    @keyframes mu-ar-rise { from { stroke-dasharray: 0 1; } }
    html[data-ui="modern"] .mu-ar-skyline strong { font: 600 1.15rem/1 Georgia, "Times New Roman", serif; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-ar-skyline span { font-size: 11.5px; color: rgba(255, 255, 255, .68); line-height: 1.2; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ar-skyline li:hover line { stroke-width: 11; transition: stroke-width .2s; }

    {{-- Kind sheet --}}
    html[data-ui="modern"] .mu-ar-ruled { display: grid; gap: 4px; }
    html[data-ui="modern"] .mu-ar-ruled li { display: grid; grid-template-columns: minmax(84px, 38%) minmax(0, 1fr) auto; align-items: center; gap: 10px; padding: 5px 0; border-bottom: 1px dashed rgba(255, 255, 255, .14); transition: opacity .2s; }
    html[data-ui="modern"] .mu-ar-ruled:hover li { opacity: .5; }
    html[data-ui="modern"] .mu-ar-ruled li:hover { opacity: 1; }
    html[data-ui="modern"] .mu-ar-ruled__name { font-size: 13.5px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-ar-ruled svg { display: block; width: 100%; height: 10px; overflow: visible; }
    html[data-ui="modern"] .mu-ar-ruled line { stroke: #fff; stroke-width: 4; stroke-linecap: round; vector-effect: non-scaling-stroke; animation: mu-ar-draw 1.1s cubic-bezier(.4, 0, .2, 1) backwards; animation-delay: calc(.6s + var(--k, 0) * 100ms); }
    html[data-ui="modern"] .mu-ar-ruled strong { font: 600 1.1rem/1 Georgia, "Times New Roman", serif; color: #fff; font-variant-numeric: tabular-nums; min-width: 2ch; text-align: right; }

    {{-- Warranty sheet --}}
    html[data-ui="modern"] .mu-ar-ring { position: relative; width: min(100%, 190px); justify-self: center; aspect-ratio: 1; }
    html[data-ui="modern"] .mu-ar-ring svg { width: 100%; height: 100%; overflow: visible; }
    html[data-ui="modern"] .mu-ar-ring circle { fill: none; }
    html[data-ui="modern"] .mu-ar-ring__track { stroke: rgba(255, 255, 255, .14); stroke-width: 1.5; stroke-dasharray: 1 2.6; }
    html[data-ui="modern"] .mu-ar-ring__arc { stroke: #fff; stroke-width: 7; stroke-linecap: butt; transform: rotate(-90deg); transform-origin: 50% 50%; animation: mu-ar-arc 1.5s cubic-bezier(.4, 0, .2, 1) backwards .7s; }
    @keyframes mu-ar-arc { from { stroke-dasharray: 0 100; } }
    html[data-ui="modern"] .mu-ar-ring__arc[data-k="expired"] { stroke-opacity: .55; animation-delay: 1s; }
    html[data-ui="modern"] .mu-ar-ring__arc[data-k="unknown"] { stroke-opacity: .26; animation-delay: 1.3s; }
    html[data-ui="modern"] .mu-ar-ring__orbit { transform-origin: 50px 50px; animation: mu-ar-spin 14s linear infinite; }
    html[data-ui="modern"] .mu-ar-ring__orbit circle { fill: #fff; filter: drop-shadow(0 0 3px rgba(255, 255, 255, .8)); }
    @keyframes mu-ar-spin { to { transform: rotate(360deg); } }
    html[data-ui="modern"] .mu-ar-ring__mid { position: absolute; inset: 0; margin: 0; display: grid; place-content: center; text-align: center; gap: 2px; }
    html[data-ui="modern"] .mu-ar-ring__mid strong { font: 600 2rem/1 Georgia, "Times New Roman", serif; color: #fff; }
    html[data-ui="modern"] .mu-ar-ring__mid span { font-size: 11.5px; color: rgba(255, 255, 255, .7); max-width: 11ch; line-height: 1.2; }
    html[data-ui="modern"] .mu-ar-legend { display: grid; gap: 6px; }
    html[data-ui="modern"] .mu-ar-legend li { display: flex; align-items: center; gap: 8px; font-size: 13px; color: rgba(255, 255, 255, .8); }
    html[data-ui="modern"] .mu-ar-legend i { width: 8px; height: 8px; border-radius: 50%; flex: none; background: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-ar-legend li[data-k="valid"] i { background: rgb(var(--mu-ok)); box-shadow: 0 0 6px rgba(var(--mu-ok), .7); }
    html[data-ui="modern"] .mu-ar-legend li[data-k="expired"] i { background: rgb(var(--mu-bad)); }
    html[data-ui="modern"] .mu-ar-legend strong { color: #fff; font-variant-numeric: tabular-nums; min-width: 2ch; }

    {{-- Age sheet --}}
    html[data-ui="modern"] .mu-ar-age { position: relative; overflow-x: auto; padding-bottom: 2px; }
    html[data-ui="modern"] .mu-ar-age > svg { display: block; width: 100%; min-width: calc(var(--n) * 64px); height: 116px; }
    html[data-ui="modern"] .mu-ar-age__grid line { stroke: rgba(255, 255, 255, .12); stroke-width: 1; stroke-dasharray: 2 3; vector-effect: non-scaling-stroke; }
    html[data-ui="modern"] .mu-ar-age__area { fill: rgba(255, 255, 255, .09); animation: mu-ar-fade 1s ease backwards 1.6s; }
    @keyframes mu-ar-fade { from { opacity: 0; } }
    html[data-ui="modern"] .mu-ar-age__line { fill: none; stroke: #fff; stroke-width: 2.5; stroke-linecap: round; stroke-linejoin: round; vector-effect: non-scaling-stroke; animation: mu-ar-draw 1.6s cubic-bezier(.4, 0, .2, 1) backwards .7s; }
    html[data-ui="modern"] .mu-ar-age__cols { display: grid; grid-template-columns: repeat(var(--n), minmax(64px, 1fr)); margin-top: -150px; min-width: calc(var(--n) * 64px); height: 116px; }
    html[data-ui="modern"] .mu-ar-age__cols li { position: relative; display: grid; justify-items: center; align-content: end; gap: 1px; padding-bottom: 0; text-align: center; font-size: 12px; color: rgba(255, 255, 255, .72); cursor: default; }
    html[data-ui="modern"] .mu-ar-age__cols b { position: absolute; left: 50%; top: calc(var(--y) / 60 * 100%); width: 12px; height: 12px; margin: -6px 0 0 -6px; border-radius: 50%; background: #fff; box-shadow: 0 0 0 4px rgba(255, 255, 255, .18); animation: mu-ar-pop .5s cubic-bezier(.3, 1.6, .5, 1) backwards; animation-delay: calc(1s + var(--k, 0) * 140ms); transition: transform .2s; }
    @keyframes mu-ar-pop { from { transform: scale(0); } }
    html[data-ui="modern"] .mu-ar-age__cols li::before { content: ""; position: absolute; left: 50%; top: calc(var(--y) / 60 * 100%); height: calc((48 - var(--y)) / 60 * 100%); width: 0; margin-left: -1px; border-left: 2px solid rgba(255, 255, 255, .4); transform-origin: top; animation: mu-ar-stem .7s ease backwards; animation-delay: calc(1s + var(--k, 0) * 140ms); }
    @keyframes mu-ar-stem { from { transform: scaleY(0); } }
    html[data-ui="modern"] .mu-ar-age__cols li:hover b { transform: scale(1.5); }
    html[data-ui="modern"] .mu-ar-age__cols strong { position: absolute; left: 50%; top: calc(var(--y) / 60 * 100%); transform: translate(-50%, -26px); font: 600 1rem/1 Georgia, "Times New Roman", serif; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-ar-age__cols em { font-style: normal; font-size: 11px; opacity: .8; }
    html[data-ui="modern"] .mu-ar-age__cols li > span, html[data-ui="modern"] .mu-ar-age__cols li > em { position: relative; }

    {{-- License stamps --}}
    html[data-ui="modern"] .mu-ar-stamps { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; padding: 6px 0 4px; }
    html[data-ui="modern"] .mu-ar-stamp { position: relative; display: grid; justify-items: center; align-content: center; gap: 3px; min-width: 0; padding: 14px 6px 12px; border-radius: 8px; text-align: center; border: 2px solid rgba(255, 255, 255, .7); outline: 1px solid rgba(255, 255, 255, .35); outline-offset: 3px; transform: rotate(var(--t)); animation: mu-ar-stamp .55s cubic-bezier(.2, 1.4, .4, 1) backwards; animation-delay: calc(.9s + var(--k, 0) * 160ms); transition: transform .2s; cursor: default; }
    @keyframes mu-ar-stamp { from { opacity: 0; transform: rotate(calc(var(--t) * 3)) scale(2.1); } 55% { opacity: 1; } }
    html[data-ui="modern"] .mu-ar-stamp:hover { transform: rotate(0deg) scale(1.08); }
    html[data-ui="modern"] .mu-ar-stamp strong { font: 600 1.9rem/1 Georgia, "Times New Roman", serif; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-ar-stamp span { font-size: 11px; letter-spacing: .1em; text-transform: uppercase; color: rgba(255, 255, 255, .85); }
    html[data-ui="modern"] .mu-ar-stamp i { position: absolute; top: 6px; right: 6px; width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-ar-stamp[data-k="compliant"] i { background: rgb(var(--mu-ok)); box-shadow: 0 0 6px rgba(var(--mu-ok), .7); }
    html[data-ui="modern"] .mu-ar-stamp[data-k="over"] i, html[data-ui="modern"] .mu-ar-stamp[data-k="expired"] i { background: rgb(var(--mu-bad)); }
    html[data-ui="modern"] .mu-ar-stamp[data-k="expiring"] i { background: rgb(var(--mu-warn)); }

    @media (max-width: 1100px) {
        html[data-ui="modern"] .mu-ar-sheet--register, html[data-ui="modern"] .mu-ar-sheet--age { grid-column: 1 / span 7; }
        html[data-ui="modern"] .mu-ar-sheet--kind { grid-column: 8 / span 5; margin-top: 0; }
        html[data-ui="modern"] .mu-ar-sheet--warranty { grid-column: 1 / span 5; margin-top: 0; }
        html[data-ui="modern"] .mu-ar-sheet--licence { grid-column: 6 / span 7; margin-top: 0; }
        html[data-ui="modern"] .mu-ar-sheet--age { grid-column: 1 / -1; }
    }
    @media (max-width: 800px) {
        html[data-ui="modern"] .mu-ar-desk { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-ar-sheet { grid-column: 1 / -1 !important; margin-top: 0 !important; }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-only.mu-desk-areports { padding: 12px; }
        html[data-ui="modern"] .mu-ar-sheet { transform: none; padding: 22px 14px 16px; }
        html[data-ui="modern"] .mu-ar-stamps { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        html[data-ui="modern"] .mu-ar-skyline span { font-size: 10.5px; }
    }
    @media print {
        html[data-ui="modern"] .mu-ar-print { display: none; }
        html[data-ui="modern"] .mu-ar-sheet { transform: none; animation: none; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-areports, html[data-ui="modern"] .mu-desk-areports * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-ar-sheet::after { display: none; }
        html[data-ui="modern"] .mu-ar-sheet:hover, html[data-ui="modern"] .mu-ar-sheet:focus-within { transform: rotate(0deg); }
    }
</style>

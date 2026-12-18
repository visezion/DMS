{{--
    Modern view, Software usage > All programs ("the leaderboard"): the programs that ran on your PCs as a podium list, most hours first, each
    with a bar for its hours and the PCs that used it, and a Track button for the ones you pay for. Included by
    admin/software-usage/all.blade.php; reads $programs, $tracked, $coverage, $days, $q and $can from that view, nothing extra. Same search
    form (q, days), same Track routes; the classic table stays in the page (data-suall-classic) and is hidden here.
--}}
@php
    $saMax = max(1, (int) collect($programs)->max('minutes'));
    $saPcMax = max(1, (int) collect($programs)->max('pcs'));
@endphp
<section class="mu-only mu-ak mu-sua" data-mu-desk="software-usage-all" aria-label="All programs">
    <header class="mu-sua-head mu-lg" style="--i: 0">
        <div class="mu-sua-head__t">
            <p class="mu-ak-eyebrow">Software usage</p>
            <h2 class="mu-ak-title">Top programs by hours</h2>
            <p class="mu-ak-sub">Every program that ran on a PC that reports usage, most hours first, with the number of PCs that used it. Programs inside the Windows folder and the DMS agent itself are left out.</p>
            <nav class="mu-ak-seg" aria-label="Period">
                @foreach (\App\Services\SoftwareUsage\SoftwareUsageReport::PERIODS as $p)<a href="{{ route('admin.software-usage.all', ['q' => $q, 'days' => $p]) }}" data-mu-period-link="{{ $p }}" @if ($p === (int) $days) aria-current="true" @endif><span>Last</span> <span>{{ $p }}</span> <span>days</span></a>@endforeach
            </nav>
        </div>
        <form method="get" action="{{ route('admin.software-usage.all') }}" class="mu-sua-search" data-mu-search>
            <input type="hidden" name="days" value="{{ $days }}">
            <label><x-icon name="search" :size="16" /><input type="search" name="q" value="{{ $q }}" maxlength="100" placeholder="Search" aria-label="Search"></label>
            <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Search</button>
        </form>
    </header>

    @if ($coverage['reporting'] === 0)
        <div class="mu-ak-empty mu-lg" style="--i: 1" data-mu-no-usage>
            <x-icon name="activity" :size="34" />
            <strong>No PC has reported program usage in this period.</strong>
            <p>PCs report once their agent is version 1.14.0 or newer. The first reports arrive within an hour of the update.</p>
        </div>
    @elseif ($programs === [])
        <div class="mu-ak-empty mu-lg" style="--i: 1" data-mu-no-match><x-icon name="search" :size="34" /><strong>No program matches your search.</strong></div>
    @else
        <ol class="mu-sua-board" data-mu-all-programs>
            @foreach ($programs as $row)
                <li class="mu-sua-row mu-lg" style="--i: {{ min($loop->index, 16) + 1 }}; --k: {{ min($loop->index, 16) }}" data-exe="{{ $row->exe_key }}">
                    <span class="mu-sua-rank" aria-hidden="true">{{ $loop->iteration }}</span>
                    <div class="mu-sua-id">
                        <b translate="no">{{ $row->exe }}</b>
                        <small translate="no">{{ $row->product }}@if ($row->product && $row->publisher) / @endif{{ $row->publisher }}</small>
                        <span class="mu-sua-bar" aria-hidden="true"><i style="--w: {{ round(100 * (int) $row->minutes / $saMax) }}%"></i></span>
                    </div>
                    <div class="mu-sua-num"><b translate="no">{{ number_format(((int) $row->minutes) / 60, 1) }}</b> <small>Hours</small></div>
                    <div class="mu-sua-num"><b translate="no">{{ (int) $row->pcs }}</b> <small>PCs</small></div>
                    <div class="mu-sua-num"><b translate="no">{{ (int) $row->launches }}</b> <small>Launches</small></div>
                    <div class="mu-sua-act">
                        @if (isset($tracked[$row->exe_key]))
                            <span class="mu-ak-pill"><x-icon name="circle-check" :size="14" /> <span>Tracked as</span> <b translate="no">{{ implode(', ', $tracked[$row->exe_key]) }}</b></span>
                        @elseif ($can['manage'])
                            <a class="mu-ak-btn mu-ak-btn--sm" href="{{ route('admin.software-usage.create', ['exe' => $row->exe, 'name' => (string) ($row->product ?: pathinfo((string) $row->exe, PATHINFO_FILENAME))]) }}"><x-icon name="plus" :size="13" /> <span>Track as a licensed program</span></a>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
        <p class="mu-sua-foot">Showing at most 200 programs.</p>
    @endif
</section>

<style>
    html[data-ui="modern"] [data-suall-classic] { display: none !important; }
    html[data-ui="modern"] .mu-sua-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-end; gap: 18px; padding: 24px 28px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mu-sua-head__t { display: grid; gap: 8px; justify-items: start; max-width: 720px; }
    html[data-ui="modern"] .mu-sua-search { display: flex; gap: 8px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-sua-search label { display: flex; align-items: center; gap: 8px; padding: 0 14px; min-height: 38px; border-radius: 99px; background: rgba(0, 0, 0, .3); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-sua-search input[type="search"] { background: none; border: 0; outline: none; color: var(--lg-text); font: 500 14px var(--lg-font); width: 200px; max-width: 100%; }
    html[data-ui="modern"] .mu-sua-board { display: grid; gap: 10px; }
    html[data-ui="modern"] .mu-sua-row { display: grid; grid-template-columns: 44px minmax(0, 3fr) repeat(3, 76px) minmax(150px, 1.3fr); gap: 14px; align-items: center; padding: 12px 18px; border-radius: var(--lg-r-lg); animation: mu-ak-rise .55s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 45ms); transition: transform .4s var(--lg-spring); }
    html[data-ui="modern"] .mu-sua-row:hover { transform: translateX(4px); }
    html[data-ui="modern"] .mu-sua-rank { display: grid; place-items: center; width: 36px; height: 36px; border-radius: 50%; font-weight: 700; font-size: 14px; background: var(--lg-control); }
    html[data-ui="modern"] .mu-sua-row:nth-child(-n+3) .mu-sua-rank { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-sua-id { display: grid; gap: 4px; min-width: 0; }
    html[data-ui="modern"] .mu-sua-id b { font-size: 16px; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-sua-id small { font-size: 12px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-sua-bar { height: 5px; border-radius: 99px; background: rgba(255, 255, 255, .1); overflow: hidden; margin-top: 2px; }
    html[data-ui="modern"] .mu-sua-bar i { display: block; height: 100%; width: var(--w); min-width: 3px; background: #e4e4e7; border-radius: inherit; transform-origin: 0 50%; animation: mu-ak-fill .9s var(--lg-spring) backwards; animation-delay: calc(.3s + var(--k, 0) * 35ms); }
    html[data-ui="modern"] .mu-sua-num { display: grid; text-align: right; }
    html[data-ui="modern"] .mu-sua-num b { font-size: 17px; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-sua-num small { font-size: 10.5px; text-transform: uppercase; letter-spacing: .05em; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-sua-act { display: flex; justify-content: flex-end; }
    html[data-ui="modern"] .mu-sua-foot { font-size: 12px; color: var(--lg-text-3); padding: 0 6px; }
    @media (max-width: 900px) {
        html[data-ui="modern"] .mu-sua-row { grid-template-columns: 40px minmax(0, 1fr) repeat(3, auto); }
        html[data-ui="modern"] .mu-sua-act { grid-column: 1 / -1; justify-content: flex-start; }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .mu-sua-head { padding: 18px; } html[data-ui="modern"] .mu-sua-row { padding: 12px; gap: 10px; }
        html[data-ui="modern"] .mu-sua-row { grid-template-columns: 34px minmax(0, 1fr) auto; } html[data-ui="modern"] .mu-sua-num:nth-of-type(n+3) { display: none; }
        html[data-ui="modern"] .mu-ak-seg { max-width: 100%; overflow-x: auto; flex-wrap: nowrap; }
    }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-sua * { animation: none !important; } html[data-ui="modern"] .mu-sua-row { animation: none; } }
</style>

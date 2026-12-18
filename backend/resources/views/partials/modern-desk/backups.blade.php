{{--
    Modern view, Backups and recovery: the "Time machine". Included by admin/backups/index.blade.php, which passes its real data:
    $runs (newest first), $last (last successful run), $cfg (schedule and retention), $stale, $keyId and $fmtBytes. The newest backups are
    snapshot cards receding in depth over a glowing timeline; every card links to its row in the classic table below, where verify, restore
    drill and download keep their password or secret fields. The dial shows the schedule and the retention. No secrets are shown.
    Shown only in the modern view (.mu-only); it hides the classic stat row, which it repeats.
--}}
@php
    $muSnaps = $runs->take(6)->values();
    $muTimes = $muSnaps->map(fn ($r) => ($r->finished_at ?? $r->created_at)?->getTimestamp() ?? 0);
    $muMin = $muTimes->min();
    $muMax = $muTimes->max();
    $muSpan = max(1, ($muMax ?? 0) - ($muMin ?? 0));
    $muTone = function ($r) {
        if ($r->status === 'failed' || $r->verify_status === 'failed' || $r->drill_status === 'failed') {
            return 'bad';
        }

        return $r->status === 'success' ? 'ok' : 'run';
    };
    $muStateText = fn ($r) => $r->status === 'success' ? 'Success' : ($r->status === 'failed' ? 'Failed' : 'Running');

    $muHasKey = ($cfg['recipient'] ?? '') !== '';
    $muOn = (bool) ($cfg['enabled'] ?? false);
    $muFreq = (string) ($cfg['frequency'] ?? 'daily');
    $muTime = preg_match('/^(\d\d):(\d\d)$/', (string) ($cfg['time'] ?? ''), $tm) ? [(int) $tm[1], (int) $tm[2]] : [2, 30];
    $muAngle = round(($muTime[0] * 60 + $muTime[1]) / 1440 * 360, 1);
    $muFreqText = ['hourly' => 'Every hour', 'daily' => 'Every day', 'weekly' => 'Every week'][$muFreq] ?? 'Every day';
    $muDays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    $muCopies = count((array) ($cfg['destinations'] ?? []));
    $muTick = function ($i, $r1, $r2) { $a = deg2rad($i * 15 - 90); return [round(100 + cos($a) * $r1, 1), round(100 + sin($a) * $r1, 1), round(100 + cos($a) * $r2, 1), round(100 + sin($a) * $r2, 1)]; };
    $muLastTone = ! $last ? 'idle' : ($stale ? 'warn' : 'ok');
@endphp

<section class="mu-only mu-desk-bk" data-mu-desk="backups" aria-label="{{ \App\Support\Admin\UiText::t('Backup time machine') }}">
    <div class="mu-bk-stage-box">
        <div class="mu-bk-head">
            <p class="mu-bk-eyebrow">Time machine</p>
            <p class="mu-bk-last" data-tone="{{ $muLastTone }}"><i aria-hidden="true"></i><span>Last successful backup</span> <strong>{{ $last?->finished_at?->diffForHumans() ?? 'never' }}</strong></p>
        </div>

        <div class="mu-bk-stage" data-count="{{ $muSnaps->count() }}">
            @forelse ($muSnaps as $r)
                @php $n = $loop->index; @endphp
                <a class="mu-bk-snap" href="#backup-run-{{ $r->id }}" data-tone="{{ $muTone($r) }}" style="--mu-n: {{ $n }}" data-snap-id="{{ $r->id }}">
                    <span class="mu-bk-snap__top"><i aria-hidden="true"></i><span>{{ $muStateText($r) }}</span><em translate="no">{{ ($r->finished_at ?? $r->created_at)?->diffForHumans() }}</em></span>
                    <strong class="mu-bk-snap__time" translate="no">{{ \App\Support\Protection\ProtectionFormat::dateTime($r->finished_at ?? $r->created_at) }}</strong>
                    <span class="mu-bk-snap__chips">
                        @if ($r->file_name)<b translate="no">{{ $fmtBytes($r->size_bytes) }}</b>@endif
                        @if ($r->encryption)<b translate="no">{{ $r->encryption }}</b>@endif
                        @if ($r->verify_status)<b data-ok="{{ $r->verify_status === 'ok' ? '1' : '0' }}"><span>{{ $r->verify_status === 'ok' ? 'Verified' : 'Verify failed' }}</span></b>@endif
                        @if ($r->drill_status)<b data-ok="{{ $r->drill_status === 'ok' ? '1' : '0' }}"><span>{{ $r->drill_status === 'ok' ? 'Drill passed' : 'Drill failed' }}</span></b>@endif
                        @if ($r->pruned)<b><span>Pruned</span></b>@endif
                    </span>
                    @if ($r->file_name)<span class="mu-bk-snap__file" translate="no">{{ $r->file_name }}</span>@endif
                </a>
            @empty
                @foreach ([2, 1, 0] as $n)
                    <div class="mu-bk-snap mu-bk-snap--ghost" style="--mu-n: {{ $n }}" aria-hidden="{{ $n === 0 ? 'false' : 'true' }}">
                        @if ($n === 0)
                            <span class="mu-bk-snap__top"><i aria-hidden="true"></i><span>No backups yet.</span></span>
                            <strong class="mu-bk-snap__time">@if ($muHasKey)Back up now or turn on the schedule.@else Set an encryption key first.@endif</strong>
                            <span class="mu-bk-snap__file">Backups are never written unencrypted.</span>
                        @endif
                    </div>
                @endforeach
            @endforelse
        </div>

        <div class="mu-bk-timeline" aria-hidden="{{ $muSnaps->count() ? 'false' : 'true' }}">
            <span class="mu-bk-timeline__line"></span>
            @foreach ($muSnaps as $r)
                <a class="mu-bk-dot" href="#backup-run-{{ $r->id }}" data-tone="{{ $muTone($r) }}" style="left: {{ $muSnaps->count() > 1 ? round(4 + ($muTimes[$loop->index] - $muMin) / $muSpan * 84, 1) : 88 }}%" title="{{ \App\Support\Protection\ProtectionFormat::dateTime($r->finished_at ?? $r->created_at) }}"><span class="sr-only">{{ \App\Support\Protection\ProtectionFormat::dateTime($r->finished_at ?? $r->created_at) }}</span></a>
            @endforeach
            <span class="mu-bk-now"><i aria-hidden="true"></i><span>Now</span></span>
        </div>
    </div>

    <aside class="mu-bk-side">
        <div class="mu-bk-dial" data-on="{{ $muOn ? '1' : '0' }}" data-freq="{{ $muFreq }}">
            <svg viewBox="-6 -6 212 212" role="img" aria-label="{{ \App\Support\Admin\UiText::t('Backup schedule') }}" focusable="false">
                <circle class="mu-bk-dial__face" cx="100" cy="100" r="92" />
                @for ($i = 0; $i < 24; $i++)
                    @php [$x1, $y1, $x2, $y2] = $muTick($i, $i % 6 === 0 ? 74 : 80, 88); @endphp
                    <line class="mu-bk-dial__tick{{ $muOn && ($muFreq === 'hourly' || ($i === (int) $muTime[0])) ? ' is-lit' : '' }}" x1="{{ $x1 }}" y1="{{ $y1 }}" x2="{{ $x2 }}" y2="{{ $y2 }}" />
                @endfor
                @foreach ([0, 6, 12, 18] as $h)
                    @php $a = deg2rad($h * 15 - 90); @endphp
                    <text class="mu-bk-dial__num" x="{{ round(100 + cos($a) * 60, 1) }}" y="{{ round(100 + sin($a) * 60 + 4, 1) }}" text-anchor="middle" translate="no">{{ sprintf('%02d', $h) }}</text>
                @endforeach
                <g class="mu-bk-dial__hand" style="--mu-a: {{ $muAngle }}deg"><line x1="100" y1="100" x2="100" y2="38" /><circle cx="100" cy="34" r="4.5" /></g>
                <circle class="mu-bk-dial__hub" cx="100" cy="100" r="5" />
            </svg>
            <div class="mu-bk-dial__mid">
                @if ($muOn)
                    <strong translate="no">{{ sprintf('%02d:%02d', $muTime[0], $muTime[1]) }}</strong>
                    <span>{{ $muFreqText }}</span>
                @else
                    <strong>Off</strong>
                    <span>Schedule</span>
                @endif
            </div>
        </div>

        @if ($muOn && $muFreq === 'weekly')
            <ul class="mu-bk-week" aria-label="{{ \App\Support\Admin\UiText::t('Weekday') }}">
                @foreach ($muDays as $i => $d)<li @class(['is-on' => (int) ($cfg['weekday'] ?? 0) === $i])>{{ $d }}</li>@endforeach
            </ul>
        @endif

        <ul class="mu-bk-facts">
            <li><span>Keep the newest</span> <b translate="no">{{ (int) ($cfg['keep_last'] ?? 0) }}</b></li>
            <li><span>and anything newer than (days)</span> <b translate="no">{{ (int) ($cfg['keep_days'] ?? 0) }}</b></li>
            <li><span>Encryption key</span> <b translate="no">{{ $keyId !== '' ? $keyId : '-' }}</b></li>
            <li><span>Copies off this server</span> <b translate="no">{{ $muCopies }}</b></li>
            <li><span>Size</span> <b translate="no">{{ $fmtBytes($last?->size_bytes) }}</b></li>
            <li data-ok="{{ $last?->verify_status === 'ok' ? '1' : ($last?->verify_status === 'failed' ? '0' : '') }}"><span>Last verification</span> <b>@if ($last?->verify_status === 'ok')<span>OK</span> (<span translate="no">{{ $last->verify_level }}</span>)@elseif ($last?->verify_status === 'failed')<span>FAILED</span>@else<span>not yet</span>@endif</b></li>
            <li data-ok="{{ $last?->drill_status === 'ok' ? '1' : ($last?->drill_status === 'failed' ? '0' : '') }}"><span>Last restore drill</span> <b>@if ($last?->drill_status === 'ok')<span>passed</span>@elseif ($last?->drill_status === 'failed')<span>FAILED</span>@else<span>not yet</span>@endif</b></li>
        </ul>
    </aside>
</section>

<style>
    {{-- The time machine repeats the four stat tiles; the table, forms and cards below stay. --}}
    html[data-ui="modern"] [data-backups-page] > .ds-stats { display: none !important; }
    html[data-ui="modern"] [data-backup-table] tr { scroll-margin-top: 90px; }
    html[data-ui="modern"] [data-backup-table] tr:target > td { background: rgba(255, 255, 255, .14); }

    html[data-ui="modern"] .mu-only.mu-desk-bk {
        display: grid !important; grid-template-columns: minmax(0, 1fr) minmax(250px, 320px); gap: 18px; color: #f4f4f5;
        animation: mu-bk-in .5s cubic-bezier(.2, .8, .2, 1) backwards; text-shadow: 0 1px 6px rgba(0, 0, 0, .55);
    }
    @keyframes mu-bk-in { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
    html[data-ui="modern"] .mu-bk-stage-box, html[data-ui="modern"] .mu-bk-side {
        border-radius: 18px; border: 1px solid rgba(255, 255, 255, .16); border-top-color: rgba(255, 255, 255, .34); min-width: 0;
        background: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        -webkit-backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px)); backdrop-filter: blur(calc(2px + var(--mu-frost, 0) * 24px));
        box-shadow: 0 18px 44px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .16);
    }
    html[data-ui="modern"] .mu-bk-stage-box { padding: 18px 20px 16px; overflow: hidden; }
    html[data-ui="modern"] .mu-bk-head { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-bk-eyebrow { margin: 0; font-size: 11px; letter-spacing: .22em; text-transform: uppercase; color: #f4f4f5; font-family: var(--mu-mono, ui-monospace, monospace); }
    html[data-ui="modern"] .mu-bk-last { margin: 0; display: inline-flex; align-items: center; gap: 7px; font-size: 13px; color: rgba(255, 255, 255, .78); }
    html[data-ui="modern"] .mu-bk-last i { width: 8px; height: 8px; border-radius: 50%; background: #34d399; box-shadow: 0 0 8px #34d399; }
    html[data-ui="modern"] .mu-bk-last[data-tone="warn"] i { background: #fbbf24; box-shadow: 0 0 8px #fbbf24; }
    html[data-ui="modern"] .mu-bk-last[data-tone="idle"] i { background: #a1a1aa; box-shadow: none; }
    html[data-ui="modern"] .mu-bk-last strong { color: #fff; }

    html[data-ui="modern"] .mu-bk-stage { position: relative; height: 340px; margin: 6px 0 0; perspective: 900px; perspective-origin: 50% 8%; transform-style: preserve-3d; }
    html[data-ui="modern"] .mu-bk-stage[data-count="0"] { height: 230px; }
    html[data-ui="modern"] .mu-bk-stage::before {
        content: ""; position: absolute; left: 50%; bottom: 4px; width: 80%; height: 22px; transform: translateX(-50%); border-radius: 50%; background: radial-gradient(closest-side, rgba(255, 255, 255, .35), rgba(255, 255, 255, 0));
    }
    html[data-ui="modern"] .mu-bk-snap {
        --mu-c: 52, 211, 153; position: absolute; left: 6%; right: 6%; bottom: 14px; display: grid; gap: 7px; padding: 14px 18px; border-radius: 16px; color: #fff !important; text-decoration: none; min-height: 118px; align-content: start;
        border: 1px solid rgba(var(--mu-c), .5); border-top-color: rgba(var(--mu-c), .9);
        background: linear-gradient(165deg, rgba(var(--mu-c), .16), rgba(8, 10, 16, .82) 55%);
        box-shadow: 0 14px 34px rgba(0, 0, 0, .45), 0 0 calc(30px - var(--mu-n) * 4px) rgba(var(--mu-c), .22), inset 0 1px 0 rgba(255, 255, 255, .2);
        transform-origin: 50% 100%; transform: translate3d(0, calc(var(--mu-n) * -36px), calc(var(--mu-n) * -90px)); opacity: calc(1 - var(--mu-n) * .14); z-index: calc(10 - var(--mu-n));
        animation: mu-bk-rise .8s cubic-bezier(.2, .9, .3, 1.1) both; animation-delay: calc((6 - var(--mu-n)) * 80ms); transition: transform .35s cubic-bezier(.2, .9, .3, 1), opacity .3s;
    }
    html[data-ui="modern"] .mu-bk-snap[data-tone="bad"] { --mu-c: 251, 113, 133; }
    html[data-ui="modern"] .mu-bk-snap[data-tone="run"] { --mu-c: 147, 197, 253; }
    html[data-ui="modern"] .mu-bk-snap--ghost { --mu-c: 138, 160, 191; border-style: dashed; background: rgba(255, 255, 255, .1); box-shadow: 0 10px 28px rgba(0, 0, 0, .35); }
    @keyframes mu-bk-rise { from { opacity: 0; transform: translate3d(0, 60px, calc(var(--mu-n) * -90px - 160px)); } }
    html[data-ui="modern"] a.mu-bk-snap:hover, html[data-ui="modern"] a.mu-bk-snap:focus-visible { opacity: 1; z-index: 20; transform: translate3d(0, calc(var(--mu-n) * -36px - 14px), calc(var(--mu-n) * -90px + 30px)); }
    html[data-ui="modern"] .mu-bk-snap__top { display: flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: rgb(var(--mu-c)); }
    html[data-ui="modern"] .mu-bk-snap__top i { width: 8px; height: 8px; border-radius: 50%; background: rgb(var(--mu-c)); box-shadow: 0 0 9px rgb(var(--mu-c)); flex: none; }
    html[data-ui="modern"] .mu-bk-snap[data-tone="run"] .mu-bk-snap__top i { animation: mu-bk-blink 1s steps(2, jump-none) infinite; }
    @keyframes mu-bk-blink { 50% { opacity: .3; } }
    html[data-ui="modern"] .mu-bk-snap__top em { margin-left: auto; font-style: normal; font-weight: 500; letter-spacing: 0; text-transform: none; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .mu-bk-snap__time { font-size: clamp(1.05rem, 2.4vw, 1.45rem); font-family: var(--mu-mono, ui-monospace, monospace); font-weight: 600; letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-bk-snap__chips { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-bk-snap__chips b { font-size: 11.5px; font-weight: 600; padding: 1px 9px; border-radius: 99px; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .18); }
    html[data-ui="modern"] .mu-bk-snap__chips b[data-ok="1"] { color: #34d399; border-color: rgba(52, 211, 153, .5); }
    html[data-ui="modern"] .mu-bk-snap__chips b[data-ok="0"] { color: #fb7185; border-color: rgba(251, 113, 133, .6); }
    html[data-ui="modern"] .mu-bk-snap__file { font-size: 11.5px; color: rgba(255, 255, 255, .62); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-family: var(--mu-mono, ui-monospace, monospace); }

    html[data-ui="modern"] .mu-bk-timeline { position: relative; height: 40px; margin: 10px 2% 0; }
    html[data-ui="modern"] .mu-bk-timeline__line {
        position: absolute; left: 0; right: 0; top: 14px; height: 3px; border-radius: 3px; background: linear-gradient(90deg, rgba(255, 255, 255, 0), #f4f4f5 40%, #d4d4d8); background-size: 200% 100%;
        box-shadow: 0 0 14px rgba(255, 255, 255, .7); animation: mu-bk-glow 5s linear infinite;
    }
    @keyframes mu-bk-glow { to { background-position: -200% 0; } }
    html[data-ui="modern"] a.mu-bk-dot {
        --mu-c: 52, 211, 153; position: absolute; top: 7px; width: 17px; height: 17px; margin-left: -8px; border-radius: 50%; background: rgb(var(--mu-c)); border: 3px solid rgba(8, 10, 16, .9);
        box-shadow: 0 0 10px rgb(var(--mu-c)); transition: transform .2s;
    }
    html[data-ui="modern"] a.mu-bk-dot[data-tone="bad"] { --mu-c: 251, 113, 133; }
    html[data-ui="modern"] a.mu-bk-dot[data-tone="run"] { --mu-c: 147, 197, 253; }
    html[data-ui="modern"] a.mu-bk-dot:hover { transform: scale(1.5); }
    html[data-ui="modern"] .mu-bk-now { position: absolute; right: 0; top: 2px; display: grid; justify-items: center; font-size: 10.5px; letter-spacing: .14em; text-transform: uppercase; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .mu-bk-now i { position: absolute; top: 5px; width: 12px; height: 12px; border-radius: 50%; background: #fff; animation: mu-bk-ping 2s ease-out infinite; }
    html[data-ui="modern"] .mu-bk-now span { margin-top: 26px; }
    @keyframes mu-bk-ping { 0% { box-shadow: 0 0 0 0 rgba(255, 255, 255, .6); } 100% { box-shadow: 0 0 0 14px rgba(255, 255, 255, 0); } }

    html[data-ui="modern"] .mu-bk-side { padding: 16px; display: grid; gap: 12px; align-content: start; }
    html[data-ui="modern"] .mu-bk-dial { position: relative; width: 100%; max-width: 230px; margin: 0 auto; aspect-ratio: 1; }
    html[data-ui="modern"] .mu-bk-dial svg { position: absolute; inset: 0; width: 100%; height: 100%; }
    html[data-ui="modern"] .mu-bk-dial__face { fill: rgba(255, 255, 255, .05); stroke: rgba(255, 255, 255, .3); stroke-width: 1.5; }
    html[data-ui="modern"] .mu-bk-dial__tick { stroke: rgba(255, 255, 255, .35); stroke-width: 2; stroke-linecap: round; }
    html[data-ui="modern"] .mu-bk-dial__tick.is-lit { stroke: #f4f4f5; stroke-width: 3; filter: drop-shadow(0 0 3px #f4f4f5); }
    html[data-ui="modern"] .mu-bk-dial__num { fill: rgba(255, 255, 255, .55); font-size: 11px; font-family: var(--mu-mono, ui-monospace, monospace); }
    html[data-ui="modern"] .mu-bk-dial__hand { transform-origin: 100px 100px; transform: rotate(var(--mu-a)); stroke: #f4f4f5; fill: #f4f4f5; animation: mu-bk-hand 1.4s cubic-bezier(.2, .8, .2, 1) both; }
    html[data-ui="modern"] .mu-bk-dial__hand line { stroke-width: 2.5; stroke-linecap: round; }
    html[data-ui="modern"] .mu-bk-dial[data-on="0"] .mu-bk-dial__hand { stroke: #a1a1aa; fill: #a1a1aa; opacity: .5; }
    html[data-ui="modern"] .mu-bk-dial[data-freq="hourly"][data-on="1"] .mu-bk-dial__tick { animation: mu-bk-tick 3s ease-in-out infinite; }
    @keyframes mu-bk-hand { from { transform: rotate(-120deg); } }
    @keyframes mu-bk-tick { 50% { opacity: .45; } }
    html[data-ui="modern"] .mu-bk-dial__hub { fill: #fff; }
    html[data-ui="modern"] .mu-bk-dial__mid { position: absolute; left: 50%; top: 55%; transform: translateX(-50%); display: grid; justify-items: center; text-align: center; }
    html[data-ui="modern"] .mu-bk-dial__mid strong { font-family: var(--mu-mono, ui-monospace, monospace); font-size: 1.25rem; color: #fff; line-height: 1; }
    html[data-ui="modern"] .mu-bk-dial__mid span { font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: rgba(255, 255, 255, .7); margin-top: 3px; }
    html[data-ui="modern"] .mu-bk-week { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(7, 1fr); gap: 4px; text-align: center; font-size: 11px; }
    html[data-ui="modern"] .mu-bk-week li { padding: 3px 0; border-radius: 8px; background: rgba(255, 255, 255, .07); color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .mu-bk-week li.is-on { background: #f4f4f5; color: #0b0b0f; font-weight: 700; text-shadow: none; }
    html[data-ui="modern"] .mu-bk-facts { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; font-size: 12.5px; }
    html[data-ui="modern"] .mu-bk-facts li { display: flex; justify-content: space-between; gap: 10px; padding: 5px 0; border-bottom: 1px dashed rgba(255, 255, 255, .12); color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .mu-bk-facts b { color: #fff; font-weight: 600; text-align: right; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-bk-facts li[data-ok="1"] b { color: #34d399; }
    html[data-ui="modern"] .mu-bk-facts li[data-ok="0"] b { color: #fb7185; }

    @media (max-width: 960px) {
        html[data-ui="modern"] .mu-only.mu-desk-bk { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .mu-bk-stage { height: 300px; }
        html[data-ui="modern"] .mu-bk-snap { left: 0; right: 0; padding: 12px 14px; }
        html[data-ui="modern"] .mu-bk-snap__top em { display: none; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-bk, html[data-ui="modern"] .mu-desk-bk * { animation: none !important; transition: none !important; }
    }
</style>

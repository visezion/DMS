{{--
    Modern view, Backups > Endpoint file backup: the vault. The top is a vault door (a dial ring) with the policy, activity and failure counts and a link to
    the server backups; every backup policy is a vault tile whose dial shows its interval and how many snapshots it keeps (the Queue and Delete forms are the
    classic ones); the recent activity is a timeline instead of a table. Credentials and secrets are never shown. Included by
    admin/backups/endpoints.blade.php; reads $policies, $epRuns, $devices, $epFailed. Modern view only (.mu-only).
--}}
@php $vePart = $part ?? 'door'; @endphp
@if ($vePart === 'door')
<section class="mu-only ve-root" data-mu-desk="backups-endpoints" aria-label="Endpoint file backup">
    <div class="ve-door">
        <span class="ve-dial ve-dial--big" aria-hidden="true"><i></i><x-icon name="lock" :size="30" /></span>
        <div class="ve-door__text">
            <p class="ve-eyebrow"><x-icon name="hard-drive" :size="14" /> <span>Backups</span></p>
            <h2>Endpoint file backup</h2>
            <p>Optional file backup for PCs</p>
            <div class="ve-chips">
                <span class="ve-chip" @if (count($policies) > 0) data-tone="ok" @endif><i></i><span>Policies</span> <b>{{ count($policies) }}</b></span>
                <span class="ve-chip"><i></i><span>Recent activity</span> <b>{{ count($epRuns) }}</b></span>
                <span class="ve-chip" @if ($epFailed > 0) data-tone="bad" @endif><i></i><span>Failed recently</span> <b>{{ $epFailed }}</b></span>
            </div>
        </div>
        <a class="ve-capsule" href="{{ route('admin.backups.index') }}"><x-icon name="hard-drive" :size="15" /><span>Server backups</span></a>
    </div>
</section>
@else
<section class="mu-only ve-root" data-mu-desk="backups-endpoints-activity" aria-label="Recent activity" id="ve-activity">
    <p class="ve-cap">Recent activity</p>
    @if (count($epRuns) === 0)
        <div class="ve-glass ve-empty"><x-icon name="history" :size="36" /><h3>Nothing yet.</h3><p>Queued backups and restores will be listed here.</p></div>
    @else
        <ol class="ve-line ve-glass" data-ve-line>
            @foreach ($epRuns as $r)
                @php $veTone = $r->status === 'failed' ? 'bad' : (in_array($r->status, ['succeeded', 'success', 'completed', 'done', 'ok'], true) ? 'ok' : 'warn'); @endphp
                <li data-tone="{{ $veTone }}" style="--i: {{ $loop->index }}">
                    <i aria-hidden="true"></i>
                    <div>
                        <strong>{{ $r->action }} <span class="ve-dim">&middot; <span translate="no">{{ $devices->firstWhere('id', $r->device_id)?->hostname ?? $r->device_id }}</span></span></strong>
                        <span class="ve-dim"><span>{{ $r->status }}</span>@if ($r->error) &middot; <span>{{ $r->error }}</span>@endif</span>
                        @if ($r->action === 'snapshots' && isset($r->result['snapshots']))
                            <span class="ve-snaps">@foreach ($r->result['snapshots'] as $s)<code>{{ $s['id'] ?? '' }}</code> <span class="ve-dim">{{ $s['time'] ?? '' }}</span> @endforeach</span>
                        @endif
                    </div>
                    <span class="ve-dim" translate="no">{{ \App\Support\Protection\ProtectionFormat::dateTime($r->created_at) }}</span>
                </li>
            @endforeach
        </ol>
    @endif
</section>
@endif

@if ($vePart === 'door')
<style>
    html[data-ui="modern"] [data-ve-classic] { display: none !important; }
    html[data-ui="modern"] .mu-only.ve-root { display: grid !important; gap: 14px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .ve-root :is(h2, h3, p, ol) { margin: 0; }
    html[data-ui="modern"] .ve-glass, html[data-ui="modern"] .ve-door { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .ve-glass::before, html[data-ui="modern"] .ve-door::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .ve-door { display: flex; flex-wrap: wrap; align-items: center; gap: 24px; padding: 24px 28px; border-radius: var(--lg-r-xl); animation: ve-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ve-door__text { flex: 1 1 280px; min-width: 0; display: grid; gap: 6px; }
    html[data-ui="modern"] .ve-door h2 { font-size: clamp(1.8rem, 1.2rem + 1.6vw, 2.4rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.05; }
    html[data-ui="modern"] .ve-door__text > p:not(.ve-eyebrow) { color: var(--lg-text-2); font-size: 15px; }
    html[data-ui="modern"] .ve-eyebrow { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: var(--lg-text-3); }
    html[data-ui="modern"] .ve-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
    html[data-ui="modern"] .ve-chip { display: inline-flex; align-items: center; gap: 7px; padding: 5px 12px; border-radius: 999px; background: var(--lg-control); font-size: 12.5px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .ve-chip b { color: var(--lg-text); font-size: 14px; }
    html[data-ui="modern"] .ve-chip i { width: 7px; height: 7px; border-radius: 50%; background: var(--lg-text-3); }
    html[data-ui="modern"] .ve-chip[data-tone="ok"] i { background: var(--lg-ok); }
    html[data-ui="modern"] .ve-chip[data-tone="bad"] i { background: var(--lg-bad); }
    html[data-ui="modern"] .ve-capsule { display: inline-flex; align-items: center; gap: 7px; min-height: 38px; padding: 0 16px; border-radius: 999px; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text); font: 600 13px/1 var(--lg-font); text-decoration: none; transition: transform .25s var(--lg-spring), background .2s ease; }
    html[data-ui="modern"] .ve-capsule:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .ve-capsule:active { transform: scale(.97); }
    html[data-ui="modern"] .ve-capsule:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .ve-dial { position: relative; flex: none; display: grid; place-items: center; width: 78px; height: 78px; border-radius: 50%; background: radial-gradient(circle at 35% 30%, rgba(255, 255, 255, .3), rgba(255, 255, 255, .06) 70%); border: 1px solid var(--lg-border); box-shadow: inset 0 0 0 7px rgba(0, 0, 0, .18), inset 0 0 0 8px rgba(255, 255, 255, .22), 0 10px 24px rgba(0, 0, 0, .3); text-align: center; }
    html[data-ui="modern"] .ve-dial i { position: absolute; inset: 7px; border-radius: 50%; background: repeating-conic-gradient(rgba(255, 255, 255, .55) 0 1.5deg, transparent 1.5deg 15deg); -webkit-mask: radial-gradient(circle, transparent 78%, #000 80%); mask: radial-gradient(circle, transparent 78%, #000 80%); animation: ve-turn 24s linear infinite; }
    html[data-ui="modern"] .ve-dial--big { width: 124px; height: 124px; box-shadow: inset 0 0 0 11px rgba(0, 0, 0, .18), inset 0 0 0 12px rgba(255, 255, 255, .22), 0 16px 36px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .ve-dial--big i { inset: 11px; }
    html[data-ui="modern"] .ve-dial b { font-size: 20px; font-weight: 700; letter-spacing: -.03em; line-height: 1; }
    html[data-ui="modern"] .ve-dial small { display: block; margin-top: 2px; font-size: 10.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .ve-dial > span { position: relative; }
    html[data-ui="modern"] .ve-cap { font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); padding: 0 6px; }

    {{-- Policy tiles: the classic blocks, with a dial on the left --}}
    html[data-ui="modern"] [data-endpoint-policy] { position: relative; isolation: isolate; display: grid; grid-template-columns: 84px minmax(0, 1fr); gap: 4px 18px; padding: 18px 20px !important; border-radius: var(--lg-r-lg) !important; background: var(--lg-fill), var(--lg-tint) !important; border: 1px solid var(--lg-border) !important; box-shadow: var(--lg-edge), var(--lg-shadow); animation: ve-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-endpoint-policy] > :not(.ve-dial) { grid-column: 2; min-width: 0; color: var(--lg-text); }
    html[data-ui="modern"] [data-endpoint-policy] > .ve-dial { grid-column: 1; grid-row: 1 / span 3; align-self: start; }
    html[data-ui="modern"] [data-endpoint-policy] code { overflow-wrap: anywhere; }

    {{-- Timeline --}}
    html[data-ui="modern"] .ve-line { list-style: none; padding: 8px 0; position: relative; }
    html[data-ui="modern"] .ve-line li { position: relative; display: grid; grid-template-columns: 14px minmax(0, 1fr) auto; gap: 14px; align-items: start; padding: 12px 20px; animation: ve-rise .4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 30ms); }
    html[data-ui="modern"] .ve-line li::before { content: ""; position: absolute; left: 26px; top: 0; bottom: 0; width: 2px; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .ve-line li:first-child::before { top: 22px; }
    html[data-ui="modern"] .ve-line li:last-child::before { bottom: calc(100% - 22px); }
    html[data-ui="modern"] .ve-line i { position: relative; z-index: 1; width: 12px; height: 12px; margin-top: 5px; border-radius: 50%; background: var(--lg-warn); box-shadow: 0 0 0 4px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .ve-line li[data-tone="ok"] i { background: var(--lg-ok); }
    html[data-ui="modern"] .ve-line li[data-tone="bad"] i { background: var(--lg-bad); }
    html[data-ui="modern"] .ve-line strong { display: block; font-size: 15px; font-weight: 650; }
    html[data-ui="modern"] .ve-dim { font-size: 13px; color: var(--lg-text-2); font-weight: 400; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ve-snaps { display: block; margin-top: 4px; font-size: 12px; }
    html[data-ui="modern"] .ve-empty { display: grid; justify-items: center; gap: 8px; padding: 30px 18px; text-align: center; }
    html[data-ui="modern"] .ve-empty p { color: var(--lg-text-2); font-size: 14px; }
    @keyframes ve-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes ve-turn { to { transform: rotate(360deg); } }
    @media (max-width: 720px) {
        html[data-ui="modern"] [data-endpoint-policy] { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] [data-endpoint-policy] > .ve-dial, html[data-ui="modern"] [data-endpoint-policy] > :not(.ve-dial) { grid-column: 1; grid-row: auto; }
        html[data-ui="modern"] .ve-line li { grid-template-columns: 14px minmax(0, 1fr); }
        html[data-ui="modern"] .ve-line li > .ve-dim:last-child { grid-column: 2; }
        html[data-ui="modern"] .ve-door { padding: 20px 18px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.ve-door, [data-endpoint-policy], .ve-line li, .ve-dial i) { animation: none !important; }
        html[data-ui="modern"] .ve-capsule { transition: none; }
    }
</style>
@endif

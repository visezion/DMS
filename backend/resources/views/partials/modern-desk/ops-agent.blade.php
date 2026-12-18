{{--
    Modern view, Agent delivery: "The release shelf". The active release stands in front as a big plate; every release is a cartridge on a
    glass shelf (version, file, size, active and signed marks, and its own Make Active and Delete forms with the same routes and
    confirmation). Three capsules press the classic workbench tabs (Runtime, Build and upload, Remote update) that stay underneath, skinned
    as one inset glass sheet. Included by admin/agent.blade.php, which hides its classic header, hero and releases table in this view
    (data-ops-classic). Reads $releases, $activeAgentRelease, $backendServer.
--}}
@php
    $opsAct = $activeAgentRelease ?? null;
    $opsAll = collect($releases);
    $opsBackend = ! (bool) ($backendServer['configured'] ?? false) ? 'off' : (($backendServer['running'] ?? false) ? 'ok' : 'bad');
    $opsSize = fn ($b): string => (float) $b >= 1048576 ? number_format((float) $b / 1048576, 1).' MB' : number_format((float) $b / 1024, 1).' KB';
    $opsSigned = (bool) ($opsAct?->signed_thumbprint);
@endphp

<section class="mu-only ops-app ops-agent" data-mu-desk="ops-agent" aria-label="Agent Delivery">
    <div class="ops-title">
        <div>
            <p class="ops-title__eyebrow">Build and roll out the Windows agent</p>
            <h2>Agent Delivery</h2>
        </div>
        <div class="ops-actions">
            <span class="ops-pill" data-s="{{ $opsBackend }}">{{ ['ok' => 'Agent backend: running', 'bad' => 'Agent backend: not running', 'off' => 'Agent backend: not configured'][$opsBackend] }}</span>
            <a class="ops-btn" href="{{ route('admin.enroll-devices') }}"><x-icon name="monitor" :size="16" /> <span>Enroll devices</span></a>
        </div>
    </div>

    <div class="ops-plate mu-lg" data-s="{{ $opsAct ? ($opsSigned ? 'ok' : 'warn') : 'bad' }}" data-ops-active>
        <div class="ops-plate__disc" aria-hidden="true"><x-icon :name="$opsAct ? 'package' : 'triangle-alert'" :size="44" /></div>
        <div class="ops-plate__body">
            <p class="ops-title__eyebrow">Active release</p>
            <h3 translate="no">{{ $opsAct ? $opsAct->version : 'No active release' }}</h3>
            @if ($opsAct)
                <p class="ops-plate__line">
                    <span class="ops-pill" data-s="ok">Active</span>
                    @if ($opsSigned)<span class="ops-pill" data-s="ok">Signed</span>@else<span class="ops-pill" data-s="warn">Unsigned</span>@endif
                    <span class="ops-mono" translate="no">{{ $opsAct->file_name }}</span>
                    <span translate="no">{{ $opsSize($opsAct->size_bytes) }}</span>
                </p>
                <p class="ops-plate__sub">Agent delivery operations for Windows endpoints. Keep one stable active release for production rollout.</p>
            @else
                <p class="ops-plate__sub">Build or upload a release below, then make it active.</p>
            @endif
        </div>
        <div class="ops-plate__acts">
            <button type="button" class="ops-btn ops-btn--primary" data-ops-tab="build"><x-icon name="upload" :size="16" /> <span>Build & Upload</span></button>
            <button type="button" class="ops-btn" data-ops-tab="deploy"><x-icon name="rocket" :size="16" /> <span>Remote Update Deployment</span></button>
            <button type="button" class="ops-btn" data-ops-tab="runtime"><x-icon name="server" :size="16" /> <span>Runtime</span></button>
        </div>
    </div>

    <div class="ops-shelf-wrap">
        <h3 class="ops-h">Agent Releases <small translate="no">{{ $opsAll->count() }}</small></h3>
        @if ($opsAll->isEmpty())
            <div class="ops-empty mu-lg">
                <x-icon name="package" :size="40" />
                <h3>No releases uploaded yet.</h3>
                <p>Build a release with Auto Build or upload an installer, then make it active.</p>
                <button type="button" class="ops-btn ops-btn--primary" data-ops-tab="build"><x-icon name="upload" :size="16" /> <span>Build & Upload</span></button>
            </div>
        @else
            <div class="ops-shelf" data-ops-shelf>
                @foreach ($opsAll as $release)
                    <article class="ops-case mu-lg" data-s="{{ $release->is_active ? 'ok' : 'off' }}" data-release="{{ $release->id }}" style="--i: {{ min($loop->index, 12) }}">
                        <div class="ops-case__top">
                            <strong class="ops-case__ver" translate="no">{{ $release->version }}</strong>
                            @if ($release->is_active)<span class="ops-pill" data-s="ok">Active</span>@else<span class="ops-pill" data-s="bare">Inactive</span>@endif
                        </div>
                        <p class="ops-case__file ops-mono" translate="no">{{ $release->file_name }}</p>
                        <p class="ops-case__meta"><span translate="no">{{ $opsSize($release->size_bytes) }}</span>
                            @if ($release->signed_thumbprint)<span class="ops-pill" data-s="ok">Signed</span>@else<span class="ops-pill" data-s="warn">Unsigned</span>@endif
                        </p>
                        @if ($release->signed_thumbprint)<p class="ops-case__thumb"><span>Signed by</span> <span class="ops-mono" translate="no">{{ $release->signed_thumbprint }}</span></p>@endif
                        <div class="ops-case__acts">
                            @if (! $release->is_active)
                                <form method="POST" action="{{ route('admin.agent.releases.activate', $release->id) }}">
                                    @csrf
                                    <button type="submit" class="ops-btn ops-btn--primary ops-btn--sm"><x-icon name="circle-check" :size="14" /> <span>Make Active</span></button>
                                </form>
                                <form method="POST" action="{{ route('admin.agent.releases.delete', $release->id) }}" onsubmit="return confirm('Delete this release permanently?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="ops-btn ops-btn--danger ops-btn--sm"><x-icon name="trash-2" :size="14" /> <span>Delete</span></button>
                                </form>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
            <div class="ops-plank" aria-hidden="true"></div>
        @endif
    </div>

    <h3 class="ops-h" id="ops-agent-bench">Workbench</h3>
</section>

<script>
    (function () {
        document.addEventListener('click', function (e) {
            var b = e.target.closest('[data-ops-tab]');
            if (!b) return;
            var tab = document.querySelector('.agent-tab-btn[data-agent-tab="' + b.getAttribute('data-ops-tab') + '"]');
            if (!tab) return;
            tab.click();
            var bench = document.getElementById('ops-agent-bench');
            if (bench && bench.scrollIntoView) bench.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
        });
    })();
</script>

@include('partials.modern-desk.ops-base')
<style>
    html[data-ui="modern"] [data-ops-classic] { display: none !important; }
    html[data-ui="modern"] .ops-agent .ops-h { margin: 6px 0 0; font-size: 1.25rem; font-weight: 700; letter-spacing: -.025em; display: flex; align-items: baseline; gap: 10px; }
    html[data-ui="modern"] .ops-agent .ops-h small { font-size: 13px; font-weight: 700; color: var(--lg-text-3); }

    html[data-ui="modern"] .ops-plate { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 14px 28px; align-items: center; padding: 26px 32px; border-radius: var(--lg-r-xl); animation: ops-rise .7s var(--lg-spring) backwards; }
    html[data-ui="modern"] .ops-plate__disc { display: grid; place-items: center; width: 104px; height: 104px; border-radius: 30px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); animation: ops-float 6s ease-in-out infinite; }
    html[data-ui="modern"] .ops-plate[data-s="ok"] .ops-plate__disc { color: var(--lg-ok); }
    html[data-ui="modern"] .ops-plate[data-s="warn"] .ops-plate__disc { color: var(--lg-warn); }
    html[data-ui="modern"] .ops-plate[data-s="bad"] .ops-plate__disc { color: var(--lg-bad); }
    @keyframes ops-float { 50% { transform: translateY(-6px) rotate(-2deg); } }
    html[data-ui="modern"] .ops-plate__body { min-width: 0; display: grid; gap: 6px; }
    html[data-ui="modern"] .ops-plate__body h3 { margin: 0; font-size: clamp(2.2rem, 4.4vw, 3.8rem); font-weight: 800; letter-spacing: -.05em; line-height: 1; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-plate__line { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin: 4px 0 0; font-size: 13.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .ops-plate__sub { margin: 2px 0 0; font-size: 14px; color: var(--lg-text-3); max-width: 62ch; }
    html[data-ui="modern"] .ops-plate__acts { grid-column: 1 / -1; display: flex; flex-wrap: wrap; gap: 8px; padding-top: 14px; border-top: 1px solid var(--lg-sep); }

    html[data-ui="modern"] .ops-shelf-wrap { display: grid; gap: 12px; }
    html[data-ui="modern"] .ops-shelf { display: flex; gap: 14px; overflow-x: auto; padding: 8px 4px 22px; scroll-snap-type: x proximity; scrollbar-width: thin; }
    html[data-ui="modern"] .ops-case { flex: 0 0 248px; scroll-snap-align: start; display: grid; align-content: start; gap: 8px; padding: 18px; border-radius: var(--lg-r-lg); animation: ops-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 55ms + .2s); transition: transform .4s var(--lg-spring); }
    html[data-ui="modern"] .ops-case:hover { transform: translateY(-6px); }
    html[data-ui="modern"] .ops-case[data-s="ok"] { border-color: rgba(52, 211, 153, .55); }
    html[data-ui="modern"] .ops-case__top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
    html[data-ui="modern"] .ops-case__ver { font-size: 1.6rem; font-weight: 800; letter-spacing: -.04em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-case__file { margin: 0; font-size: 12px; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-case__meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; margin: 0; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .ops-case__thumb { margin: 0; display: grid; gap: 2px; font-size: 11.5px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .ops-case__acts { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; }
    html[data-ui="modern"] .ops-case__acts form { margin: 0; }
    html[data-ui="modern"] .ops-plank { height: 14px; margin-top: -26px; border-radius: 99px; background: var(--lg-fill), var(--lg-tint); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), 0 14px 26px rgba(0, 0, 0, .35); }

    {{-- The classic workbench underneath, one inset glass sheet; the releases column keeps only its outputs (installer bundle, build log, connectivity). --}}
    html[data-ui="modern"] [data-ops-agent-grid] { grid-template-columns: minmax(0, 1fr) !important; }
    html[data-ui="modern"] [data-ops-agent-grid] > * { grid-column: 1 / -1 !important; }
    html[data-ui="modern"] [data-ops-agent-wrap] { border: 0 !important; background: transparent !important; box-shadow: none !important; }
    html[data-ui="modern"] [data-ops-agent-wrap] > .p-5 { padding: 0 !important; }
    html[data-ui="modern"] [data-ops-agent-grid] > div { border-radius: var(--lg-r-xl) !important; border: 1px solid var(--lg-border) !important; background: var(--lg-fill), var(--lg-tint) !important; box-shadow: var(--lg-edge), var(--lg-shadow) !important; color: var(--lg-text); }
    html[data-ui="modern"] [data-ops-agent-grid] > div:empty, html[data-ui="modern"] [data-ops-agent-out]:not(:has(> :not([data-ops-classic]))) { display: none !important; }
    html[data-ui="modern"] [data-ops-agent-grid] .agent-tab-btn { border-radius: 99px !important; border: 0 !important; padding: 7px 16px !important; font-size: 13.5px !important; font-weight: 600 !important; color: var(--lg-text-2) !important; background: transparent !important; }
    html[data-ui="modern"] [data-ops-agent-grid] .agent-tab-btn.text-sky-700 { color: var(--lg-on-light) !important; background: var(--lg-control-on) !important; box-shadow: 0 2px 8px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] [data-ops-agent-grid] .agent-tab-btn:focus-visible { outline: 2px solid var(--lg-text); outline-offset: 2px; }
    html[data-ui="modern"] [data-ops-agent-grid] [data-agent-tab-panel] form, html[data-ui="modern"] [data-ops-agent-grid] [data-agent-tab-panel] [class*="bg-slate-50"] { border-radius: var(--lg-r-md) !important; border: 1px solid var(--lg-sep) !important; background: rgba(0, 0, 0, .2) !important; }
    html[data-ui="modern"] [data-ops-agent-grid] [data-agent-tab-panel] button[class*="bg-skyline"], html[data-ui="modern"] [data-ops-agent-grid] [data-agent-tab-panel] button[class*="bg-ink"] { border-radius: 99px !important; background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; font-weight: 650; padding: 9px 20px !important; }
    html[data-ui="modern"] [data-ops-agent-grid] [data-agent-tab-panel] :is(h3, .text-slate-500, .text-slate-700, .text-slate-600, label) { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] [data-ops-agent-grid] [data-agent-tab-panel] h3 { color: var(--lg-text) !important; letter-spacing: -.02em; }
    html[data-ui="modern"] [data-ops-agent-grid] details { border-radius: var(--lg-r-md) !important; border: 1px solid var(--lg-sep) !important; background: rgba(0, 0, 0, .2) !important; }
    html[data-ui="modern"] [data-ops-agent-grid] pre, html[data-ui="modern"] [data-ops-agent-grid] textarea[readonly] { border-radius: var(--lg-r-sm) !important; background: rgba(0, 0, 0, .42) !important; color: #e4e4e7 !important; border-color: var(--lg-sep) !important; }
    html[data-ui="modern"] [data-ops-agent-grid] [class*="bg-green-50"], html[data-ui="modern"] [data-ops-agent-grid] [class*="bg-amber-50"], html[data-ui="modern"] [data-ops-agent-grid] [class*="bg-skyline"][class*="/10"], html[data-ui="modern"] [data-ops-agent-grid] [class*="bg-slate-50"] { background: rgba(0, 0, 0, .22) !important; color: var(--lg-text) !important; }
    html[data-ui="modern"] [data-ops-agent-grid] [class*="bg-green-50"] { border-color: rgba(52, 211, 153, .5) !important; }
    html[data-ui="modern"] [data-ops-agent-grid] [class*="bg-amber-50"] { border-color: rgba(251, 191, 36, .5) !important; }
    @media (max-width: 760px) {
        html[data-ui="modern"] .ops-plate { grid-template-columns: minmax(0, 1fr); justify-items: center; text-align: center; padding: 22px 18px; }
        html[data-ui="modern"] .ops-plate__line, html[data-ui="modern"] .ops-plate__acts { justify-content: center; }
        html[data-ui="modern"] .ops-plate__disc { width: 84px; height: 84px; }
        html[data-ui="modern"] .ops-case { flex-basis: 78vw; }
    }
</style>

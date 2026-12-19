{{--
    Modern view, Devices > Groups > one group: "Group card". A hero with a live ring (PCs online of PCs in the group), the kind of
    group (static or dynamic rule), counts that jump to their section, and an actions dock (add PCs, software, policies, back, delete).
    Included by admin/group-detail.blade.php, so it reads that view's $group, $members (status is the presence), $policies, $packages,
    $printingInfo and $isDynamic. No extra query. Shown only in the modern view (.mu-only); it hides the classic header, kind row and
    number cards (data-gd-classic). The sections below keep their forms; this partial also restyles them as liquid glass.
--}}
@php
    $gdTotal = $members->count();
    $gdOnline = $members->filter(fn ($m) => ($m->status ?? '') === 'online')->count();
    $gdPct = $gdTotal > 0 ? round($gdOnline / $gdTotal * 100) : 0;
    $gdCirc = 2 * M_PI * 52;
    $gdCan = auth()->user()?->hasPermission('groups.write');
@endphp

<section class="mu-only mu-desk-gd" data-mu-desk="group-detail" aria-label="Group">
    <div class="mu-gd-hero mu-lg">
        <div class="mu-gd-ring" role="img" aria-label="{{ $gdOnline }} / {{ $gdTotal }}" data-state="{{ $gdTotal === 0 ? 'empty' : ($gdOnline === $gdTotal ? 'all' : ($gdOnline > 0 ? 'some' : 'none')) }}">
            <svg viewBox="0 0 120 120" focusable="false" aria-hidden="true">
                <circle class="mu-gd-ring__track" cx="60" cy="60" r="52" />
                @if ($gdOnline > 0)
                    <circle class="mu-gd-ring__fill" cx="60" cy="60" r="52" stroke-dasharray="{{ round($gdCirc * $gdPct / 100, 2) }} {{ round($gdCirc, 2) }}" transform="rotate(-90 60 60)" />
                @endif
            </svg>
            <div class="mu-gd-ring__n"><strong translate="no">{{ $gdOnline }}</strong><span translate="no">/ {{ $gdTotal }}</span><em>online</em></div>
        </div>
        <div class="mu-gd-id">
            <p class="mu-gd-kind" data-group-kind="{{ $isDynamic ? 'dynamic' : 'static' }}">
                @if ($isDynamic)<x-icon name="refresh-cw" :size="14" /> <span>Dynamic rule</span>@else<x-icon name="users" :size="14" /> <span>Static</span>@endif
            </p>
            <h2 translate="no">{{ $group->name }}</h2>
            @if (filled($group->description))
                <p class="mu-gd-desc" translate="no">{{ $group->description }}</p>
            @else
                <p class="mu-gd-desc mu-gd-desc--none">No description</p>
            @endif
            <p class="mu-gd-when"><span>Last update</span> <time translate="no">{{ $group->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}</time></p>
            <div class="mu-gd-dock">
                @if (! $isDynamic)<a class="mu-gd-btn mu-gd-btn--primary" href="#pcs"><x-icon name="plus" :size="15" /> <span>Add PCs</span></a>@endif
                <a class="mu-gd-btn" href="#software"><x-icon name="package" :size="15" /> <span>Software</span></a>
                <a class="mu-gd-btn" href="#policies"><x-icon name="scroll-text" :size="15" /> <span>Policies</span></a>
                <a class="mu-gd-btn" href="{{ route('admin.groups') }}"><x-icon name="arrow-left" :size="15" /> <span>Back to Groups</span></a>
                <form method="POST" action="{{ route('admin.groups.delete', $group->id) }}" onsubmit="return confirm('Delete this group? Members will be detached and cleanup jobs will be queued.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="mu-gd-btn mu-gd-btn--danger"><x-icon name="trash-2" :size="15" /> <span>Delete Group</span></button>
                </form>
            </div>
        </div>
        <ul class="mu-gd-counts">
            <li><a href="#pcs"><x-icon name="monitor" :size="16" /> <strong translate="no">{{ $gdTotal }}</strong> <span>PCs</span></a></li>
            <li><a href="#policies"><x-icon name="scroll-text" :size="16" /> <strong translate="no">{{ $policies->count() }}</strong> <span>Policies</span></a></li>
            <li><a href="#software"><x-icon name="package" :size="16" /> <strong translate="no">{{ $packages->count() }}</strong> <span>Packages</span></a></li>
            @if ($printingInfo)
                <li><a href="#printing"><x-icon name="printer" :size="16" /> <strong translate="no">{{ $printingInfo['printers']->count() }}</strong> <span>Printers</span></a></li>
                <li><a href="#printing"><x-icon name="file-text" :size="16" /> <strong translate="no">{{ count($printingInfo['profiles']) }}</strong> <span>Print profiles</span></a></li>
            @endif
        </ul>
    </div>
</section>

<style>
    html[data-ui="modern"] [data-gd-classic] { display: none !important; }
    html[data-ui="modern"] .mu-only.mu-desk-gd { display: block !important; font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-gd-hero { display: grid; grid-template-columns: 150px minmax(0, 1fr); gap: 8px 26px; align-items: center; padding: 26px 30px; border-radius: var(--lg-r-xl); animation: mu-gd-rise .7s var(--lg-spring) backwards; }
    @keyframes mu-gd-rise { from { opacity: 0; transform: translateY(16px); } }
    html[data-ui="modern"] .mu-gd-ring { position: relative; width: 150px; height: 150px; }
    html[data-ui="modern"] .mu-gd-ring svg { width: 100%; height: 100%; display: block; }
    html[data-ui="modern"] .mu-gd-ring__track { fill: none; stroke: var(--lg-control); stroke-width: 9; }
    html[data-ui="modern"] .mu-gd-ring__fill { fill: none; stroke: var(--lg-text); stroke-width: 9; stroke-linecap: round; animation: mu-gd-draw 1.2s var(--lg-spring) backwards .3s; }
    html[data-ui="modern"] .mu-gd-ring[data-state="all"] .mu-gd-ring__fill { stroke: var(--lg-ok); }
    @keyframes mu-gd-draw { from { stroke-dasharray: 0 400; } }
    html[data-ui="modern"] .mu-gd-ring__n { position: absolute; inset: 0; display: grid; place-content: center; text-align: center; line-height: 1.1; }
    html[data-ui="modern"] .mu-gd-ring__n strong { font-size: 2.3rem; font-weight: 800; letter-spacing: -.04em; color: var(--lg-text); }
    html[data-ui="modern"] .mu-gd-ring__n span { font-size: 13px; color: var(--lg-text-2); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-gd-ring__n em { font-style: normal; font-size: 11.5px; color: var(--lg-text-3); text-transform: uppercase; letter-spacing: .08em; }
    html[data-ui="modern"] .mu-gd-id { display: grid; gap: 8px; min-width: 0; justify-items: start; }
    html[data-ui="modern"] .mu-gd-kind { display: inline-flex; align-items: center; gap: 6px; margin: 0; padding: 4px 12px; border-radius: 99px; font-size: 12.5px; font-weight: 600; color: var(--lg-text-2); background: var(--lg-control); }
    html[data-ui="modern"] .mu-gd-id h2 { margin: 0; font-size: clamp(2rem, 3.4vw, 3rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.05; color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-gd-desc { margin: 0; font-size: 15px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-gd-desc--none { font-style: italic; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-gd-when { margin: 0; font-size: 12.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-gd-dock { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
    html[data-ui="modern"] .mu-gd-dock form { margin: 0; }
    html[data-ui="modern"] .mu-gd-btn { display: inline-flex; align-items: center; gap: 7px; padding: 9px 16px; border-radius: 99px; border: 0; font: inherit; font-size: 13.5px; font-weight: 600; cursor: pointer; color: var(--lg-text) !important; background: var(--lg-control); text-decoration: none; transition: transform .25s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .mu-gd-btn:hover { background: rgba(255, 255, 255, .26); transform: translateY(-1px); }
    html[data-ui="modern"] .mu-gd-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-gd-btn--primary { color: var(--lg-on-light) !important; background: var(--lg-control-on); }
    html[data-ui="modern"] .mu-gd-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .mu-gd-btn--danger { color: var(--lg-bad) !important; }
    html[data-ui="modern"] .mu-gd-counts { grid-column: 1 / -1; list-style: none; margin: 14px 0 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .18); overflow: hidden; }
    html[data-ui="modern"] .mu-gd-counts li + li { border-left: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-gd-counts a { display: flex; align-items: center; gap: 8px; padding: 14px 18px; color: var(--lg-text-2) !important; text-decoration: none; transition: background .2s; }
    html[data-ui="modern"] .mu-gd-counts a:hover { background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mu-gd-counts strong { font-size: 1.35rem; font-weight: 800; color: var(--lg-text); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-desk-gd :focus-visible, html[data-ui="modern"] .group-detail-shell :focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    {{-- The sections: a segmented control and glass sheets with inset grouped lists --}}
    html[data-ui="modern"] .group-detail-shell .ds-tabs { display: flex; flex-wrap: wrap; gap: 2px; width: fit-content; max-width: 100%; padding: 4px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-control); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: none; }
    html[data-ui="modern"] .group-detail-shell .ds-tab { border: 0 !important; border-radius: 99px !important; padding: 8px 18px; font-weight: 600; color: var(--lg-text-2); background: transparent; box-shadow: none; transition: background .3s var(--lg-spring), color .2s; }
    html[data-ui="modern"] .group-detail-shell .ds-tab.is-active { color: var(--lg-on-light); background: var(--lg-control-on); box-shadow: 0 2px 8px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] { position: relative; isolation: isolate; border-radius: var(--lg-r-xl); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); color: var(--lg-text); padding: 24px 26px; animation: mu-gd-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel]::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel][hidden] { display: none; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(h2, h3) { color: var(--lg-text); letter-spacing: -.02em; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] h2 { font-size: 1.5rem; font-weight: 800; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(.text-slate-900, .text-slate-700) { color: var(--lg-text); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(.text-slate-600, .text-slate-500) { color: var(--lg-text-2); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(.border-slate-200, .divide-slate-200 > *) { border-color: var(--lg-sep); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] .divide-y { border: 0; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .16); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] .divide-y > * { padding: 12px 16px; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] .divide-y > * + * { border-top: 1px solid var(--lg-sep); margin-left: 16px; padding-left: 0; padding-right: 16px; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(.searchable-select-form, details, label.rounded-xl, .rounded-xl.border) { border-color: var(--lg-sep); border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .14); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] .border-t { border-color: var(--lg-sep); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(input:not([type="checkbox"], [type="radio"]), select, textarea) { border: 1px solid var(--lg-border); border-radius: 14px; background: rgba(0, 0, 0, .22); color: var(--lg-text); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(input, select, textarea)::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(input, select, textarea):focus { outline: 0; border-color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] select option { color: #111; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] .border-red-500 { border-color: var(--lg-bad) !important; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(.text-red-700, .text-red-600) { color: var(--lg-bad); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] .bg-red-50 { background: rgba(251, 113, 133, .14); border-color: rgba(251, 113, 133, .4); }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] .bg-amber-50 { background: rgba(251, 191, 36, .12); border-color: rgba(251, 191, 36, .4); color: var(--lg-warn); }
    {{-- A membership choice reads as a segmented pair --}}
    html[data-ui="modern"] .group-detail-shell [data-membership-form] label:has(input[name="mode"]) { cursor: pointer; transition: background .3s var(--lg-spring), border-color .2s; }
    html[data-ui="modern"] .group-detail-shell [data-membership-form] label:has(input[name="mode"]:checked) { background: var(--lg-control); border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .group-detail-shell [data-membership-form] input[name="mode"] { accent-color: #f5f5f7; }
    html[data-ui="modern"] .group-detail-shell section[data-gd-panel] :is(.ds-btn, button.ds-btn, a.ds-btn) { border-radius: 99px; }

    @media (max-width: 720px) {
        html[data-ui="modern"] .mu-gd-hero { grid-template-columns: minmax(0, 1fr); justify-items: center; text-align: center; padding: 20px; }
        html[data-ui="modern"] .mu-gd-id { justify-items: center; }
        html[data-ui="modern"] .mu-gd-dock { justify-content: center; }
        html[data-ui="modern"] .group-detail-shell .ds-tabs { border-radius: 24px; }
        html[data-ui="modern"] .group-detail-shell section[data-gd-panel] { padding: 18px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-gd, html[data-ui="modern"] .mu-desk-gd *, html[data-ui="modern"] .group-detail-shell section[data-gd-panel] { animation: none !important; transition: none !important; }
    }
</style>

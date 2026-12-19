{{--
    Modern view, Devices > Groups: "Orbits". Each group is a small solar system: its PCs are dots on up to three slowly turning rings, lit
    while the PC is online, with the number of PCs in the core. Included by admin/groups.blade.php, so it reads that view's $groups (this page,
    tenant-scoped), $groupRows (members, policies, packages per group) and $totals. One cheap extra read: the PCs of the groups on this page
    (hostname and presence), through the same memberships as the controller. Shown only in the modern view (.mu-only); there it replaces the
    classic header, number cards, tools and list (data-groups-classic). Pagination stays.
--}}
@php
    $muGroupIds = $groupRows->map(fn ($e) => $e['model']->id)->all();
    $muMembers = $muGroupIds === [] ? collect() : \DB::table('device_group_memberships as m')
        ->join('devices as d', 'd.id', '=', 'm.device_id')
        ->whereIn('m.device_group_id', $muGroupIds)
        ->orderBy('d.hostname')
        ->get(['m.device_group_id', 'd.id as device_id', 'd.hostname', 'd.status', 'd.last_seen_at'])
        ->map(function ($m) {
            $m->on = \App\Models\Device::presenceOf($m->status, $m->last_seen_at) === 'online';

            return $m;
        })
        ->groupBy('device_group_id');
    $muOnlineTotal = $muMembers->flatten(1)->filter(fn ($m) => $m->on)->unique('device_id')->count();
    // Rings: radius, how many dots fit, start angle. Inner rings fill first; more than 60 PCs show as "+N".
    $muRings = [[54, 14, -90], [72, 20, -81], [90, 26, -86]];
    $muCap = array_sum(array_column($muRings, 1));
    $muDeleteText = app(\App\Support\UiTextLocalizer::class);
@endphp

<section class="mu-only mu-desk-groups" data-mu-desk="groups" aria-label="Groups">
    <header class="mu-orbits-head">
        <div class="mu-orbits-head__title">
            <h2>Groups</h2>
            <p>Each group is an orbit: every dot is one of its PCs, lit while it is online.</p>
        </div>
        <a class="mu-orbits-cta" href="{{ route('admin.groups.create-page') }}"><x-icon name="plus" :size="16" /> <span>Create group</span></a>
        <ul class="mu-orbits-chips">
            <li><x-icon name="layers" :size="15" /> <strong translate="no">{{ $groups->total() }}</strong> <span>Groups</span></li>
            <li><x-icon name="monitor" :size="15" /> <strong translate="no">{{ $totals['members'] }}</strong> <span>PCs in groups</span></li>
            <li data-on="{{ $muOnlineTotal > 0 ? 1 : 0 }}"><span class="mu-orbits-dot" aria-hidden="true"></span> <strong translate="no">{{ $muOnlineTotal }}</strong> <span>online now</span></li>
            <li><x-icon name="shield-check" :size="15" /> <strong translate="no">{{ $totals['policies'] }}</strong> <span>Policies</span></li>
            <li><x-icon name="package" :size="15" /> <strong translate="no">{{ $totals['packages'] }}</strong> <span>Packages</span></li>
        </ul>
    </header>

    {{-- The Fleet orbit: every PC around DMS, one sector per group (partials/modern-desk/fleet-orbit). --}}
    @include('partials.modern-desk.fleet-orbit')

    @if ($groupRows->isNotEmpty())
        <div class="mu-orbits-tools">
            <label class="mu-orbits-search"><x-icon name="search" :size="17" /><span class="sr-only">Search groups</span><input id="mu-orbits-q" type="search" placeholder="Search groups by name or description" autocomplete="off" /></label>
            <div class="mu-orbits-filter" role="group" aria-label="{{ \App\Support\Admin\UiText::t('Show') }}">
                <button type="button" data-mu-orbits-filter="all" aria-pressed="true">All groups</button>
                <button type="button" data-mu-orbits-filter="members" aria-pressed="false">With members</button>
                <button type="button" data-mu-orbits-filter="empty" aria-pressed="false">Without members</button>
                <button type="button" data-mu-orbits-filter="policies" aria-pressed="false">With policies</button>
            </div>
            <label class="mu-orbits-sort"><span class="sr-only">Sort</span>
                <select id="mu-orbits-sort">
                    <option value="newest">Sort: newest first</option>
                    <option value="oldest">Sort: oldest first</option>
                    <option value="name">Sort: name A to Z</option>
                    <option value="members">Sort: most members</option>
                </select>
            </label>
        </div>

        <div class="mu-orbits-sky" data-mu-orbits>
            @foreach ($groupRows as $muEntry)
                @php
                    $muGroup = $muEntry['model'];
                    $muPcs = $muMembers->get($muGroup->id, collect())->values();
                    $muOn = $muPcs->filter(fn ($m) => $m->on)->count();
                    $muShown = $muPcs->take($muCap);
                    $muMore = $muEntry['members'] - $muShown->count();
                    $muDots = [];
                    $muLeft = $muShown->all();
                    foreach ($muRings as $muRi => [$muR, $muFit, $muStart]) {
                        $muTake = array_splice($muLeft, 0, $muFit);
                        $muN = count($muTake);
                        foreach ($muTake as $muK => $muPc) {
                            $muA = deg2rad($muStart + 360 / max($muN, 1) * $muK);
                            $muDots[$muRi][] = ['x' => round(100 + $muR * cos($muA), 2), 'y' => round(100 + $muR * sin($muA), 2), 'pc' => $muPc];
                        }
                    }
                    $muSearch = mb_strtolower(trim($muGroup->name.' '.($muGroup->description ?? '')));
                @endphp
                <article class="mu-orbit" data-mu-orbit data-search="{{ $muSearch }}" data-name="{{ mb_strtolower($muGroup->name) }}" data-order="{{ $loop->index }}" data-members="{{ $muEntry['members'] }}" data-policies="{{ $muEntry['policies'] }}" data-alive="{{ $muOn > 0 ? 1 : 0 }}" style="--i: {{ $loop->index }}">
                    <a class="mu-orbit__system" href="{{ route('admin.groups.show', $muGroup->id) }}" tabindex="-1" aria-hidden="true">
                        <svg viewBox="0 0 200 200" focusable="false">
                            <circle class="mu-orbit__halo" cx="100" cy="100" r="44" />
                            @foreach ($muRings as $muRi => [$muR])
                                <circle class="mu-orbit__path" cx="100" cy="100" r="{{ $muR }}" pathLength="100" style="--r: {{ $muRi }}" />
                            @endforeach
                            @foreach ($muDots as $muRi => $muRing)
                                <g class="mu-orbit__ring mu-orbit__ring--{{ $muRi + 1 }}">
                                    @foreach ($muRing as $muDot)
                                        <circle class="mu-orbit__pc" cx="{{ $muDot['x'] }}" cy="{{ $muDot['y'] }}" r="{{ $muRi === 0 ? 4.6 : ($muRi === 1 ? 4 : 3.5) }}" data-on="{{ $muDot['pc']->on ? 1 : 0 }}" style="--s: {{ $loop->index + $muRi * 14 }}"><title>{{ $muDot['pc']->hostname }}</title></circle>
                                    @endforeach
                                </g>
                            @endforeach
                            <circle class="mu-orbit__core" cx="100" cy="100" r="34" />
                            <text class="mu-orbit__count" x="100" y="{{ $muMore > 0 ? 100 : 108 }}" text-anchor="middle" translate="no">{{ $muEntry['members'] }}</text>
                            @if ($muMore > 0)
                                <text class="mu-orbit__more" x="100" y="119" text-anchor="middle" translate="no">+{{ $muMore }}</text>
                            @endif
                        </svg>
                    </a>
                    <div class="mu-orbit__body">
                        <a class="mu-orbit__name" href="{{ route('admin.groups.show', $muGroup->id) }}" translate="no">{{ $muGroup->name }}</a>
                        @if ($muGroup->description)
                            <p class="mu-orbit__desc" translate="no" title="{{ $muGroup->description }}">{{ $muGroup->description }}</p>
                        @else
                            <p class="mu-orbit__desc mu-orbit__desc--none">No description</p>
                        @endif
                        <p class="mu-orbit__live">
                            @if ($muEntry['members'] > 0)
                                <span class="mu-orbits-dot" data-on="{{ $muOn > 0 ? 1 : 0 }}" aria-hidden="true"></span>
                                <strong translate="no">{{ $muOn }} / {{ $muEntry['members'] }}</strong> <span>PCs online</span>
                            @else
                                <span>No PCs yet</span>
                            @endif
                        </p>
                        @if ($muEntry['members'] > 0)
                            <span class="mu-orbit__bar" role="img" aria-label="{{ $muOn }} / {{ $muEntry['members'] }}" data-full="{{ $muOn === $muEntry['members'] ? 1 : 0 }}"><i style="width: {{ round($muOn / $muEntry['members'] * 100) }}%"></i></span>
                        @endif
                        <ul class="mu-orbit__moons">
                            <li data-n="{{ $muEntry['policies'] }}"><x-icon name="shield-check" :size="14" /> <strong translate="no">{{ $muEntry['policies'] }}</strong> <span>Policies</span></li>
                            <li data-n="{{ $muEntry['packages'] }}"><x-icon name="package" :size="14" /> <strong translate="no">{{ $muEntry['packages'] }}</strong> <span>Packages</span></li>
                        </ul>
                        <div class="mu-orbit__foot">
                            <a class="mu-orbit__open" href="{{ route('admin.groups.show', $muGroup->id) }}"><span>Open group</span> <x-icon name="arrow-right" :size="15" /></a>
                            <a class="mu-orbit__quick" href="{{ route('admin.groups.show', $muGroup->id) }}#pcs"><x-icon name="pencil" :size="14" /> <span>Manage members</span></a>
                            @if (($fleetOrbit ?? null) !== null && $muEntry['members'] > 0)
                                <button type="button" class="mu-orbit__quick mu-orbit__quick--icon" data-mu-orbit-focus="{{ $muGroup->id }}" aria-pressed="false" title="{{ \App\Support\Admin\UiText::t('Show on orbit') }}"><x-icon name="circle-dashed" :size="15" /><span class="sr-only">Show on orbit</span></button>
                            @endif
                            <span class="mu-orbit__when" translate="no" title="{{ \App\Support\Admin\UiText::t('Updated') }}">{{ $muGroup->updated_at?->isoFormat('YYYY-MM-DD') }}</span>
                            <details class="mu-orbit__menu" data-mu-orbit-menu>
                                <summary aria-label="{{ \App\Support\Admin\UiText::t('More actions') }}"><x-icon name="ellipsis-vertical" :size="17" /></summary>
                                <div class="mu-orbit__menu-list">
                                    <form method="POST" action="{{ route('admin.groups.delete', $muGroup->id) }}" data-confirm-message="{{ $muDeleteText->translatePlain('Delete group "'.$muGroup->name.'"? Members will be detached and cleanup jobs will be queued.', app()->getLocale())['text'] }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="is-danger"><x-icon name="trash-2" :size="15" /> <span>Delete</span></button>
                                    </form>
                                </div>
                            </details>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
        <p class="mu-orbits-none" data-mu-orbits-none hidden>No groups match your search</p>
    @else
        <div class="mu-orbits-empty">
            <svg class="mu-orbit__system mu-orbit__system--empty" viewBox="0 0 200 200" aria-hidden="true" focusable="false">
                @foreach ($muRings as $muRi => [$muR])
                    <circle class="mu-orbit__path" cx="100" cy="100" r="{{ $muR }}" pathLength="100" style="--r: {{ $muRi }}" />
                @endforeach
                <g class="mu-orbit__ring mu-orbit__ring--1"><circle class="mu-orbit__pc" cx="100" cy="46" r="4.6" data-on="1" /></g>
                <g class="mu-orbit__ring mu-orbit__ring--2"><circle class="mu-orbit__pc" cx="172" cy="100" r="4" data-on="0" /></g>
                <g class="mu-orbit__ring mu-orbit__ring--3"><circle class="mu-orbit__pc" cx="37" cy="164" r="3.5" data-on="1" /></g>
                <circle class="mu-orbit__core" cx="100" cy="100" r="34" />
            </svg>
            <div class="mu-orbits-empty__text">
                <h3>No groups yet</h3>
                <p>Put PCs in a group to give them policies, software and power schedules together.</p>
                <a class="mu-orbits-cta" href="{{ route('admin.groups.create-page') }}"><x-icon name="plus" :size="16" /> <span>Create First Group</span></a>
            </div>
        </div>
    @endif
</section>

<style>
    {{-- Orbits replace the classic header, number cards, tools and list; pagination stays. --}}
    html[data-ui="modern"] [data-groups-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-groups { display: grid !important; gap: 22px; margin-bottom: 16px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-desk-groups h2, html[data-ui="modern"] .mu-desk-groups h3 { margin: 0; color: #fff; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-desk-groups a:is(:link, :visited) { color: inherit; text-decoration: none; }

    {{-- Head: a big title, one line of glass chips, and Create --}}
    html[data-ui="modern"] .mu-orbits-head { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 14px 20px; align-items: end; padding: 6px 4px 0; animation: mu-orbits-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-orbits-head__title h2 { font-size: clamp(2.2rem, 3.6vw, 3.2rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.02; }
    html[data-ui="modern"] .mu-orbits-head__title p { margin: 8px 0 0; font-size: 15px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-orbits-chips { grid-column: 1 / -1; list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-orbits-chips li { display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 99px; font-size: 13px; color: var(--lg-text-2); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge); }
    html[data-ui="modern"] .mu-orbits-chips strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-orbits-dot { width: 8px; height: 8px; border-radius: 50%; flex: none; background: var(--lg-text-3); }
    html[data-ui="modern"] :is(.mu-orbits-chips li[data-on="1"], .mu-orbit__live) .mu-orbits-dot:not([data-on="0"]) { background: var(--lg-ok); animation: mu-orbits-beat 2.4s ease-in-out infinite; }
    @keyframes mu-orbits-beat { 50% { opacity: .45; } }
    html[data-ui="modern"] .mu-orbits-cta { display: inline-flex; align-items: center; gap: 8px; padding: 11px 22px; border-radius: 99px; font-size: 14.5px; font-weight: 600; color: var(--lg-on-light) !important; background: var(--lg-control-on); border: 0; box-shadow: 0 10px 26px rgba(0, 0, 0, .28); transition: transform .3s var(--lg-spring), filter .2s; }
    html[data-ui="modern"] .mu-orbits-cta:hover { transform: translateY(-2px) scale(1.03); filter: brightness(1.05); } html[data-ui="modern"] .mu-orbits-cta:active { transform: scale(.97); } html[data-ui="modern"] .mu-desk-groups :focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    {{-- Tools: search, filter capsules and sort on one slim line --}}
    html[data-ui="modern"] .mu-orbits-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; animation: mu-orbits-rise .6s cubic-bezier(.2, .8, .2, 1) backwards .08s; }
    html[data-ui="modern"] .mu-orbits-search { position: relative; flex: 1 1 280px; display: flex; align-items: center; }
    html[data-ui="modern"] .mu-orbits-search > .ds-icon { position: absolute; left: 15px; color: var(--lg-text-2); pointer-events: none; }
    html[data-ui="modern"] .mu-orbits-search input { width: 100%; height: 44px; padding: 0 16px 0 44px; border-radius: 99px; font-size: 14.5px; color: var(--lg-text); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge); outline: none; transition: border-color .2s; }
    html[data-ui="modern"] .mu-orbits-search input::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-orbits-search input:focus { border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-orbits-filter { display: inline-flex; flex-wrap: wrap; gap: 2px; padding: 3px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-control); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] .mu-orbits-filter button { padding: 7px 14px; border-radius: 99px; font-size: 13px; font-weight: 500; color: var(--lg-text-2); background: transparent; border: 0; cursor: pointer; transition: background .3s var(--lg-spring), color .2s, transform .2s; } html[data-ui="modern"] .mu-orbits-filter button:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-orbits-filter button:hover { color: var(--lg-text); }
    html[data-ui="modern"] .mu-orbits-filter button[aria-pressed="true"] { color: var(--lg-on-light); background: var(--lg-control-on); box-shadow: 0 2px 8px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .mu-orbits-sort select { height: 44px; padding: 0 34px 0 18px; border-radius: 99px; font-size: 13.5px; color: var(--lg-text); border: 1px solid var(--lg-border); background-color: var(--lg-control); }
    html[data-ui="modern"] .mu-orbits-sort select option { color: #111; }

    {{-- The sky: one card per group --}}
    html[data-ui="modern"] .mu-orbits-sky { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 430px), 1fr)); gap: 18px; }
    html[data-ui="modern"] .mu-orbit {
        position: relative; isolation: isolate; display: grid; grid-template-columns: 168px minmax(0, 1fr); gap: 18px; align-items: center; padding: 18px 22px 18px 16px; border-radius: var(--lg-r-xl);
        border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint);
        -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow);
        animation: mu-orbits-rise .7s var(--lg-spring) backwards; animation-delay: calc(.14s + var(--i, 0) * 80ms);
        transition: transform .4s var(--lg-spring), box-shadow .3s;
    }
    html[data-ui="modern"] .mu-orbit::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .mu-orbit[hidden] { display: none; }
    html[data-ui="modern"] .mu-orbit:hover { transform: translateY(-4px); }
    @keyframes mu-orbits-rise { from { opacity: 0; transform: translateY(16px); } }
    html[data-ui="modern"] .mu-orbit__system { display: block; width: 168px; height: 168px; }
    html[data-ui="modern"] .mu-orbit__system svg, html[data-ui="modern"] svg.mu-orbit__system { width: 100%; height: 100%; overflow: visible; }
    html[data-ui="modern"] .mu-orbit__path { fill: none; stroke: rgba(255, 255, 255, .2); stroke-width: 1; stroke-dasharray: 100; stroke-dashoffset: 100; animation: mu-orbits-draw 1.2s cubic-bezier(.5, 0, .2, 1) forwards; animation-delay: calc(.25s + var(--i, 0) * 80ms + var(--r, 0) * 160ms); }
    @keyframes mu-orbits-draw { to { stroke-dashoffset: 0; } }
    html[data-ui="modern"] .mu-orbit__ring { transform-box: view-box; transform-origin: 100px 100px; animation: mu-orbits-spin 90s linear infinite; }
    html[data-ui="modern"] .mu-orbit__ring--2 { animation-duration: 140s; animation-direction: reverse; }
    html[data-ui="modern"] .mu-orbit__ring--3 { animation-duration: 200s; }
    @keyframes mu-orbits-spin { to { transform: rotate(360deg); } }
    html[data-ui="modern"] .mu-orbit__pc { fill: rgba(255, 255, 255, .1); stroke: rgba(255, 255, 255, .45); stroke-width: 1; transform-box: fill-box; transform-origin: center;
        animation: mu-orbits-pop .45s cubic-bezier(.3, 1.6, .5, 1) backwards; animation-delay: calc(.6s + var(--i, 0) * 80ms + var(--s, 0) * 22ms); transition: transform .25s; }
    html[data-ui="modern"] .mu-orbit__pc[data-on="1"] { fill: #fff; stroke: #fff; filter: drop-shadow(0 0 3px rgba(255, 255, 255, .85)); }
    html[data-ui="modern"] .mu-orbit__pc:hover { transform: scale(1.7); }
    @keyframes mu-orbits-pop { from { opacity: 0; transform: scale(0); } }
    html[data-ui="modern"] .mu-orbit__halo { fill: rgba(255, 255, 255, .05); stroke: none; transform-box: fill-box; transform-origin: center; opacity: .5; }
    html[data-ui="modern"] .mu-orbit[data-alive="1"] .mu-orbit__halo { fill: rgba(255, 255, 255, .1); animation: mu-orbits-breathe 4s ease-in-out infinite; }
    @keyframes mu-orbits-breathe { 50% { transform: scale(1.22); opacity: .15; } }
    html[data-ui="modern"] .mu-orbit__core { fill: rgba(255, 255, 255, .14); stroke: rgba(255, 255, 255, .55); stroke-width: 1.2; transition: fill .3s; }
    html[data-ui="modern"] .mu-orbit:hover .mu-orbit__core { fill: rgba(255, 255, 255, .24); }
    html[data-ui="modern"] .mu-orbit__count { fill: #fff; font-size: 26px; font-weight: 700; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-orbit__more { fill: rgba(255, 255, 255, .7); font-size: 11px; }

    html[data-ui="modern"] .mu-orbit__body { display: grid; gap: 8px; min-width: 0; }
    html[data-ui="modern"] .mu-orbit__name { font-size: 1.4rem; font-weight: 800; letter-spacing: -.025em; color: var(--lg-text); line-height: 1.15; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-orbit__name:hover { text-decoration: underline; text-underline-offset: 4px; text-decoration-color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-orbit__desc { margin: -4px 0 0; font-size: 13.5px; color: var(--lg-text-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    html[data-ui="modern"] .mu-orbit__desc--none { font-style: italic; color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-orbit__live { display: flex; align-items: center; gap: 8px; margin: 0; font-size: 13.5px; color: rgba(255, 255, 255, .82); }
    html[data-ui="modern"] .mu-orbit__live strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-orbit__moons { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-orbit__moons li { display: inline-flex; align-items: center; gap: 6px; padding: 4px 11px; border-radius: 99px; font-size: 12.5px; color: var(--lg-text-2); background: var(--lg-control); }
    html[data-ui="modern"] .mu-orbit__moons li[data-n="0"] { opacity: .6; }
    html[data-ui="modern"] .mu-orbit__moons strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-orbit__foot { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 4px; } html[data-ui="modern"] .mu-orbit__bar { display: block; height: 5px; border-radius: 5px; background: var(--lg-control); overflow: hidden; } html[data-ui="modern"] .mu-orbit__bar i { display: block; height: 100%; border-radius: 5px; background: var(--lg-text-2); transform-origin: left; animation: mu-orbits-grow .9s var(--lg-spring) backwards .5s; } html[data-ui="modern"] .mu-orbit__bar[data-full="1"] i { background: var(--lg-ok); } @keyframes mu-orbits-grow { from { transform: scaleX(0); } }
    html[data-ui="modern"] .mu-orbit__open { display: inline-flex; align-items: center; gap: 7px; padding: 8px 16px; border-radius: 99px; font-size: 13.5px; font-weight: 600; color: var(--lg-on-light) !important; background: var(--lg-control-on); transition: gap .25s, transform .2s; } html[data-ui="modern"] .mu-orbit__quick { display: inline-flex; align-items: center; gap: 6px; padding: 8px 13px; border-radius: 99px; font-size: 13px; font-weight: 500; color: var(--lg-text) !important; background: var(--lg-control); border: 0; cursor: pointer; transition: background .2s, transform .2s; } html[data-ui="modern"] .mu-orbit__quick:hover, html[data-ui="modern"] .mu-orbit__quick[aria-pressed="true"] { background: rgba(255, 255, 255, .26); } html[data-ui="modern"] .mu-orbit__quick--icon { padding: 8px; } html[data-ui="modern"] .mu-orbit__open:active, html[data-ui="modern"] .mu-orbit__quick:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-orbit__open:hover { gap: 11px; }
    html[data-ui="modern"] .mu-orbit__when { margin-left: auto; font-size: 12px; color: var(--lg-text-3); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-orbit__menu { position: relative; }
    html[data-ui="modern"] .mu-orbit__menu > summary { list-style: none; display: grid; place-items: center; width: 34px; height: 34px; border-radius: 50%; cursor: pointer; color: var(--lg-text); background: var(--lg-control); }
    html[data-ui="modern"] .mu-orbit__menu > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .mu-orbit__menu > summary:hover, html[data-ui="modern"] .mu-orbit__menu[open] > summary { background: rgba(255, 255, 255, .18); }
    html[data-ui="modern"] .mu-orbit__menu-list { position: absolute; right: 0; bottom: calc(100% + 6px); z-index: 30; min-width: 190px; padding: 6px; border-radius: var(--lg-r-md); border: 1px solid var(--lg-border); background: var(--lg-fill), rgba(20, 20, 24, .86); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); animation: mu-orbits-menu .18s ease; }
    @keyframes mu-orbits-menu { from { opacity: 0; transform: translateY(6px) scale(.97); } }
    html[data-ui="modern"] .mu-orbit__menu-list :is(a, button) { display: flex; width: 100%; align-items: center; gap: 9px; padding: 8px 10px; border-radius: 9px; font-size: 13.5px; color: #fff; background: transparent; border: 0; text-align: left; cursor: pointer; }
    html[data-ui="modern"] .mu-orbit__menu-list :is(a, button):hover { background: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .mu-orbit__menu-list .is-danger { color: #fb7185; }
    html[data-ui="modern"] .mu-orbit__menu-list .is-danger:hover { background: rgba(251, 113, 133, .16); }
    html[data-ui="modern"] .mu-orbits-none { margin: 0; padding: 30px; text-align: center; font-size: 14px; color: rgba(255, 255, 255, .7); }

    {{-- Empty: one lonely system and a way to start --}}
    html[data-ui="modern"] .mu-orbits-empty { display: grid; grid-template-columns: 220px minmax(0, 1fr); gap: 28px; align-items: center; padding: 26px; border-radius: var(--lg-r-xl); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .mu-orbits-empty .mu-orbit__system { width: 220px; height: 220px; }
    html[data-ui="modern"] .mu-orbits-empty__text { display: grid; gap: 10px; justify-items: start; }
    html[data-ui="modern"] .mu-orbits-empty__text p { margin: 0; color: rgba(255, 255, 255, .72); font-size: 14px; }

    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-orbits-head { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-orbit { grid-template-columns: 112px minmax(0, 1fr); gap: 12px; padding: 12px; }
        html[data-ui="modern"] .mu-orbit__system { width: 112px; height: 112px; }
        html[data-ui="modern"] .mu-orbits-empty { grid-template-columns: minmax(0, 1fr); justify-items: center; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-groups, html[data-ui="modern"] .mu-desk-groups * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-orbit__path { stroke-dashoffset: 0; }
    }
</style>

<script>
    (function () {
        var sky = document.querySelector('[data-mu-orbits]');
        if (!sky) { return; }
        var cards = Array.prototype.slice.call(sky.querySelectorAll('[data-mu-orbit]'));
        var q = document.getElementById('mu-orbits-q'), sort = document.getElementById('mu-orbits-sort'), none = document.querySelector('[data-mu-orbits-none]');
        var filters = document.querySelectorAll('[data-mu-orbits-filter]'), filter = 'all';
        var num = function (el, key) { return parseInt(el.getAttribute('data-' + key) || '0', 10); };
        function apply() {
            var text = q ? q.value.trim().toLowerCase() : '', s = sort ? sort.value : 'newest', shown = 0;
            cards.forEach(function (c) {
                var ok = (text === '' || (c.getAttribute('data-search') || '').indexOf(text) !== -1)
                    && (filter === 'all' || (filter === 'members' && num(c, 'members') > 0) || (filter === 'empty' && num(c, 'members') === 0) || (filter === 'policies' && num(c, 'policies') > 0));
                c.hidden = !ok;
                if (ok) { shown++; }
            });
            cards.slice().sort(function (a, b) {
                if (s === 'oldest') { return num(b, 'order') - num(a, 'order'); }
                if (s === 'name') { return (a.getAttribute('data-name') || '').localeCompare(b.getAttribute('data-name') || ''); }
                if (s === 'members') { return num(b, 'members') - num(a, 'members') || num(a, 'order') - num(b, 'order'); }
                return num(a, 'order') - num(b, 'order');
            }).forEach(function (c) { sky.appendChild(c); });
            if (none) { none.hidden = shown !== 0; }
        }
        if (q) { q.addEventListener('input', apply); }
        if (sort) { sort.addEventListener('change', apply); }
        filters.forEach(function (b) {
            b.addEventListener('click', function () {
                filter = b.getAttribute('data-mu-orbits-filter');
                filters.forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
                apply();
            });
        });
        // Show on orbit: light this group on the Fleet orbit above and scroll to it.
        sky.addEventListener('click', function (e) {
            var b = e.target.closest('[data-mu-orbit-focus]');
            if (!b || !window.muFleetOrbitFocus) { return; }
            window.muFleetOrbitFocus(b.dataset.muOrbitFocus);
            var o = document.getElementById('fleet-orbit');
            if (o) { o.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' }); }
        });
        // One menu open at a time; a click elsewhere or Escape closes it.
        document.addEventListener('click', function (e) { sky.querySelectorAll('[data-mu-orbit-menu][open]').forEach(function (m) { if (!m.contains(e.target)) { m.removeAttribute('open'); } }); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { sky.querySelectorAll('[data-mu-orbit-menu][open]').forEach(function (m) { m.removeAttribute('open'); }); } });
    })();
</script>

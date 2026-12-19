{{--
    Modern view, Software and updates > Policy detail: "Rule sheet". The policy is an object: a hero with its state lamp, rule, reach and
    priority, an actions dock, a version rail (every version as a chip with its state), and a sticky section bar that follows the page.
    Included by admin/policy-detail.blade.php, so it reads that view's $policy, $versions, $rulesByVersion, $assignmentsByVersion,
    $userAssignmentsByVersion, $privilegedByVersion and the target names; no extra queries. Shown only in the modern view (.mu-only); there
    it replaces the classic header and number cards (data-pd-classic). Every form stays below, unchanged, and the dock only jumps to them
    (Save submits the settings form through its form attribute).
--}}
@php
    $muStatus = strtolower((string) ($policy->status ?? 'draft'));
    $muAssignAll = collect($assignmentsByVersion ?? [])->flatten(1);
    $muUserAll = collect($userAssignmentsByVersion ?? [])->flatten(1);
    $muGroupIds = $muAssignAll->where('target_type', 'group')->pluck('target_id')->unique()->values();
    $muDeviceIds = $muAssignAll->where('target_type', 'device')->pluck('target_id')->unique()->values();
    $muOtherN = $muAssignAll->whereNotIn('target_type', ['group', 'device'])->count() + $muUserAll->count();
    $muReachN = $muGroupIds->count() + $muDeviceIds->count() + $muOtherN;
    $muIdle = $muStatus === 'active' && $muReachN === 0;
    $muState = $muIdle ? 'idle' : ($muStatus === 'active' ? 'active' : ($muStatus === 'draft' ? 'draft' : 'retired'));
    $muStateLabel = $muIdle ? 'Active, reaches no PC' : ['active' => 'Active', 'draft' => 'Draft', 'retired' => 'Retired'][$muStatus] ?? ucfirst($muStatus);
    $muLatest = $versions->sortByDesc('version_number')->first();
    $muLatestRule = $muLatest ? (($rulesByVersion[$muLatest->id] ?? collect())->first()) : null;
    $muPush = $muAssignAll->max('updated_at');
    $muPush = $muPush ? \Illuminate\Support\Carbon::parse($muPush) : null;
    $muAnyPriv = collect($privilegedByVersion ?? [])->contains(fn ($d) => ! empty($d['privileged']));
    $muPriority = (int) ($policy->priority ?? 50);
    $muTargets = collect()
        ->merge($muGroupIds->map(fn ($id) => ['kind' => 'users', 'name' => $assignmentGroupNames[$id] ?? $id]))
        ->merge($muDeviceIds->map(fn ($id) => ['kind' => 'monitor', 'name' => $assignmentDeviceNames[$id] ?? $id]));
@endphp

<section class="mu-only mu-desk-pd" data-mu-desk="policy-detail" aria-label="Policy Detail">
    <header class="mu-pd-hero mu-lg">
        <a class="mu-pd-back" href="{{ route('admin.policies') }}"><x-icon name="arrow-left" :size="16" /> <span>Back to Policies</span></a>
        <div class="mu-pd-hero__top">
            <span class="mu-pd-hero__icon" aria-hidden="true"><x-icon name="scroll-text" :size="34" /></span>
            <div class="mu-pd-hero__who">
                <p class="mu-pd-state" data-state="{{ $muState }}"><span class="mu-pd-lamp" data-state="{{ $muState }}" aria-hidden="true"></span> <span>{{ $muStateLabel }}</span></p>
                <h2 translate="no">{{ $policy->name }}</h2>
                <p class="mu-pd-hero__meta">
                    <code translate="no">{{ $policy->slug }}</code>
                    <span aria-hidden="true">·</span>
                    <span {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($policy->category) !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($policy->category) }}</span>
                    @if ($muLatestRule)<span aria-hidden="true">·</span><span>{{ \App\Support\Admin\RuleTypeLabel::label($muLatestRule->rule_type) }}</span>@endif
                </p>
            </div>
        </div>

        <div class="mu-pd-dock" role="group" aria-label="{{ \App\Support\Admin\UiText::t('Actions') }}">
            <a class="mu-pd-btn mu-pd-btn--primary" href="#publish-version" data-mu-pd-jump><x-icon name="upload" :size="16" /> <span>Publish New Version</span></a>
            <button type="submit" class="mu-pd-btn" form="policy-settings-form"><x-icon name="save" :size="16" /> <span>Save Policy Changes</span></button>
            <a class="mu-pd-btn mu-pd-btn--quiet is-danger" href="#policy-danger" data-mu-pd-jump><x-icon name="trash-2" :size="16" /> <span>Delete Policy</span></a>
        </div>

        <dl class="mu-pd-facts">
            <div>
                <dt>Priority</dt>
                <dd translate="no">{{ $muPriority }}</dd>
                <span class="mu-pd-meter" role="img" aria-label="{{ $muPriority }} / 1000"><i style="width: {{ max(2, min(100, round($muPriority / 10))) }}%"></i></span>
            </div>
            <div><dt>Versions</dt><dd translate="no">{{ $versions->count() }}</dd></div>
            <div data-n="{{ $muGroupIds->count() }}"><dt>Groups</dt><dd translate="no">{{ $muGroupIds->count() }}</dd></div>
            <div data-n="{{ $muDeviceIds->count() }}"><dt>PCs</dt><dd translate="no">{{ $muDeviceIds->count() }}</dd></div>
            @if ($muOtherN > 0)<div><dt>People and OUs</dt><dd translate="no">{{ $muOtherN }}</dd></div>@endif
            <div class="mu-pd-facts__when">
                <dt>{{ $muPush ? 'Last pushed' : 'Never pushed' }}</dt>
                <dd translate="no" @if ($muPush) title="{{ $muPush->isoFormat('YYYY-MM-DD HH:mm') }}" @endif>{{ $muPush ? $muPush->diffForHumans() : '-' }}</dd>
            </div>
            @if ($muAnyPriv)<div class="mu-pd-facts__priv"><dt>Privileged (runs as SYSTEM)</dt><dd><x-icon name="shield-alert" :size="20" /></dd></div>@endif
        </dl>

        @if ($muTargets->isNotEmpty())
            <ul class="mu-pd-targets" aria-label="{{ \App\Support\Admin\UiText::t('Assigned to') }}">
                @foreach ($muTargets->take(8) as $muT)
                    <li><x-icon :name="$muT['kind']" :size="13" /> <span translate="no">{{ $muT['name'] }}</span></li>
                @endforeach
                @if ($muTargets->count() > 8)<li class="mu-pd-targets__more" translate="no">+{{ $muTargets->count() - 8 }}</li>@endif
            </ul>
        @elseif ($versions->isNotEmpty())
            <p class="mu-pd-warn"><x-icon name="triangle-alert" :size="15" /> <span>Not assigned yet</span></p>
        @endif
    </header>

    <nav class="mu-pd-bar" aria-label="{{ \App\Support\Admin\UiText::t('Sections') }}">
        <div class="mu-pd-seg" role="group">
            <a href="#policy-settings" data-mu-pd-nav="policy-settings"><span>Settings</span></a>
            <a href="#publish-version" data-mu-pd-nav="publish-version"><span>Publish</span></a>
            <a href="#policy-versions" data-mu-pd-nav="policy-versions"><span>Versions</span> <em translate="no">{{ $versions->count() }}</em></a>
            <a href="#policy-danger" data-mu-pd-nav="policy-danger"><span>Danger zone</span></a>
        </div>
    </nav>

    <section class="mu-pd-rail" aria-label="Versions">
        @forelse ($versions as $muV)
            @php
                $muVc = ($assignmentsByVersion[$muV->id] ?? collect())->count() + ($userAssignmentsByVersion[$muV->id] ?? collect())->count();
                $muVp = $privilegedByVersion[$muV->id] ?? [];
                $muVr = ($rulesByVersion[$muV->id] ?? collect())->first();
            @endphp
            <a class="mu-pd-ver" href="#policy-version-{{ $muV->version_number }}" data-mu-pd-version="{{ $muV->version_number }}" data-status="{{ $muV->status }}" style="--i: {{ $loop->index }}">
                <span class="mu-pd-ver__dot" data-status="{{ $muV->status }}" aria-hidden="true"></span>
                <strong translate="no">v{{ $muV->version_number }}</strong>
                <span class="mu-pd-ver__st">{{ ['active' => 'Active', 'draft' => 'Draft', 'retired' => 'Retired'][$muV->status] ?? ucfirst((string) $muV->status) }}</span>
                @if ($muVr)<span class="mu-pd-ver__rule">{{ \App\Support\Admin\RuleTypeLabel::label($muVr->rule_type) }}</span>@endif
                <span class="mu-pd-ver__n"><x-icon name="users" :size="12" /> <span translate="no">{{ $muVc }}</span></span>
                @if (! empty($muVp['privileged']))<x-icon name="shield-alert" :size="13" class="mu-pd-ver__priv" />@endif
            </a>
        @empty
            <p class="mu-pd-rail__none"><x-icon name="history" :size="16" /> <span>No versions yet.</span> <a href="#publish-version" data-mu-pd-jump>Publish New Version</a></p>
        @endforelse
    </section>
</section>

<style>
    html[data-ui="modern"] [data-pd-classic] { display: none !important; }
    html[data-ui="modern"] #policy-settings, html[data-ui="modern"] #publish-version, html[data-ui="modern"] #policy-versions, html[data-ui="modern"] #policy-danger, html[data-ui="modern"] [data-policy-version] { scroll-margin-top: 175px; }

    html[data-ui="modern"] .mu-only.mu-desk-pd { display: contents !important; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-desk-pd h2 { margin: 0; color: #fff; font-size: clamp(2rem, 3.6vw, 3.1rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.04; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-desk-pd a:is(:link, :visited) { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mu-desk-pd :focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] body.admin-layout-shell .ds-page .mu-desk-pd :not(pre) > code { padding: 0; background: none; border: 0; box-shadow: none; font: 12.5px/1.3 ui-monospace, Consolas, monospace; color: var(--lg-text-3); overflow-wrap: anywhere; }

    {{-- Hero --}}
    html[data-ui="modern"] .mu-pd-hero { position: relative; display: grid; gap: 16px; margin-bottom: 16px; padding: 22px 26px 24px; border-radius: var(--lg-r-xl); animation: mu-pd-rise .65s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-pd-back { justify-self: start; display: inline-flex; align-items: center; gap: 6px; font-size: 13.5px; font-weight: 500; color: var(--lg-text-2) !important; transition: color .2s, gap .2s; }
    html[data-ui="modern"] .mu-pd-back:hover { color: #fff !important; gap: 9px; }
    html[data-ui="modern"] .mu-pd-hero__top { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 20px; align-items: center; }
    html[data-ui="modern"] .mu-pd-hero__icon { display: grid; place-items: center; width: 76px; height: 76px; border-radius: 24px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); }
    html[data-ui="modern"] .mu-pd-hero__who { display: grid; gap: 6px; min-width: 0; }
    html[data-ui="modern"] .mu-pd-hero__meta { margin: 0; display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pd-state { margin: 0; display: inline-flex; align-items: center; gap: 8px; font-size: 12.5px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pd-state[data-state="idle"] { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-pd-lamp { width: 10px; height: 10px; flex: none; border-radius: 50%; border: 1.5px solid var(--lg-text-3); }
    html[data-ui="modern"] .mu-pd-lamp[data-state="active"] { border-color: var(--lg-ok); background: var(--lg-ok); animation: mu-pd-beat 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-pd-lamp[data-state="idle"] { border-color: var(--lg-warn); background: var(--lg-warn); }
    html[data-ui="modern"] .mu-pd-lamp[data-state="retired"] { border-color: var(--lg-text-3); background: var(--lg-text-3); }
    @keyframes mu-pd-beat { 50% { opacity: .45; } }
    @keyframes mu-pd-rise { from { opacity: 0; transform: translateY(18px) scale(.985); } }

    {{-- Dock --}}
    html[data-ui="modern"] .mu-pd-dock { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-pd-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 10px 18px; border-radius: 99px; font: 600 13.5px/1.2 var(--lg-font); color: var(--lg-text) !important; background: var(--lg-control); border: 0; cursor: pointer; transition: transform .3s var(--lg-spring), background .2s, filter .2s; }
    html[data-ui="modern"] .mu-pd-btn:hover { background: rgba(255, 255, 255, .26); transform: translateY(-1px); }
    html[data-ui="modern"] .mu-pd-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-pd-btn--primary { color: var(--lg-on-light) !important; background: var(--lg-control-on); box-shadow: 0 8px 22px rgba(0, 0, 0, .26); }
    html[data-ui="modern"] .mu-pd-btn--primary:hover { background: var(--lg-control-on); filter: brightness(1.06); }
    html[data-ui="modern"] .mu-pd-btn--quiet { margin-left: auto; background: transparent; box-shadow: inset 0 0 0 1px var(--lg-border); }
    html[data-ui="modern"] .mu-pd-btn.is-danger:hover { color: var(--lg-bad) !important; background: rgba(251, 113, 133, .14); }

    {{-- Facts --}}
    html[data-ui="modern"] .mu-pd-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)); margin: 0; border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); background: rgba(255, 255, 255, .05); overflow: hidden; }
    html[data-ui="modern"] .mu-pd-facts > div { display: grid; align-content: center; gap: 3px; padding: 13px 16px; }
    html[data-ui="modern"] .mu-pd-facts > div + div { border-left: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pd-facts dt { grid-row: 2; font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pd-facts dd { grid-row: 1; margin: 0; font-size: 1.7rem; font-weight: 800; line-height: 1; letter-spacing: -.03em; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pd-facts > div[data-n="0"] dd { color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pd-facts__when dd { font-size: 1.05rem; padding-top: 6px; letter-spacing: -.01em; }
    html[data-ui="modern"] .mu-pd-facts__priv dd { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-pd-meter { grid-row: 3; display: block; height: 4px; border-radius: 4px; background: var(--lg-control); overflow: hidden; }
    html[data-ui="modern"] .mu-pd-meter i { display: block; height: 100%; border-radius: 4px; background: var(--lg-text-2); transform-origin: left; animation: mu-pd-grow .9s var(--lg-spring) backwards .4s; }
    @keyframes mu-pd-grow { from { transform: scaleX(0); } }
    html[data-ui="modern"] .mu-pd-targets { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-pd-targets li { display: inline-flex; align-items: center; gap: 6px; padding: 4px 11px; border-radius: 99px; font-size: 12.5px; color: var(--lg-text-2); background: var(--lg-control); }
    html[data-ui="modern"] .mu-pd-warn { margin: 0; display: inline-flex; align-items: center; gap: 7px; font-size: 13.5px; color: var(--lg-warn); }

    {{-- Sticky section bar --}}
    html[data-ui="modern"] .mu-pd-bar { position: sticky; top: 94px; z-index: 20; width: fit-content; max-width: 100%; margin-bottom: 14px; animation: mu-pd-rise .6s var(--lg-spring) backwards .1s; }
    html[data-ui="modern"] .mu-pd-seg { display: inline-flex; flex-wrap: wrap; gap: 2px; padding: 4px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-fill), rgba(20, 20, 26, .94); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .mu-pd-seg a { display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; border-radius: 99px; font-size: 13.5px; font-weight: 500; color: var(--lg-text-2) !important; transition: background .3s var(--lg-spring), color .2s, transform .2s; }
    html[data-ui="modern"] .mu-pd-seg a em { font-style: normal; font-size: 12px; opacity: .7; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pd-seg a:hover { color: #fff !important; }
    html[data-ui="modern"] .mu-pd-seg a:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-pd-seg a[aria-current="true"] { color: var(--lg-on-light) !important; background: var(--lg-control-on); box-shadow: 0 2px 8px rgba(0, 0, 0, .25); }

    {{-- Version rail --}}
    html[data-ui="modern"] .mu-pd-rail { display: flex; gap: 10px; margin-bottom: 14px; overflow-x: auto; padding: 4px 2px 8px; scrollbar-width: thin; }
    html[data-ui="modern"] .mu-pd-ver { flex: none; display: inline-flex; align-items: center; gap: 8px; padding: 10px 16px; border-radius: 99px; font-size: 13px; color: var(--lg-text-2) !important; border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge); animation: mu-pd-rise .6s var(--lg-spring) backwards; animation-delay: calc(.15s + var(--i, 0) * 60ms); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .mu-pd-ver:hover { transform: translateY(-2px); }
    html[data-ui="modern"] .mu-pd-ver:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-pd-ver strong { color: #fff; font-size: 14px; }
    html[data-ui="modern"] .mu-pd-ver__dot { width: 8px; height: 8px; border-radius: 50%; border: 1.5px solid var(--lg-text-3); }
    html[data-ui="modern"] .mu-pd-ver__dot[data-status="active"] { border-color: var(--lg-ok); background: var(--lg-ok); }
    html[data-ui="modern"] .mu-pd-ver__dot[data-status="retired"] { background: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pd-ver__rule { color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pd-ver__n { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 99px; background: var(--lg-control); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pd-ver .mu-pd-ver__priv { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-pd-ver.is-flash { animation: mu-pd-flash 1.2s ease; }
    @keyframes mu-pd-flash { 30% { background: rgba(255, 255, 255, .3); } }
    html[data-ui="modern"] .mu-pd-rail__none { margin: 0; display: inline-flex; align-items: center; gap: 8px; font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pd-rail__none a { color: #fff !important; text-decoration: underline !important; text-underline-offset: 3px; }

    {{-- The version cards and settings below pick the same rail: a flash when you arrive --}}
    html[data-ui="modern"] [data-policy-version].mu-pd-arrive { animation: mu-pd-arrive 1.4s ease; }
    @keyframes mu-pd-arrive { 25% { box-shadow: 0 0 0 3px rgba(255, 255, 255, .55); } }

    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-pd-hero { padding: 18px 16px 20px; }
        html[data-ui="modern"] .mu-pd-hero__top { grid-template-columns: minmax(0, 1fr); gap: 12px; }
        html[data-ui="modern"] .mu-pd-hero__icon { width: 56px; height: 56px; border-radius: 18px; }
        html[data-ui="modern"] .mu-pd-btn--quiet { margin-left: 0; }
        html[data-ui="modern"] .mu-pd-dock .mu-pd-btn { flex: 1 1 100%; }
        html[data-ui="modern"] .mu-pd-facts > div + div { border-left: 0; }
        html[data-ui="modern"] .mu-pd-bar { width: auto; }
        html[data-ui="modern"] .mu-pd-seg { display: flex; width: 100%; overflow-x: auto; flex-wrap: nowrap; }
        html[data-ui="modern"] .mu-pd-seg a { flex: none; padding: 8px 12px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-pd, html[data-ui="modern"] .mu-desk-pd *, html[data-ui="modern"] [data-policy-version].mu-pd-arrive { animation: none !important; transition: none !important; }
    }
</style>

<script>
    // The settings, publish and version blocks come after this partial in the page, so wait until it is parsed.
    function muPolicyObject() {
        var root = document.querySelector('.mu-desk-pd');
        if (!root) { return; }
        var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        function go(el) { if (el) { el.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' }); } }
        // A version chip opens that version's card and scrolls to it.
        root.querySelectorAll('[data-mu-pd-version]').forEach(function (chip) {
            chip.addEventListener('click', function (e) {
                var card = document.getElementById('policy-version-' + chip.getAttribute('data-mu-pd-version'));
                if (!card) { return; }
                e.preventDefault();
                var d = card.querySelector('details');
                if (d) { d.open = true; }
                go(card);
                card.classList.remove('mu-pd-arrive'); void card.offsetWidth; card.classList.add('mu-pd-arrive');
            });
        });
        root.querySelectorAll('[data-mu-pd-jump], .mu-pd-seg a').forEach(function (a) {
            a.addEventListener('click', function (e) {
                var id = (a.getAttribute('href') || '').replace('#', '');
                var el = id ? document.getElementById(id) : null;
                if (!el) { return; }
                e.preventDefault();
                go(el);
            });
        });
        // The section bar follows the page: the section nearest the top is the current one.
        var links = {};
        root.querySelectorAll('[data-mu-pd-nav]').forEach(function (a) { links[a.getAttribute('data-mu-pd-nav')] = a; });
        var targets = Object.keys(links).map(function (id) { return document.getElementById(id); }).filter(Boolean);
        function mark(id) { Object.keys(links).forEach(function (k) { if (k === id) { links[k].setAttribute('aria-current', 'true'); } else { links[k].removeAttribute('aria-current'); } }); }
        if (targets.length) {
            // The current section is the last one whose top has passed under the section bar (the scroll box may be the page or the main area).
            var ticking = false;
            function spy() {
                ticking = false;
                var cur = targets[0].id;
                targets.forEach(function (t) { if (t.getBoundingClientRect().top <= 190) { cur = t.id; } });
                mark(cur);
            }
            document.addEventListener('scroll', function () { if (!ticking) { ticking = true; window.requestAnimationFrame(spy); } }, { passive: true, capture: true });
            spy();
        }
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', muPolicyObject); } else { muPolicyObject(); }
</script>

{{--
    Modern view, Software and updates > Policies: "Rules deck". Every policy is a rule card stacked in a deck: a state lamp tab (active, draft,
    retired, or active but reaching no PC), the rule type, a scope row (groups, PCs, versions) and when it last went out. Included by
    admin/policies.blade.php, so it reads that view's $policies (this page), $versionsByPolicy, $assignedByPolicy, $privilegedPolicyIds,
    $totals, plus $lastPushByPolicy and $ruleTypeByPolicy (one bounded read each for this page). Shown only in the modern view (.mu-only);
    there it replaces the classic header, number cards and list (data-pol-classic). Create-a-policy and pagination stay below it.
--}}
@php
    $muStatusLabel = ['active' => 'Active', 'draft' => 'Draft', 'retired' => 'Retired', 'disabled' => 'Disabled', 'archived' => 'Archived'];
    $muRows = $policies->getCollection()->map(function ($p) use ($versionsByPolicy, $assignedByPolicy, $lastPushByPolicy, $ruleTypeByPolicy, $privilegedPolicyIds, $areaOf) {
        $status = strtolower((string) ($p->status ?? 'draft'));
        $reach = $assignedByPolicy[$p->id] ?? ['groups' => 0, 'devices' => 0];
        $assigned = ($reach['groups'] + $reach['devices']) > 0;
        $push = $lastPushByPolicy[$p->id] ?? null;

        return [
            'p' => $p,
            'status' => $status,
            'reach' => $reach,
            'assigned' => $assigned,
            'idle' => $status === 'active' && ! $assigned,
            'versions' => ($versionsByPolicy[$p->id] ?? collect())->count(),
            'rule' => $ruleTypeByPolicy[$p->id] ?? null,
            'priv' => isset($privilegedPolicyIds[$p->id]),
            'area' => $areaOf($p->category),
            'push' => $push ? \Illuminate\Support\Carbon::parse($push) : null,
        ];
    });
    $muCount = fn (string $key) => $muRows->filter(fn ($r) => match ($key) {
        'all' => true, 'idle' => $r['idle'], default => $r['status'] === $key,
    })->count();
@endphp

<section class="mu-only mu-desk-pol" data-mu-desk="policies" aria-label="Policies">
    <header class="mu-pol-head">
        <div class="mu-pol-head__title">
            <h2>Policies</h2>
            <p>Each policy is a rule card: its state, who it reaches and when it last went out.</p>
        </div>
        <div class="mu-pol-head__actions">
            <a class="mu-pol-btn" href="{{ route('admin.catalog') }}"><x-icon name="layers" :size="16" /> <span>Preset library</span></a>
            <a class="mu-pol-btn mu-pol-btn--primary" href="#create-policy" data-jump-create><x-icon name="plus" :size="16" /> <span>New policy</span></a>
        </div>
        <ul class="mu-pol-tally" aria-label="Policy summary">
            <li><strong translate="no">{{ $totals['all'] }}</strong> <span>Policies</span></li>
            <li data-on="{{ $totals['active'] > 0 ? 1 : 0 }}"><span class="mu-pol-lamp" data-state="active" aria-hidden="true"></span> <strong translate="no">{{ $totals['active'] }}</strong> <span>Active</span></li>
            <li><strong translate="no">{{ $totals['assigned'] }}</strong> <span>Assigned</span></li>
            <li data-warn="{{ $totals['privileged'] > 0 ? 1 : 0 }}"><x-icon name="shield-alert" :size="14" /> <strong translate="no">{{ $totals['privileged'] }}</strong> <span>Privileged</span></li>
        </ul>
    </header>

    @if ($policies->total() > 0)
        <div class="mu-pol-tools">
            <label class="mu-pol-search"><x-icon name="search" :size="17" /><span class="sr-only">Search policies</span><input id="mu-pol-q" type="search" placeholder="Search name, slug, category" autocomplete="off" /></label>
            <div class="mu-pol-seg" role="group" aria-label="{{ \App\Support\Admin\UiText::t('Show policies by status') }}">
                <button type="button" data-mu-pol-filter="all" aria-pressed="true"><span>All</span> <em translate="no">{{ $muCount('all') }}</em></button>
                <button type="button" data-mu-pol-filter="active" aria-pressed="false"><span>Active</span> <em translate="no">{{ $muCount('active') }}</em></button>
                <button type="button" data-mu-pol-filter="draft" aria-pressed="false"><span>Draft</span> <em translate="no">{{ $muCount('draft') }}</em></button>
                <button type="button" data-mu-pol-filter="retired" aria-pressed="false"><span>Retired</span> <em translate="no">{{ $muCount('retired') }}</em></button>
                <button type="button" data-mu-pol-filter="idle" aria-pressed="false"><span>Reaches no PC</span> <em translate="no">{{ $muCount('idle') }}</em></button>
            </div>
            <label class="mu-pol-sort"><span class="sr-only">Sort</span>
                <select id="mu-pol-sort">
                    <option value="updated">Sort: recently updated</option>
                    <option value="name">Sort: name A to Z</option>
                    <option value="priority">Sort: highest priority</option>
                    <option value="reach">Sort: widest reach</option>
                </select>
            </label>
            <span class="mu-pol-count" id="mu-pol-count" aria-live="polite" data-total="{{ $policies->total() }}" data-page="{{ $policies->count() }}"><span data-mu-pol-count-all>{{ $policies->total() }} total</span><span data-mu-pol-count-some hidden>{{ $policies->count() }} of {{ $policies->total() }} shown</span></span>
        </div>

        <div class="mu-pol-deck" data-mu-pol-deck>
            @foreach ($muRows as $muRow)
                @php
                    $muP = $muRow['p'];
                    $muState = $muRow['idle'] ? 'idle' : ($muRow['status'] === 'active' ? 'active' : ($muRow['status'] === 'draft' ? 'draft' : 'retired'));
                    $muReachN = $muRow['reach']['groups'] + $muRow['reach']['devices'];
                @endphp
                <article class="mu-pol" data-mu-pol data-status="{{ $muRow['status'] }}" data-idle="{{ $muRow['idle'] ? 1 : 0 }}" data-search="{{ mb_strtolower(trim($muP->name.' '.$muP->slug.' '.$muP->category)) }}" data-name="{{ mb_strtolower($muP->name) }}" data-priority="{{ (int) ($muP->priority ?? 50) }}" data-reach="{{ $muReachN }}" data-order="{{ $loop->index }}" style="--i: {{ $loop->index }}">
                    <div class="mu-pol__tab">
                        <span class="mu-pol-lamp" data-state="{{ $muState }}" aria-hidden="true"></span>
                        <span class="mu-pol__state" data-state="{{ $muState }}">{{ $muRow['idle'] ? 'Active, reaches no PC' : ($muStatusLabel[$muRow['status']] ?? ucfirst($muRow['status'])) }}</span>
                        @if ($muRow['priv'])
                            <span class="mu-pol__priv" title="{{ \App\Support\Admin\UiText::t('Privileged (runs as SYSTEM)') }}"><x-icon name="shield-alert" :size="13" /> <span>SYSTEM</span></span>
                        @endif
                        <span class="mu-pol__prio" title="{{ \App\Support\Admin\UiText::t('Priority') }}"><span>Priority</span> <strong translate="no">{{ (int) ($muP->priority ?? 50) }}</strong></span>
                    </div>
                    <div class="mu-pol__main">
                        <span class="mu-pol__icon" aria-hidden="true"><x-icon :name="$areas[$muRow['area']]['icon']" :size="22" /></span>
                        <div class="mu-pol__who">
                            <a class="mu-pol__name" href="{{ route('admin.policies.show', $muP->id) }}" translate="no">{{ $muP->name }}</a>
                            <p class="mu-pol__rule">
                                @if ($muRow['rule'])<span>{{ \App\Support\Admin\RuleTypeLabel::label($muRow['rule']) }}</span><span aria-hidden="true">·</span>@endif
                                <span {!! \App\Support\Admin\PolicyCategoryLabel::translateAttribute($muP->category) !!}>{{ \App\Support\Admin\PolicyCategoryLabel::label($muP->category) }}</span>
                            </p>
                            <p class="mu-pol__slug" translate="no">{{ $muP->slug }}</p>
                        </div>
                    </div>
                    <dl class="mu-pol__scope">
                        <div data-n="{{ $muRow['reach']['groups'] }}"><dt>{{ $muRow['reach']['groups'] === 1 ? 'group' : 'groups' }}</dt><dd translate="no">{{ $muRow['reach']['groups'] }}</dd></div>
                        <div data-n="{{ $muRow['reach']['devices'] }}"><dt>PCs</dt><dd translate="no">{{ $muRow['reach']['devices'] }}</dd></div>
                        <div data-n="{{ $muRow['versions'] }}"><dt>{{ $muRow['versions'] === 1 ? 'version' : 'versions' }}</dt><dd translate="no">{{ $muRow['versions'] }}</dd></div>
                    </dl>
                    @if ($muReachN === 0)
                        <p class="mu-pol__when"><span class="mu-pol__never"><x-icon name="triangle-alert" :size="13" /> <span>Not assigned yet</span></span></p>
                    @endif
                    <p class="mu-pol__when">
                        @if ($muRow['push'])
                            <span><x-icon name="send" :size="13" /> <span>Last pushed</span> <time datetime="{{ $muRow['push']->toIso8601String() }}" title="{{ $muRow['push']->isoFormat('YYYY-MM-DD HH:mm') }}" translate="no">{{ $muRow['push']->diffForHumans() }}</time></span>
                        @else
                            <span class="mu-pol__never"><x-icon name="send" :size="13" /> <span>Never pushed</span></span>
                        @endif
                        <span><span>Updated:</span> <time translate="no" title="{{ $muP->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}">{{ $muP->updated_at?->diffForHumans() }}</time></span>
                    </p>
                    <div class="mu-pol__foot">
                        <a class="mu-pol-btn mu-pol-btn--primary" href="{{ route('admin.policies.show', $muP->id) }}"><span>Open</span> <x-icon name="arrow-right" :size="15" /></a>
                        @if (! $muRow['assigned'])
                            <a class="mu-pol-btn" href="{{ route('admin.policies.show', $muP->id) }}#policy-versions"><x-icon name="users" :size="15" /> <span>Assign</span></a>
                        @endif
                        <form method="POST" action="{{ route('admin.policies.delete', $muP->id) }}" data-confirm-delete="{{ $muP->name }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="mu-pol-btn mu-pol-btn--icon is-danger" title="{{ \App\Support\Admin\UiText::t('Delete') }}" aria-label="{{ \App\Support\Admin\UiText::t('Delete') }}"><x-icon name="trash-2" :size="16" /></button>
                        </form>
                    </div>
                </article>
            @endforeach
        </div>
        <p class="mu-pol-none" data-mu-pol-none hidden role="status">No policies match this search.</p>
    @else
        <div class="mu-pol-empty">
            <div class="mu-pol-empty__stack" aria-hidden="true"><i></i><i></i><i><x-icon name="scroll-text" :size="30" /></i></div>
            <div class="mu-pol-empty__text">
                <h3>No policies yet.</h3>
                <p>Pick a preset below and create your first policy.</p>
                <a class="mu-pol-btn mu-pol-btn--primary" href="#create-policy" data-jump-create><x-icon name="plus" :size="16" /> <span>New policy</span></a>
            </div>
        </div>
    @endif
</section>

<style>
    {{-- The deck replaces the classic header, number cards and list; the create card and pagination stay. --}}
    html[data-ui="modern"] [data-pol-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-pol { display: grid !important; gap: 20px; margin-bottom: 18px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-desk-pol h2, html[data-ui="modern"] .mu-desk-pol h3 { margin: 0; color: #fff; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-desk-pol a:is(:link, :visited) { color: inherit; text-decoration: none; }
    html[data-ui="modern"] .mu-desk-pol :focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-pol-head { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 14px 20px; align-items: end; padding: 6px 4px 0; animation: mu-pol-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    html[data-ui="modern"] .mu-pol-head__title h2 { font-size: clamp(2.2rem, 3.6vw, 3.2rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.02; }
    html[data-ui="modern"] .mu-pol-head__title p { margin: 8px 0 0; font-size: 15px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pol-head__actions { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-pol-tally { grid-column: 1 / -1; list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-pol-tally li { display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 99px; font-size: 13px; color: var(--lg-text-2); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge); }
    html[data-ui="modern"] .mu-pol-tally strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pol-tally li[data-warn="1"] .ds-icon { color: var(--lg-warn); }
    @keyframes mu-pol-rise { from { opacity: 0; transform: translateY(16px); } }

    {{-- Buttons: capsule, press feedback --}}
    html[data-ui="modern"] .mu-pol-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 9px 17px; border-radius: 99px; font: 600 13.5px/1.2 var(--lg-font); color: var(--lg-text) !important; background: var(--lg-control); border: 0; cursor: pointer; transition: transform .3s var(--lg-spring), background .2s, gap .25s, filter .2s; }
    html[data-ui="modern"] .mu-pol-btn:hover { background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .mu-pol-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-pol-btn--primary { color: var(--lg-on-light) !important; background: var(--lg-control-on); box-shadow: 0 8px 22px rgba(0, 0, 0, .26); }
    html[data-ui="modern"] .mu-pol-btn--primary:hover { background: var(--lg-control-on); filter: brightness(1.06); gap: 10px; }
    html[data-ui="modern"] .mu-pol-btn--icon { padding: 9px; }
    html[data-ui="modern"] .mu-pol-btn.is-danger:hover { color: var(--lg-bad) !important; background: rgba(251, 113, 133, .16); }

    {{-- Tools --}}
    html[data-ui="modern"] .mu-pol-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; animation: mu-pol-rise .6s cubic-bezier(.2, .8, .2, 1) backwards .08s; }
    html[data-ui="modern"] .mu-pol-search { position: relative; flex: 1 1 260px; display: flex; align-items: center; }
    html[data-ui="modern"] .mu-pol-search > .ds-icon { position: absolute; left: 15px; color: var(--lg-text-2); pointer-events: none; }
    html[data-ui="modern"] .mu-pol-search input { width: 100%; height: 44px; padding: 0 16px 0 44px; border-radius: 99px; font-size: 14.5px; color: var(--lg-text); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge); outline: none; transition: border-color .2s; }
    html[data-ui="modern"] .mu-pol-search input::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pol-search input:focus { border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .mu-pol-seg { display: inline-flex; flex-wrap: wrap; gap: 2px; padding: 3px; border-radius: 99px; border: 1px solid var(--lg-border); background: var(--lg-control); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] .mu-pol-seg button { display: inline-flex; align-items: center; gap: 6px; padding: 7px 13px; border-radius: 99px; font-size: 13px; font-weight: 500; color: var(--lg-text-2); background: transparent; border: 0; cursor: pointer; transition: background .3s var(--lg-spring), color .2s, transform .2s; }
    html[data-ui="modern"] .mu-pol-seg button em { font-style: normal; font-size: 11.5px; font-variant-numeric: tabular-nums; opacity: .7; }
    html[data-ui="modern"] .mu-pol-seg button:hover { color: var(--lg-text); }
    html[data-ui="modern"] .mu-pol-seg button:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-pol-seg button[aria-pressed="true"] { color: var(--lg-on-light); background: var(--lg-control-on); box-shadow: 0 2px 8px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .mu-pol-sort select { height: 44px; padding: 0 34px 0 18px; border-radius: 99px; font-size: 13.5px; color: var(--lg-text); border: 1px solid var(--lg-border); background-color: var(--lg-control); }
    html[data-ui="modern"] .mu-pol-sort select option { color: #111; }
    html[data-ui="modern"] .mu-pol-count { margin-left: auto; font-size: 12.5px; color: var(--lg-text-3); font-variant-numeric: tabular-nums; }

    {{-- Lamp: the state, the only color on the card --}}
    html[data-ui="modern"] .mu-pol-lamp { width: 9px; height: 9px; flex: none; border-radius: 50%; border: 1.5px solid var(--lg-text-3); background: transparent; }
    html[data-ui="modern"] .mu-pol-lamp[data-state="active"] { border-color: var(--lg-ok); background: var(--lg-ok); animation: mu-pol-beat 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-pol-lamp[data-state="idle"] { border-color: var(--lg-warn); background: var(--lg-warn); }
    html[data-ui="modern"] .mu-pol-lamp[data-state="retired"] { border-color: var(--lg-text-3); background: var(--lg-text-3); }
    @keyframes mu-pol-beat { 50% { opacity: .45; } }

    {{-- The deck --}}
    html[data-ui="modern"] .mu-pol-deck { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 340px), 1fr)); gap: 22px 18px; padding-bottom: 14px; }
    html[data-ui="modern"] .mu-pol {
        position: relative; isolation: isolate; display: grid; gap: 14px; padding: 0 0 16px; border-radius: var(--lg-r-xl);
        border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint);
        -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur);
        box-shadow: var(--lg-edge), var(--lg-shadow), 0 7px 0 -3px rgba(255, 255, 255, .07), 0 13px 0 -6px rgba(255, 255, 255, .04);
        animation: mu-pol-deal .7s var(--lg-spring) backwards; animation-delay: calc(.12s + var(--i, 0) * 70ms);
        transition: transform .4s var(--lg-spring), box-shadow .3s;
    }
    html[data-ui="modern"] .mu-pol::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .mu-pol[hidden] { display: none; }
    html[data-ui="modern"] .mu-pol:hover { transform: translateY(-5px) rotate(-.3deg); }
    @keyframes mu-pol-deal { from { opacity: 0; transform: translateY(26px) scale(.96); } }
    html[data-ui="modern"] .mu-pol__tab { display: flex; align-items: center; gap: 8px; padding: 12px 18px; border-bottom: 1px solid var(--lg-sep); border-radius: var(--lg-r-xl) var(--lg-r-xl) 0 0; background: rgba(255, 255, 255, .05); font-size: 12.5px; }
    html[data-ui="modern"] .mu-pol__state { font-weight: 650; letter-spacing: .01em; color: var(--lg-text); }
    html[data-ui="modern"] .mu-pol__state[data-state="idle"] { color: var(--lg-warn); }
    html[data-ui="modern"] .mu-pol__priv { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 99px; font-size: 11px; font-weight: 700; letter-spacing: .04em; color: var(--lg-warn); border: 1px solid rgba(251, 191, 36, .45); }
    html[data-ui="modern"] .mu-pol__prio { margin-left: auto; display: inline-flex; align-items: baseline; gap: 5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pol__prio strong { color: var(--lg-text); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pol__main { display: grid; grid-template-columns: 46px minmax(0, 1fr); gap: 14px; align-items: start; padding: 0 18px; }
    html[data-ui="modern"] .mu-pol__icon { display: grid; place-items: center; width: 46px; height: 46px; border-radius: 15px; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .mu-pol__who { min-width: 0; display: grid; gap: 3px; }
    html[data-ui="modern"] .mu-pol__name { font-size: 1.3rem; font-weight: 800; letter-spacing: -.025em; line-height: 1.15; color: var(--lg-text); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-pol__name:hover { text-decoration: underline; text-underline-offset: 4px; text-decoration-color: rgba(255, 255, 255, .5); }
    html[data-ui="modern"] .mu-pol__rule { margin: 0; display: flex; flex-wrap: wrap; gap: 5px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-pol__slug { margin: 0; font: 12px/1.3 ui-monospace, Consolas, monospace; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-pol__scope { display: grid; grid-template-columns: repeat(3, 1fr); margin: 0 18px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pol__scope > div { display: grid; justify-items: center; gap: 1px; padding: 10px 6px; }
    html[data-ui="modern"] .mu-pol__scope > div + div { border-left: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-pol__scope dd { grid-row: 1; margin: 0; font-size: 1.55rem; font-weight: 800; line-height: 1; letter-spacing: -.03em; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-pol__scope dt { grid-row: 2; font-size: 11.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pol__scope > div[data-n="0"] dd { color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pol__when { margin: 0; padding: 0 18px; display: flex; flex-wrap: wrap; justify-content: space-between; gap: 4px 12px; font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-pol__when > span { display: inline-flex; align-items: center; gap: 5px; }
    html[data-ui="modern"] .mu-pol__never { font-style: italic; }
    html[data-ui="modern"] .mu-pol__foot { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 0 18px; }
    html[data-ui="modern"] .mu-pol__foot form { margin: 0 0 0 auto; }
    html[data-ui="modern"] .mu-pol-none { margin: 0; padding: 30px; text-align: center; font-size: 14px; color: var(--lg-text-2); }

    {{-- Empty: a lonely stack of blank cards --}}
    html[data-ui="modern"] .mu-pol-empty { display: grid; grid-template-columns: 200px minmax(0, 1fr); gap: 28px; align-items: center; padding: 28px; border-radius: var(--lg-r-xl); border: 1px solid var(--lg-border); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .mu-pol-empty__stack { position: relative; height: 150px; }
    html[data-ui="modern"] .mu-pol-empty__stack i { position: absolute; inset: 0; display: grid; place-items: center; border-radius: 22px; border: 1px solid var(--lg-border); background: rgba(255, 255, 255, .08); color: var(--lg-text-2); animation: mu-pol-deal .8s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-pol-empty__stack i:nth-child(1) { transform: translate(-14px, 12px) rotate(-6deg); opacity: .5; }
    html[data-ui="modern"] .mu-pol-empty__stack i:nth-child(2) { transform: translate(10px, 6px) rotate(4deg); opacity: .75; animation-delay: .1s; }
    html[data-ui="modern"] .mu-pol-empty__stack i:nth-child(3) { background: rgba(255, 255, 255, .16); animation-delay: .2s; }
    html[data-ui="modern"] .mu-pol-empty__text { display: grid; gap: 10px; justify-items: start; }
    html[data-ui="modern"] .mu-pol-empty__text p { margin: 0; color: var(--lg-text-2); font-size: 14px; }

    {{-- The create card below the deck reads as a sheet --}}
    html[data-ui="modern"] #create-policy .pol-preset { border-radius: var(--lg-r-md); border: 1px solid var(--lg-border); background: var(--lg-control); transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] #create-policy .pol-preset:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .2); }
    html[data-ui="modern"] #create-policy .pol-preset:active { transform: scale(.98); }
    html[data-ui="modern"] #create-policy .pol-preset[aria-pressed="true"] { background: var(--lg-control-on); color: var(--lg-on-light); border-color: #fff; }
    html[data-ui="modern"] #create-policy .pol-preset[aria-pressed="true"] .pol-preset__text, html[data-ui="modern"] #create-policy .pol-preset[aria-pressed="true"] .pol-preset__foot { color: #3f3f46; }
    html[data-ui="modern"] #create-policy .pol-presets { max-height: 22rem; }

    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-pol-head { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-pol-seg { max-width: 100%; }
        html[data-ui="modern"] .mu-pol-count { margin-left: 0; }
        html[data-ui="modern"] .mu-pol-empty { grid-template-columns: minmax(0, 1fr); justify-items: center; }
        html[data-ui="modern"] .mu-pol-empty__stack { width: 170px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-pol, html[data-ui="modern"] .mu-desk-pol * { animation: none !important; transition: none !important; }
        html[data-ui="modern"] .mu-pol:hover { transform: none; }
    }
</style>

<script>
    (function () {
        var deck = document.querySelector('[data-mu-pol-deck]');
        if (!deck) { return; }
        var cards = Array.prototype.slice.call(deck.querySelectorAll('[data-mu-pol]'));
        var q = document.getElementById('mu-pol-q'), sort = document.getElementById('mu-pol-sort'), none = document.querySelector('[data-mu-pol-none]');
        var all = document.querySelector('[data-mu-pol-count-all]'), some = document.querySelector('[data-mu-pol-count-some]');
        var filters = document.querySelectorAll('[data-mu-pol-filter]'), filter = 'all', someTemplate = some ? some.textContent : '';
        var num = function (el, key) { return parseInt(el.getAttribute('data-' + key) || '0', 10); };
        function apply() {
            var text = q ? q.value.trim().toLowerCase() : '', s = sort ? sort.value : 'updated', shown = 0;
            cards.forEach(function (c) {
                var ok = (text === '' || (c.getAttribute('data-search') || '').indexOf(text) !== -1)
                    && (filter === 'all' || (filter === 'idle' ? c.getAttribute('data-idle') === '1' : c.getAttribute('data-status') === filter));
                c.hidden = !ok;
                if (ok) { shown++; }
            });
            cards.slice().sort(function (a, b) {
                if (s === 'name') { return (a.getAttribute('data-name') || '').localeCompare(b.getAttribute('data-name') || ''); }
                if (s === 'priority') { return num(b, 'priority') - num(a, 'priority') || num(a, 'order') - num(b, 'order'); }
                if (s === 'reach') { return num(b, 'reach') - num(a, 'reach') || num(a, 'order') - num(b, 'order'); }
                return num(a, 'order') - num(b, 'order');
            }).forEach(function (c) { deck.appendChild(c); });
            if (none) { none.hidden = shown !== 0; }
            var filtering = text !== '' || filter !== 'all';
            if (all && some) {
                all.hidden = filtering; some.hidden = !filtering;
                some.textContent = someTemplate.replace(/\d+/, String(shown));
            }
        }
        if (q) { q.addEventListener('input', apply); }
        if (sort) { sort.addEventListener('change', apply); }
        filters.forEach(function (b) {
            b.addEventListener('click', function () {
                filter = b.getAttribute('data-mu-pol-filter');
                filters.forEach(function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
                apply();
            });
        });
    })();
</script>

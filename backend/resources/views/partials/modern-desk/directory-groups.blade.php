{{--
    Modern view, Directory > Groups: "Folder stacks". Every group is a glass folder card with a member ring (the ring fills against the
    biggest group of this page) and a static or dynamic mark. A search capsule on top, "New group" as a sheet with a guided rule builder.
    Reads the view's $groups, $counts, $q, $canManage, $ruleAttributes, $ruleOps. Real data only. Shown only in the modern view.
--}}
@php
    $muMax = max(1, (int) collect($counts)->max());
    $muCirc = 2 * M_PI * 26;
@endphp
<section class="mu-only mud mud-dg" data-mu-desk="directory-groups" aria-label="Groups">
    <header class="mud-head">
        <div>
            <p class="mud-eyebrow">Directory</p>
            <h1 class="mud-title">Groups</h1>
            <p class="mud-sub">A static group has the members you add. A dynamic group fills itself from a rule.</p>
        </div>
        <form method="GET" class="mud-dg-search mu-lg" role="search">
            <x-icon name="search" :size="16" />
            <input type="search" name="q" value="{{ $q }}" placeholder="Search groups" aria-label="Search groups" maxlength="100">
            <button type="submit" class="mud-btn mud-btn--primary mud-btn--sm">Search</button>
        </form>
    </header>

    @if($groups->count() === 0)
        <div class="mu-lg mud-glass mud-glass--xl mud-empty">
            <x-icon name="users-round" :size="34" />
            @if(trim((string) $q) !== '')
                <h3>Nothing matches your search.</h3>
                <p><a href="{{ url()->current() }}">Clear the search</a></p>
            @else
                <h3>No groups yet.</h3>
                <p>Create a group below. A static group has the members you add; a dynamic group fills itself from a rule.</p>
            @endif
        </div>
    @else
        <ul class="mud-dg-grid">
            @foreach($groups as $i => $g)
                @php $n = (int) ($counts[$g->id] ?? 0); $dyn = $g->kind === 'dynamic'; @endphp
                <li class="mud-rise" style="--i: {{ min($i, 12) }}">
                    <a class="mud-dg-card mu-lg" href="{{ route('admin.directory.groups.show', $g->id) }}">
                        <span class="mud-dg-tab" aria-hidden="true"></span>
                        <span class="mud-dg-ring" aria-hidden="true">
                            <svg viewBox="0 0 60 60"><circle class="mud-dg-ring__bg" cx="30" cy="30" r="26"/><circle class="mud-dg-ring__fg" cx="30" cy="30" r="26" style="--c: {{ round($muCirc, 1) }}; --f: {{ round($muCirc * (1 - $n / $muMax), 1) }}"/></svg>
                            <b translate="no">{{ $n }}</b>
                        </span>
                        <span class="mud-dg-body">
                            <strong translate="no">{{ $g->name }}</strong>
                            <span class="mud-dg-meta">
                                <span class="mud-dg-kind"><x-icon :name="$dyn ? 'sparkles' : 'users'" :size="14" /> {{ $dyn ? 'Dynamic (rule)' : 'Static' }}</span>
                                <span class="mud-dg-src">{{ $g->source === 'local' ? 'DMS' : 'Directory server' }}</span>
                            </span>
                            @if($g->description)<small translate="no">{{ \Illuminate\Support\Str::limit($g->description, 90) }}</small>@endif
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mud-pager">{{ $groups->links() }}</div>
    @endif

    @if($canManage)
        <details class="mud-sheet mud-dg-new" @if($errors->any()) open @endif>
            <summary class="mud-btn mud-btn--primary"><x-icon name="plus" :size="16" /> New group</summary>
            <div class="mud-sheet__body mu-lg mud-glass mud-glass--xl">
                <form method="POST" action="{{ route('admin.directory.groups.store') }}" class="mud-form" data-mud-dg-form>
                    @csrf
                    <label class="mud-field">Name *<input name="name" value="{{ old('name') }}" required maxlength="190">@error('name')<span class="mud-err">{{ $message }}</span>@enderror</label>
                    <div class="mud-field">Type
                        <div class="mud-seg" role="radiogroup" aria-label="Type">
                            <label class="mud-dg-opt"><input type="radio" name="kind" value="static" @checked(old('kind') !== 'dynamic')><span>Static (I choose the members)</span></label>
                            <label class="mud-dg-opt"><input type="radio" name="kind" value="dynamic" @checked(old('kind') === 'dynamic')><span>Dynamic (a rule chooses the members)</span></label>
                        </div>
                    </div>
                    <label class="mud-field mud-wide">Description<input name="description" value="{{ old('description') }}" maxlength="500">@error('description')<span class="mud-err">{{ $message }}</span>@enderror</label>
                    <fieldset class="mud-wide mud-dg-rule" data-mud-dg-rule>
                        <legend>Rule (dynamic groups only)</legend>
                        <select name="rule_match" aria-label="Rule match"><option value="all">All of these must match</option><option value="any">Any of these may match</option></select>
                        @for($i = 0; $i < 2; $i++)
                            <div class="mud-dg-cond">
                                <select name="rule_attribute[]" aria-label="Attribute"><option value="">(unused)</option>@foreach($ruleAttributes as $a)<option value="{{ $a }}">{{ \App\Services\Identity\DirectoryService::RULE_ATTRIBUTE_LABELS[$a] ?? $a }}</option>@endforeach</select>
                                <select name="rule_op[]" aria-label="Operator">@foreach($ruleOps as $o)<option value="{{ $o }}">{{ str_replace('_', ' ', $o) }}</option>@endforeach</select>
                                <input name="rule_value[]" placeholder="value" aria-label="value" class="@error('rule') is-invalid @enderror">
                            </div>
                        @endfor
                        @error('rule')<span class="mud-err">{{ $message }}</span>@enderror
                    </fieldset>
                    <div class="mud-wide mud-actions"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="plus" :size="16" /> Create group</button></div>
                </form>
            </div>
        </details>
    @endif
</section>

<script>
    (function () {
        document.querySelectorAll('[data-mud-dg-form]').forEach(function (f) {
            var rule = f.querySelector('[data-mud-dg-rule]');
            var sync = function () {
                var dyn = f.querySelector('input[name="kind"][value="dynamic"]');
                rule.classList.toggle('is-off', !(dyn && dyn.checked));
            };
            f.addEventListener('change', sync);
            sync();
        });
    })();
</script>

<style>
    html[data-ui="modern"] .mud input.is-invalid { border-color: var(--lg-bad) !important; }
    html[data-ui="modern"] .mud-dg-search { display: flex; align-items: center; gap: 8px; padding: 6px 6px 6px 16px; border-radius: 999px; min-width: min(100%, 340px); }
    html[data-ui="modern"] .mud-dg-search input { flex: 1 1 auto; min-width: 0; background: none !important; border: 0 !important; box-shadow: none !important; color: var(--lg-text) !important; font: 500 15px var(--lg-font); outline: 0; }
    html[data-ui="modern"] .mud-dg-grid { list-style: none; margin: 0; padding: 0; display: grid; gap: 22px 16px; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); padding-top: 12px; }
    html[data-ui="modern"] .mud-dg-card { position: relative; display: flex; align-items: center; gap: 16px; padding: 20px 18px 18px; border-radius: var(--lg-r-lg); border-top-left-radius: 8px; transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mud-dg-card:hover { transform: translateY(-4px); }
    html[data-ui="modern"] .mud-dg-card:active { transform: scale(.97); }
    html[data-ui="modern"] .mud-dg-tab { position: absolute; left: -1px; top: -12px; width: 86px; height: 14px; border-radius: 10px 10px 0 0; background: var(--lg-control); border: 1px solid var(--lg-border); border-bottom: 0; }
    html[data-ui="modern"] .mud-dg-ring { position: relative; flex: none; width: 64px; height: 64px; display: grid; place-items: center; }
    html[data-ui="modern"] .mud-dg-ring svg { position: absolute; inset: 0; transform: rotate(-90deg); }
    html[data-ui="modern"] .mud-dg-ring circle { fill: none; stroke-width: 5; }
    html[data-ui="modern"] .mud-dg-ring__bg { stroke: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .mud-dg-ring__fg { stroke: #f4f4f5; stroke-linecap: round; stroke-dasharray: var(--c); stroke-dashoffset: var(--c); animation: mud-dg-fill 1.1s var(--lg-spring) .2s forwards; }
    @keyframes mud-dg-fill { to { stroke-dashoffset: var(--f); } }
    html[data-ui="modern"] .mud-dg-ring b { font-size: 18px; font-weight: 750; letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mud-dg-body { min-width: 0; display: grid; gap: 5px; }
    html[data-ui="modern"] .mud-dg-body strong { font-size: 17px; font-weight: 650; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-dg-body small { font-size: 13px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-dg-meta { display: flex; flex-wrap: wrap; gap: 6px 10px; font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-dg-kind { display: inline-flex; align-items: center; gap: 5px; padding: 2px 9px; border-radius: 999px; background: rgba(255, 255, 255, .12); font-weight: 600; }
    html[data-ui="modern"] .mud-dg-new { margin-top: 22px; }
    html[data-ui="modern"] .mud-dg-new > summary { display: inline-flex; }
    html[data-ui="modern"] .mud-dg-opt { position: relative; }
    html[data-ui="modern"] .mud-dg-opt input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
    html[data-ui="modern"] .mud-dg-opt span { display: block; padding: 7px 14px; border-radius: 999px; font: 600 13px/1.2 var(--lg-font); color: var(--lg-text-2); transition: background-color .25s var(--lg-spring); }
    html[data-ui="modern"] .mud-dg-opt input:checked + span { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mud-dg-opt input:focus-visible + span { outline: 2px solid #f5f5f7; outline-offset: 2px; }
    html[data-ui="modern"] .mud-dg-rule { margin: 0; padding: 14px; display: grid; gap: 10px; border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); background: rgba(255, 255, 255, .05); transition: opacity .3s; }
    html[data-ui="modern"] .mud-dg-rule legend { padding: 0 8px; font-size: 12.5px; font-weight: 650; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-dg-rule.is-off { opacity: .45; }
    html[data-ui="modern"] .mud-dg-cond { display: grid; gap: 8px; grid-template-columns: repeat(3, minmax(0, 1fr)); }
    html[data-ui="modern"] .mud-dg-rule :is(select, input) { width: 100%; min-height: 42px; padding: 8px 12px; border-radius: 12px; }
    html[data-ui="modern"] .mud-dg-search svg, html[data-ui="modern"] .mud-dg-kind svg { flex: none; }
    @media (max-width: 760px) {
        html[data-ui="modern"] .mud-dg-cond { grid-template-columns: 1fr; }
        html[data-ui="modern"] .mud-dg-grid { grid-template-columns: 1fr; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mud-dg-ring__fg { animation: none; stroke-dashoffset: var(--f); }
        html[data-ui="modern"] .mud-dg-card { transition: none; }
    }
</style>

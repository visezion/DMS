{{--
    Modern view, Directory > Group: an object view. A hero with the group, the member avatar wall (people, computers, nested groups, each
    with its remove form), an "add members" dock, the details sheet and the danger zone. Reads the view's $group, $users, $computers,
    $children, $parents, $effective, $readOnly, $sourceLabel, $canManage, $allUsers, $allComputers, $allGroups, $ruleAttributes, $ruleOps.
    Real data only. Shown only in the modern view.
--}}
@php
    $muRule = $group->rule ?? ['match' => 'all', 'conditions' => []];
    $muDyn = $group->kind === 'dynamic';
    $muEdit = $canManage && ! $readOnly;
    $muInit = function (string $s): string {
        $s = trim($s);
        $parts = preg_split('/[\s._\-]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $o = '';
        foreach (array_slice($parts, 0, 2) as $p) { $o .= mb_strtoupper(mb_substr($p, 0, 1)); }
        return $o !== '' ? $o : '?';
    };
    $muTiles = [];
    foreach ($users as $u) { $muTiles[] = ['user', $u->id, $u->display_name ?: $u->username, $u->display_name ? $u->username : '', route('admin.directory.users.show', $u->id), 'user']; }
    foreach ($children as $c) { $muTiles[] = ['group', $c->id, $c->name, 'Group', route('admin.directory.groups.show', $c->id), 'users-round']; }
    foreach ($computers as $c) { $muTiles[] = ['computer', $c->id, $c->name, 'Computer', route('admin.directory.computers.index', ['q' => $c->name]), 'monitor']; }
@endphp
<section class="mu-only mud mud-dgd" data-mu-desk="directory-group" aria-label="Group">
    <div class="mud-dgd-hero mu-lg mud-glass mud-glass--xl mud-rise">
        <span class="mud-av mud-av--lg" translate="no" aria-hidden="true">{{ $muInit($group->name) }}</span>
        <div class="mud-dgd-hero__text">
            <p class="mud-eyebrow">Directory group</p>
            <h1 class="mud-title" translate="no">{{ $group->name }}</h1>
            @if($group->description)<p class="mud-sub" translate="no">{{ $group->description }}</p>@endif
            <div class="mud-dgd-chips">
                <span class="mud-chip">{{ $muDyn ? 'Dynamic (rule)' : 'Static' }}</span>
                <span class="mud-chip">{{ $readOnly ? $sourceLabel : 'DMS' }}</span>
                <span class="mud-chip" data-tone="{{ $effective > 0 ? 'success' : 'warning' }}">{{ $effective }} {{ $effective === 1 ? 'person' : 'people' }} in total, counting nested groups.</span>
            </div>
            @if($parents->isNotEmpty())
                <p class="mud-hint mud-dgd-parents">Also a member of: @foreach($parents as $p)<a href="{{ route('admin.directory.groups.show', $p->id) }}" translate="no">{{ $p->name }}</a>@unless($loop->last), @endunless @endforeach</p>
            @endif
        </div>
        <a class="mud-btn" href="{{ route('admin.directory.groups.index') }}"><x-icon name="arrow-left" :size="16" /> Groups</a>
    </div>

    @if($readOnly)
        <div class="mud-dgd-ro mu-lg mud-glass" role="note"><x-icon name="lock" :size="18" /><span data-readonly-note>This group comes from {{ $sourceLabel }} and is read-only here. Membership follows the source directory.</span></div>
    @endif

    <h2 class="mud-group-label">Members</h2>
    @if(count($muTiles) === 0)
        <div class="mu-lg mud-glass mud-empty"><x-icon name="users" :size="30" /><h3>No members.</h3></div>
    @else
        <ul class="mud-dgd-wall">
            @foreach($muTiles as $i => [$type, $mid, $label, $sub, $url, $icon])
                <li class="mud-dgd-tile mu-lg mud-rise" style="--i: {{ min($i, 14) }}">
                    <a href="{{ $url }}" class="mud-dgd-tile__link">
                        <span class="mud-av" aria-hidden="true">@if($type === 'user')<span translate="no">{{ $muInit($label) }}</span>@else<x-icon :name="$icon" :size="20" />@endif</span>
                        <span class="mud-dgd-tile__name"><strong translate="no">{{ $label }}</strong>@if($sub !== '')<small @if($type === 'user') translate="no" @endif>{{ $sub }}</small>@endif</span>
                    </a>
                    @if($muEdit && $group->kind === 'static')
                        <form method="POST" action="{{ route('admin.directory.groups.members.remove', $group->id) }}">@csrf<input type="hidden" name="member_type" value="{{ $type }}"><input type="hidden" name="member_id" value="{{ $mid }}"><button class="mud-dgd-x" type="submit" aria-label="Remove"><x-icon name="x" :size="14" /></button></form>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if($muEdit && $group->kind === 'static')
        <h2 class="mud-group-label">Add members</h2>
        <div class="mud-dgd-dock mu-lg mud-glass">
            @foreach([['user', 'Add a person', $allUsers->map(fn ($u) => [$u->id, $u->username.($u->display_name ? ' - '.$u->display_name : '')])], ['computer', 'Add a computer', $allComputers->map(fn ($c) => [$c->id, $c->name])], ['group', 'Add a group (nested)', $allGroups->map(fn ($g) => [$g->id, $g->name])]] as [$type, $label, $options])
                <form method="POST" action="{{ route('admin.directory.groups.members.add', $group->id) }}" class="mud-field">@csrf<input type="hidden" name="member_type" value="{{ $type }}">
                    <span>{{ $label }}</span>
                    <select name="member_id" required aria-label="{{ $label }}"><option value="">Choose...</option>@foreach($options as [$oid, $olabel])<option value="{{ $oid }}">{{ $olabel }}</option>@endforeach</select>
                    <button type="submit" class="mud-btn mud-btn--sm">Add</button></form>
            @endforeach
        </div>
    @endif

    @if($muEdit)
        <details class="mud-sheet mud-dgd-edit" @if($errors->any()) open @endif>
            <summary class="mud-btn"><x-icon name="settings" :size="16" /> Group details</summary>
            <div class="mud-sheet__body mu-lg mud-glass mud-glass--xl">
                <form method="POST" action="{{ route('admin.directory.groups.update', $group->id) }}" class="mud-form">
                    @csrf
                    <label class="mud-field">Name<input name="name" value="{{ old('name', $group->name) }}" required>@error('name')<span class="mud-err">{{ $message }}</span>@enderror</label>
                    <label class="mud-field">Description<input name="description" value="{{ old('description', $group->description) }}"></label>
                    @if($muDyn)
                        <fieldset class="mud-wide mud-dgd-rule"><legend>Rule</legend>
                            <select name="rule_match" aria-label="Rule match"><option value="all" @selected(($muRule['match'] ?? 'all') === 'all')>All of these must match</option><option value="any" @selected(($muRule['match'] ?? '') === 'any')>Any of these may match</option></select>
                            @foreach(array_pad($muRule['conditions'] ?? [], max(2, count($muRule['conditions'] ?? [])), ['attribute' => '', 'op' => 'equals', 'value' => '']) as $c)
                                <div class="mud-dgd-cond">
                                    <select name="rule_attribute[]" aria-label="Attribute"><option value="">(unused)</option>@foreach($ruleAttributes as $a)<option value="{{ $a }}" @selected($c['attribute'] === $a)>{{ \App\Services\Identity\DirectoryService::RULE_ATTRIBUTE_LABELS[$a] ?? $a }}</option>@endforeach</select>
                                    <select name="rule_op[]" aria-label="Operator">@foreach($ruleOps as $o)<option value="{{ $o }}" @selected($c['op'] === $o)>{{ str_replace('_', ' ', $o) }}</option>@endforeach</select>
                                    <input name="rule_value[]" value="{{ $c['value'] }}" aria-label="value" class="@error('rule') is-invalid @enderror">
                                </div>
                            @endforeach
                            @error('rule')<span class="mud-err">{{ $message }}</span>@enderror
                        </fieldset>
                    @endif
                    <div class="mud-wide mud-actions"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="check" :size="16" /> Save</button></div>
                </form>
            </div>
        </details>

        <div class="mud-dgd-danger mu-lg mud-glass">
            <p><x-icon name="triangle-alert" :size="18" /> Delete this group</p>
            <form method="POST" action="{{ route('admin.directory.groups.delete', $group->id) }}" onsubmit="return confirm('Delete this group?')">@csrf<button type="submit" class="mud-btn mud-btn--danger"><x-icon name="trash-2" :size="16" /> Delete group</button></form>
        </div>
    @endif
</section>

<style>
    html[data-ui="modern"] .mud input.is-invalid { border-color: var(--lg-bad) !important; }
    html[data-ui="modern"] .mud h2.mud-group-label { margin: 26px 0 10px 6px; }
    html[data-ui="modern"] .mud-dgd-hero { display: flex; flex-wrap: wrap; align-items: center; gap: 22px; }
    html[data-ui="modern"] .mud-dgd-hero__text { flex: 1 1 280px; min-width: 0; }
    html[data-ui="modern"] .mud-dgd-hero .mud-title { overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-dgd-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
    html[data-ui="modern"] .mud-dgd-parents { margin-top: 10px; }
    html[data-ui="modern"] .mud-dgd-parents a { text-decoration: underline; }
    html[data-ui="modern"] .mud-dgd-ro { display: flex; align-items: center; gap: 12px; margin-top: 14px; font-size: 14px; }
    html[data-ui="modern"] .mud-dgd-ro svg { color: var(--lg-warn); flex: none; }
    html[data-ui="modern"] .mud-dgd-wall { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); }
    html[data-ui="modern"] .mud-dgd-tile { position: relative; display: flex; align-items: center; border-radius: var(--lg-r-md); padding: 10px 12px; transition: transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mud-dgd-tile:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mud-dgd-tile__link { display: flex; align-items: center; gap: 12px; min-width: 0; flex: 1 1 auto; }
    html[data-ui="modern"] .mud-dgd-tile__name { display: grid; min-width: 0; gap: 2px; }
    html[data-ui="modern"] .mud-dgd-tile__name strong { font-size: 14.5px; font-weight: 600; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-dgd-tile__name small { font-size: 12.5px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-dgd-x { display: grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; border: 0; background: rgba(255, 255, 255, .12); color: var(--lg-text-2); cursor: pointer; transition: transform .25s var(--lg-spring), color .2s; }
    html[data-ui="modern"] .mud-dgd-x:hover { color: var(--lg-bad); }
    html[data-ui="modern"] .mud-dgd-x:active { transform: scale(.9); }
    html[data-ui="modern"] .mud-dgd-dock { display: grid; gap: 14px; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mud-dgd-dock .mud-btn { justify-self: start; }
    html[data-ui="modern"] .mud-dgd-edit { margin-top: 20px; }
    html[data-ui="modern"] .mud-dgd-edit > summary { display: inline-flex; }
    html[data-ui="modern"] .mud-dgd-rule { margin: 0; padding: 14px; display: grid; gap: 10px; border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mud-dgd-rule legend { padding: 0 8px; font-size: 12.5px; font-weight: 650; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-dgd-cond { display: grid; gap: 8px; grid-template-columns: repeat(3, minmax(0, 1fr)); }
    html[data-ui="modern"] .mud-dgd-rule :is(select, input) { width: 100%; min-height: 42px; padding: 8px 12px; border-radius: 12px; }
    html[data-ui="modern"] .mud-dgd-danger { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-top: 22px; }
    html[data-ui="modern"] .mud-dgd-danger p { display: flex; align-items: center; gap: 10px; font-weight: 600; color: var(--lg-bad); }
    @media (max-width: 760px) { html[data-ui="modern"] .mud-dgd-cond { grid-template-columns: 1fr; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mud-dgd-tile, html[data-ui="modern"] .mud-dgd-x { transition: none; } }
</style>

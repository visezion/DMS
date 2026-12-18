{{--
    Modern view, Configuration history: "The Version Tape". Every saved change of a setting is a commit on a glowing vertical line, newest on top,
    with who changed it, when, the kind of item and a short fingerprint; the compared commit opens a code-review style diff (red removed, green added).
    The items with history sit on the left like branches. Included by admin/backups/config-history.blade.php, so it reads that view's $types, $type,
    $entities, $entity, $history, $selected, $from, $to, $diff, $canRollback and $showValue. The filter is a GET on the same page with the same field (type);
    Diff to previous and the entity links keep the same query (type, entity, from, to); Roll back posts to admin.config-history.rollback with the same
    confirmation, the same password fields and the same permission gate. Values are shown as the classic page shows them (secrets are never in a snapshot)
    and always escaped. Shown only in the modern view (.mu-only); there it replaces the classic block (data-config-history-classic).
--}}
@php
    $chUsers = $history->isEmpty() ? collect() : \App\Models\User::query()->whereIn('id', $history->pluck('changed_by')->filter()->unique()->all())->pluck('name', 'id');
    $chSource = ['change' => 'Change', 'rollback' => 'Rollback', 'baseline' => 'Baseline'];
    $chLocale = app()->getLocale();
    $chService = app(\App\Services\Backup\ConfigVersionService::class);
    $chToneOf = fn ($t) => ['policy' => 'a', 'protection_policy' => 'b', 'lockdown' => 'c', 'agent_policy' => 'd', 'integration' => 'e'][$t] ?? 'a';
    $chStatsPlus = collect($diff)->filter(fn ($d) => $d['change'] !== 'removed')->count();
    $chStatsMinus = collect($diff)->filter(fn ($d) => $d['change'] !== 'added')->count();
@endphp

<section class="mu-only mu-desk-confhist" data-mu-desk="config-history" aria-label="Configuration history">
    <div class="ch" data-ch>
        <div class="ch-head">
            <div class="ch-head__title">
                <span class="ch-head__mark" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="6" r="2.4"/><circle cx="12" cy="18" r="2.4"/><path d="M12 8.4v7.2"/></svg></span>
                <div>
                    <h2>Configuration history</h2>
                    <p>Versions of every setting</p>
                </div>
            </div>
            <div class="ch-head__stats">
                <span class="ch-stat"><b translate="no">{{ count($entities) }}</b> <span>Items with history</span></span>
                <span class="ch-stat"><b translate="no">{{ $selected ? count($history) : '-' }}</b> <span>Versions of the selected item</span></span>
                <a class="ch-link" href="{{ route('admin.backups.index') }}"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12H2M5.5 5.1L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.5-6.9A2 2 0 0 0 16.8 4H7.2a2 2 0 0 0-1.7 1.1zM6 16h.01M10 16h.01"/></svg> <span>Backups</span></a>
            </div>
        </div>

        @if (session('status'))
            <div class="ch-note ch-note--ok" role="status"><span data-rollback-status>{{ session('status') }}</span></div>
        @endif
        @if ($errors->any())
            <div class="ch-note ch-note--bad" role="alert">@foreach ($errors->all() as $chError)<p>{{ $chError }}</p>@endforeach</div>
        @endif

        {{-- The filter: a glass pill bar --}}
        <div class="ch-bar">
            <nav class="ch-pills" aria-label="Type">
                <a class="ch-pill @if ($type === '' || ! array_key_exists($type, $types)) is-on @endif" href="{{ route('admin.config-history.index') }}"><span>All</span></a>
                @foreach ($types as $chKey => $chLabel)
                    <a class="ch-pill @if ($type === $chKey) is-on @endif" data-tone="{{ $chToneOf($chKey) }}" href="{{ route('admin.config-history.index', ['type' => $chKey]) }}"><i aria-hidden="true"></i><span>{{ $chLabel }}</span></a>
                @endforeach
            </nav>
            <form method="get" class="ch-filter">
                <label><span>Type</span>
                    <select name="type" onchange="this.form.submit()"><option value="">All</option>@foreach ($types as $chKey => $chLabel)<option value="{{ $chKey }}" @selected($type === $chKey)>{{ $chLabel }}</option>@endforeach</select>
                </label>
                <noscript><button type="submit" class="ch-btn">Filter</button></noscript>
            </form>
        </div>
        <p class="ch-hint">Version numbers here count every saved change of a setting, so they can be higher than the number of policy versions shown on the Policies page.</p>

        <div class="ch-grid">
            {{-- THE BRANCHES: the items that have history --}}
            <aside class="ch-branches">
                <h3><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="6" cy="5" r="2"/><circle cx="6" cy="19" r="2"/><circle cx="18" cy="9" r="2"/><path d="M6 7v10M18 11c0 4-6 3-12 6"/></svg> <span>Items</span></h3>
                <ul data-ch-entities>
                    @forelse ($entities as $chEntity)
                        @php $chKey = $chEntity->entity_type.'|'.$chEntity->entity_id; @endphp
                        <li style="--i: {{ $loop->index }}">
                            <a class="ch-branch @if ($entity === $chKey) is-on @endif" data-tone="{{ $chToneOf($chEntity->entity_type) }}" href="{{ route('admin.config-history.index', ['type' => $type, 'entity' => $chKey]) }}">
                                <i aria-hidden="true"></i>
                                <span class="ch-branch__name" translate="no">{{ $chEntity->label ?: $chEntity->entity_id }}</span>
                                <span class="ch-branch__meta"><span>{{ $types[$chEntity->entity_type] ?? $chEntity->entity_type }}</span> &middot; <span translate="no">v{{ $chEntity->version }}</span> &middot; <span>{{ $chEntity->created_at->diffForHumans() }}</span></span>
                            </a>
                        </li>
                    @empty
                        <li class="ch-none"><b>No versions recorded yet.</b><span>They appear the next time a policy, agent policy or integration changes.</span></li>
                    @endforelse
                </ul>
            </aside>

            {{-- THE TAPE --}}
            <div class="ch-tapewrap">
                @if ($selected)
                    <div class="ch-tapehead">
                        <span class="ch-tapehead__kind" data-tone="{{ $chToneOf($selected->entity_type) }}">{{ $types[$selected->entity_type] ?? $selected->entity_type }}</span>
                        <h3 translate="no">{{ $selected->label }}</h3>
                        <span class="ch-tapehead__count"><b translate="no">{{ count($history) }}</b> <span>Versions</span></span>
                    </div>
                    <ol class="ch-tape" data-config-versions>
                        @foreach ($history as $chV)
                            <li class="ch-commit @if ($loop->first) is-head @endif" data-ch-version="{{ $chV->version }}" style="--i: {{ $loop->index }}">
                                <span class="ch-commit__node" aria-hidden="true"></span>
                                <article class="ch-commit__card">
                                    <div class="ch-commit__top">
                                        <span class="ch-hash" translate="no">v{{ $chV->version }}</span>
                                        @if ($loop->first)<span class="ch-head-badge">Current</span>@endif
                                        <span class="ch-src" data-src="{{ $chV->source }}">{{ $chSource[$chV->source] ?? $chV->source }}</span>
                                        @if ($chV->snapshot_sha256)<code class="ch-sha" translate="no">{{ substr($chV->snapshot_sha256, 0, 7) }}</code>@endif
                                    </div>
                                    <p class="ch-commit__who">
                                        @if ($chV->changed_by && $chUsers->has($chV->changed_by))<span class="ch-avatar" aria-hidden="true" translate="no">{{ mb_strtoupper(mb_substr((string) $chUsers->get($chV->changed_by), 0, 1)) }}</span><b translate="no">{{ $chUsers->get($chV->changed_by) }}</b>@else<span class="ch-avatar ch-avatar--sys" aria-hidden="true">&middot;</span><b>System</b>@endif
                                        <span class="ch-when" translate="no">{{ $chV->created_at->locale($chLocale)->isoFormat('LLL') }}</span>
                                    </p>
                                    @if ($chV->note)<p class="ch-commit__note">{{ $chV->note }}</p>@endif
                                    <div class="ch-commit__actions">
                                        @if ($chV->version > 1)<a class="ch-btn ch-btn--ghost" href="{{ route('admin.config-history.index', ['type' => $type, 'entity' => $entity, 'from' => max(1, $chV->version - 1), 'to' => $chV->version]) }}"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M8 3v12M8 15a3 3 0 1 0 0 6 3 3 0 0 0 0-6zM16 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM16 9c0 5-8 3-8 6"/></svg> <span>Diff to previous</span></a>@endif
                                        @if ($canRollback && ! $loop->first)
                                            <form method="post" action="{{ route('admin.config-history.rollback', ['id' => $chV->id]) }}" class="ch-roll" onsubmit="return confirm('Create a new version from this one?')">@csrf @if ($chService->isLockdownRestore($chV))<input type="password" name="confirm_password" required autocomplete="current-password" placeholder="Confirm with your password" aria-label="Confirm with your password" class="ch-input" data-rollback-password>@elseif ($chV->entity_type === 'agent_policy')<input type="password" name="confirm_password" autocomplete="current-password" placeholder="Your password (needed to widen run_command)" aria-label="Confirm with your password" class="ch-input">@endif<button type="submit" class="ch-btn ch-btn--roll" data-rollback><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg> <span>Roll back to this version</span></button></form>
                                        @endif
                                    </div>

                                    @if ($from && $to && $to->version === $chV->version)
                                        <div class="ch-review" data-config-diff>
                                            <div class="ch-review__bar">
                                                <span><span>Changes</span> <b translate="no">v{{ $from->version }}</b> <span>to</span> <b translate="no">v{{ $to->version }}</b></span>
                                                <span class="ch-review__stat"><em class="ch-plus" translate="no">+{{ $chStatsPlus }}</em> <em class="ch-minus" translate="no">-{{ $chStatsMinus }}</em></span>
                                            </div>
                                            @forelse ($diff as $chD)
                                                <div class="ch-file" data-change="{{ $chD['change'] }}">
                                                    <div class="ch-file__head"><span class="ch-path" translate="no">{{ $chD['path'] }}</span><span>@if ($chD['change'] === 'added')Added @elseif ($chD['change'] === 'removed')Removed @else Changed @endif</span></div>
                                                    @if ($chD['change'] !== 'added')<div class="ch-line ch-line--del"><b aria-hidden="true">-</b><span translate="no">{{ $showValue($chD['old']) }}</span></div>@endif
                                                    @if ($chD['change'] !== 'removed')<div class="ch-line ch-line--add"><b aria-hidden="true">+</b><span translate="no">{{ $showValue($chD['new']) }}</span></div>@endif
                                                </div>
                                            @empty
                                                <p class="ch-review__none">No differences.</p>
                                            @endforelse
                                        </div>
                                    @endif
                                </article>
                            </li>
                        @endforeach
                    </ol>
                @else
                    <div class="ch-empty">
                        <svg viewBox="0 0 120 120" width="96" height="96" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M60 8v104" opacity=".45"/><circle cx="60" cy="26" r="8"/><circle cx="60" cy="60" r="8"/><circle cx="60" cy="94" r="8"/></svg>
                        <p>Pick an item on the left to see its versions and compare them.</p>
                    </div>
                @endif
            </div>
        </div>
    </div>
</section>

<style>
    {{-- The version tape replaces the classic header, number cards, filter, items card and versions card. --}}
    html[data-ui="modern"] [data-config-history-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-confhist {
        display: block !important; margin-bottom: 18px; color: rgba(255, 255, 255, .94); container-type: inline-size; container-name: chdesk;
        --ch-a: #f4f4f5; --ch-b: #a1a1aa; --ch-c: #d4d4d8; --ch-d: #a1a1aa; --ch-e: #a1a1aa; --ch-add: #34d399; --ch-del: #fb7185;
        --ch-glass: linear-gradient(160deg, rgba(8, 8, 12, calc(.42 + var(--mu-frost, 0) * .30)), rgba(0, 0, 0, calc(.52 + var(--mu-frost, 0) * .30)));
        --ch-blur: blur(calc(2px + var(--mu-frost, 0) * 24px));
        text-shadow: 0 1px 2px rgba(0, 0, 0, .55);
    }
    html[data-ui="modern"] .mu-desk-confhist :where(h2, h3, p, ol, ul, pre) { margin: 0; padding: 0; list-style: none; }
    html[data-ui="modern"] .mu-desk-confhist :is(button, select, input) { font-family: inherit; }
    html[data-ui="modern"] .mu-desk-confhist a:is(:link, :visited) { text-decoration: none; color: inherit; }
    html[data-ui="modern"] .ch { max-width: 1280px; margin: 6px auto 0; animation: ch-rise .6s cubic-bezier(.2, .8, .2, 1) backwards; }
    @keyframes ch-rise { from { opacity: 0; transform: translateY(18px); } }

    {{-- Head --}}
    html[data-ui="modern"] .ch-head { background: none !important; border: 0 !important; box-shadow: none !important; padding: 0; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px; margin-bottom: 14px; }
    html[data-ui="modern"] .ch-head__title { display: flex; align-items: center; gap: 14px; }
    html[data-ui="modern"] .ch-head__mark { display: grid; place-items: center; width: 46px; height: 46px; border-radius: 14px; color: var(--ch-a); background: var(--ch-glass); border: 1px solid rgba(255, 255, 255, .45); box-shadow: 0 0 24px rgba(255, 255, 255, .25), inset 0 1px 0 rgba(255, 255, 255, .2); }
    html[data-ui="modern"] .ch-head h2 { font-size: 22px; font-weight: 800; letter-spacing: .01em; }
    html[data-ui="modern"] .ch-head p { font-size: 13px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .ch-head__stats { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    html[data-ui="modern"] .ch-stat { display: inline-flex; align-items: baseline; gap: 7px; padding: 7px 14px; border-radius: 999px; font-size: 12px; color: rgba(255, 255, 255, .72); background: var(--ch-glass); border: 1px solid rgba(255, 255, 255, .13); }
    html[data-ui="modern"] .ch-stat b { font: 700 16px ui-monospace, Consolas, monospace; color: var(--ch-a); }
    html[data-ui="modern"] .ch-link { display: inline-flex; align-items: center; gap: 7px; padding: 8px 15px; border-radius: 999px; font-size: 13px; font-weight: 700; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .28); transition: background .2s, border-color .2s; }
    html[data-ui="modern"] .ch-link:hover { background: rgba(255, 255, 255, .2); border-color: var(--ch-a); }

    html[data-ui="modern"] .ch-note { margin-bottom: 12px; padding: 10px 14px; border-radius: 12px; font-size: 13px; }
    html[data-ui="modern"] .ch-note--ok { background: rgba(52, 211, 153, .14); border: 1px solid rgba(52, 211, 153, .5); }
    html[data-ui="modern"] .ch-note--bad { background: rgba(251, 113, 133, .16); border: 1px solid rgba(251, 113, 133, .5); }

    {{-- The pill bar --}}
    html[data-ui="modern"] .ch-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 7px; border-radius: 999px; background: var(--ch-glass); -webkit-backdrop-filter: var(--ch-blur); backdrop-filter: var(--ch-blur); border: 1px solid rgba(255, 255, 255, .14); box-shadow: 0 12px 30px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .ch-pills { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .ch-pill { --t: #d4d4d8; display: inline-flex; align-items: center; gap: 7px; padding: 7px 15px; border-radius: 999px; font-size: 13px; font-weight: 600; color: rgba(255, 255, 255, .8); border: 1px solid transparent; transition: background .2s, border-color .2s, color .2s; }
    html[data-ui="modern"] .ch-pill i { width: 8px; height: 8px; border-radius: 50%; background: var(--t); box-shadow: 0 0 8px var(--t); }
    html[data-ui="modern"] .ch-pill[data-tone="a"], html[data-ui="modern"] .ch-branch[data-tone="a"], html[data-ui="modern"] .ch-tapehead__kind[data-tone="a"] { --t: var(--ch-a); }
    html[data-ui="modern"] .ch-pill[data-tone="b"], html[data-ui="modern"] .ch-branch[data-tone="b"], html[data-ui="modern"] .ch-tapehead__kind[data-tone="b"] { --t: var(--ch-b); }
    html[data-ui="modern"] .ch-pill[data-tone="c"], html[data-ui="modern"] .ch-branch[data-tone="c"], html[data-ui="modern"] .ch-tapehead__kind[data-tone="c"] { --t: var(--ch-c); }
    html[data-ui="modern"] .ch-pill[data-tone="d"], html[data-ui="modern"] .ch-branch[data-tone="d"], html[data-ui="modern"] .ch-tapehead__kind[data-tone="d"] { --t: var(--ch-d); }
    html[data-ui="modern"] .ch-pill[data-tone="e"], html[data-ui="modern"] .ch-branch[data-tone="e"], html[data-ui="modern"] .ch-tapehead__kind[data-tone="e"] { --t: var(--ch-e); }
    html[data-ui="modern"] .ch-pill:hover { background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .ch-pill.is-on { color: #fff; background: color-mix(in srgb, var(--t) 22%, rgba(0, 0, 0, .3)); border-color: color-mix(in srgb, var(--t) 70%, transparent); box-shadow: 0 0 18px color-mix(in srgb, var(--t) 30%, transparent); }
    html[data-ui="modern"] .ch-filter { display: none; margin-left: auto; }
    html[data-ui="modern"] .ch-filter label { display: flex; align-items: center; gap: 8px; font-size: 12px; color: rgba(255, 255, 255, .75); }
    html[data-ui="modern"] .ch-filter select { padding: 6px 10px; border-radius: 999px; font-size: 13px; color: #fff; background: rgba(0, 0, 0, .4); border: 1px solid rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .ch-filter select option { color: #111; }
    @container chdesk (max-width: 720px) {
        html[data-ui="modern"] .ch-pills { display: none; }
        html[data-ui="modern"] .ch-filter { display: block; margin-left: 6px; }
        html[data-ui="modern"] .ch-bar { border-radius: 18px; }
    }
    html[data-ui="modern"] .ch-hint { margin: 10px 4px 14px; font-size: 12px; color: rgba(255, 255, 255, .62); }

    {{-- Layout --}}
    html[data-ui="modern"] .ch-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; align-items: start; }
    @container chdesk (min-width: 900px) { html[data-ui="modern"] .ch-grid { grid-template-columns: 300px minmax(0, 1fr); } }

    {{-- Branches --}}
    html[data-ui="modern"] .ch-branches { padding: 14px 12px 12px; border-radius: 18px; background: var(--ch-glass); -webkit-backdrop-filter: var(--ch-blur); backdrop-filter: var(--ch-blur); border: 1px solid rgba(255, 255, 255, .13); box-shadow: 0 14px 36px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .ch-branches h3 { display: flex; align-items: center; gap: 8px; margin: 0 4px 10px; font-size: 13px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--ch-a); }
    html[data-ui="modern"] .ch-branches ul { display: grid; gap: 4px; max-height: 620px; overflow: auto; }
    html[data-ui="modern"] .ch-branch { --t: var(--ch-a); position: relative; display: grid; grid-template-columns: 14px minmax(0, 1fr); column-gap: 10px; padding: 9px 10px; border-radius: 12px; border: 1px solid transparent; animation: ch-in .45s ease backwards; animation-delay: calc(var(--i) * 40ms); transition: background .2s, border-color .2s; }
    @keyframes ch-in { from { opacity: 0; transform: translateX(-12px); } }
    html[data-ui="modern"] .ch-branch i { grid-row: 1 / 3; align-self: center; width: 10px; height: 10px; border-radius: 50%; background: var(--t); box-shadow: 0 0 10px var(--t); }
    html[data-ui="modern"] .ch-branch__name { font-size: 14px; font-weight: 700; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ch-branch__meta { font-size: 11.5px; color: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .ch-branch:hover { background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .ch-branch.is-on { background: color-mix(in srgb, var(--t) 16%, rgba(0, 0, 0, .3)); border-color: color-mix(in srgb, var(--t) 55%, transparent); box-shadow: 0 0 20px color-mix(in srgb, var(--t) 20%, transparent); }
    html[data-ui="modern"] .ch-none { display: grid; gap: 4px; padding: 8px 6px; font-size: 12.5px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .ch-none b { color: #fff; font-size: 13.5px; }

    {{-- Tape --}}
    html[data-ui="modern"] .ch-tapewrap { min-width: 0; }
    html[data-ui="modern"] .ch-tapehead { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-bottom: 12px; padding: 12px 16px; border-radius: 16px; background: var(--ch-glass); -webkit-backdrop-filter: var(--ch-blur); backdrop-filter: var(--ch-blur); border: 1px solid rgba(255, 255, 255, .13); }
    html[data-ui="modern"] .ch-tapehead__kind { --t: var(--ch-a); padding: 3px 11px; border-radius: 999px; font-size: 11.5px; font-weight: 700; color: var(--t); background: color-mix(in srgb, var(--t) 15%, rgba(0, 0, 0, .3)); border: 1px solid color-mix(in srgb, var(--t) 50%, transparent); }
    html[data-ui="modern"] .ch-tapehead h3 { flex: 1; min-width: 0; font-size: 17px; font-weight: 700; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ch-tapehead__count { font-size: 12px; color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .ch-tapehead__count b { font: 700 15px ui-monospace, Consolas, monospace; color: var(--ch-a); }
    html[data-ui="modern"] .ch-tape { position: relative; display: grid; gap: 14px; padding-left: 38px; }
    html[data-ui="modern"] .ch-tape::before { content: ""; position: absolute; left: 11px; top: 8px; bottom: 8px; width: 3px; border-radius: 3px; background: linear-gradient(180deg, var(--ch-a), rgba(255, 255, 255, .35) 40%, rgba(255, 255, 255, .35)); box-shadow: 0 0 14px rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .ch-tape::after { content: ""; position: absolute; left: 7px; top: 0; width: 11px; height: 36px; border-radius: 8px; background: linear-gradient(180deg, transparent, #fff, transparent); opacity: .85; filter: blur(2px); animation: ch-pulse 4.5s ease-in-out infinite; }
    @keyframes ch-pulse { from { top: 0; opacity: 0; } 15%, 85% { opacity: .8; } to { top: calc(100% - 36px); opacity: 0; } }
    html[data-ui="modern"] .ch-commit { position: relative; animation: ch-in .5s ease backwards; animation-delay: calc(var(--i) * 60ms); }
    html[data-ui="modern"] .ch-commit__node { position: absolute; left: -35px; top: 18px; width: 17px; height: 17px; border-radius: 50%; background: #0b0b0f; border: 3px solid var(--ch-b); box-shadow: 0 0 0 4px rgba(255, 255, 255, .15), 0 0 12px var(--ch-b); }
    html[data-ui="modern"] .ch-commit.is-head .ch-commit__node { border-color: var(--ch-a); background: var(--ch-a); box-shadow: 0 0 0 5px rgba(255, 255, 255, .2), 0 0 20px var(--ch-a); }
    html[data-ui="modern"] .ch-commit__node::after { content: ""; position: absolute; top: 5px; left: 14px; width: 18px; height: 2px; background: rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .ch-commit__card { padding: 13px 16px 14px; border-radius: 16px; background: var(--ch-glass); -webkit-backdrop-filter: var(--ch-blur); backdrop-filter: var(--ch-blur); border: 1px solid rgba(255, 255, 255, .12); box-shadow: 0 12px 30px rgba(0, 0, 0, .3), inset 0 1px 0 rgba(255, 255, 255, .12); transition: border-color .2s, transform .2s; }
    html[data-ui="modern"] .ch-commit.is-head .ch-commit__card { border-color: rgba(255, 255, 255, .5); box-shadow: 0 12px 30px rgba(0, 0, 0, .3), 0 0 26px rgba(255, 255, 255, .16), inset 0 1px 0 rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .ch-commit__card:hover { border-color: rgba(255, 255, 255, .55); }
    html[data-ui="modern"] .ch-commit__top { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    html[data-ui="modern"] .ch-hash { font: 800 17px ui-monospace, "Cascadia Mono", Consolas, monospace; color: var(--ch-b); }
    html[data-ui="modern"] .ch-commit.is-head .ch-hash { color: var(--ch-a); }
    html[data-ui="modern"] .ch-head-badge { padding: 2px 10px; border-radius: 999px; font-size: 11px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; color: #0b0b0f; background: var(--ch-a); text-shadow: none; box-shadow: 0 0 14px rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .ch-src { padding: 2px 9px; border-radius: 6px; font-size: 11px; font-weight: 700; color: rgba(255, 255, 255, .85); background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .ch-src[data-src="rollback"] { color: var(--ch-c); border-color: rgba(255, 255, 255, .5); background: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .ch-src[data-src="baseline"] { color: var(--ch-d); border-color: rgba(255, 255, 255, .5); background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .ch-sha { margin-left: auto; padding: 1px 7px; border-radius: 6px; font: 12px ui-monospace, Consolas, monospace; color: rgba(255, 255, 255, .6); background: rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .ch-commit__who { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 9px; font-size: 13px; }
    html[data-ui="modern"] .ch-avatar { display: inline-grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; font-size: 11px; font-weight: 800; color: #0b0b0f; background: linear-gradient(135deg, var(--ch-a), var(--ch-b)); text-shadow: none; }
    html[data-ui="modern"] .ch-avatar--sys { background: rgba(255, 255, 255, .25); color: #fff; }
    html[data-ui="modern"] .ch-when { font-size: 12px; color: rgba(255, 255, 255, .62); }
    html[data-ui="modern"] .ch-commit__note { margin-top: 7px; font-size: 13px; line-height: 1.45; color: rgba(255, 255, 255, .82); }
    html[data-ui="modern"] .ch-commit__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 11px; }
    html[data-ui="modern"] .ch-roll { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; }
    html[data-ui="modern"] .ch-btn { display: inline-flex; align-items: center; gap: 7px; padding: 6px 13px; border-radius: 999px; font-size: 12.5px; font-weight: 700; cursor: pointer; color: #fff; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .28); transition: background .2s, border-color .2s; }
    html[data-ui="modern"] .ch-btn:hover { background: rgba(255, 255, 255, .22); border-color: var(--ch-b); }
    html[data-ui="modern"] .ch-btn--roll { color: #f4f4f5; border-color: rgba(255, 255, 255, .55); background: rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .ch-btn--roll:hover { background: rgba(255, 255, 255, .25); border-color: var(--ch-c); }
    html[data-ui="modern"] .ch-input { padding: 6px 12px; border-radius: 999px; font-size: 12.5px; color: #fff; background: rgba(0, 0, 0, .4); border: 1px solid rgba(255, 255, 255, .25); min-width: 220px; }
    html[data-ui="modern"] .ch-input::placeholder { color: rgba(255, 255, 255, .5); }

    {{-- Code review --}}
    html[data-ui="modern"] .ch-review { max-height: 460px; overflow: auto; margin-top: 13px; border-radius: 12px; overflow: hidden; background: rgba(2, 6, 14, .6); border: 1px solid rgba(255, 255, 255, .12); animation: ch-open .45s ease backwards; }
    @keyframes ch-open { from { opacity: 0; transform: translateY(-8px); } }
    html[data-ui="modern"] .ch-review__bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; padding: 8px 12px; font-size: 12.5px; background: rgba(255, 255, 255, .07); border-bottom: 1px solid rgba(255, 255, 255, .1); }
    html[data-ui="modern"] .ch-review__bar b { font-family: ui-monospace, Consolas, monospace; color: var(--ch-b); }
    html[data-ui="modern"] .ch-review__stat em { font: 700 12.5px ui-monospace, Consolas, monospace; font-style: normal; margin-left: 8px; }
    html[data-ui="modern"] .ch-plus { color: var(--ch-add); }
    html[data-ui="modern"] .ch-minus { color: var(--ch-del); }
    html[data-ui="modern"] .ch-file { border-bottom: 1px solid rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .ch-file:last-child { border-bottom: 0; }
    html[data-ui="modern"] .ch-file__head { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 6px 12px; font-size: 11.5px; background: rgba(255, 255, 255, .04); color: rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .ch-file__head .ch-path { font: 600 12px ui-monospace, Consolas, monospace; color: #e4e4e7; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ch-file__head > span:last-child { flex: none; font-size: 11px; text-transform: uppercase; letter-spacing: .06em; }
    html[data-ui="modern"] .ch-line { display: grid; grid-template-columns: 28px minmax(0, 1fr); margin: 0; font: 12.5px/1.55 ui-monospace, "Cascadia Mono", Consolas, monospace; text-shadow: none; white-space: pre-wrap; overflow-wrap: anywhere; }
    html[data-ui="modern"] .ch-line b { text-align: center; font-weight: 800; user-select: none; }
    html[data-ui="modern"] .ch-line > span { padding: 2px 10px 2px 4px; font: inherit; background: none; color: inherit; }
    html[data-ui="modern"] .mu-desk-confhist .ch-line { border: 0; border-radius: 0; box-shadow: none; }
    html[data-ui="modern"] .mu-desk-confhist .ch-line--del { background: rgba(251, 113, 133, .16); color: #fecdd3; }
    html[data-ui="modern"] .mu-desk-confhist .ch-line--del b { background: rgba(251, 113, 133, .28); color: var(--ch-del); }
    html[data-ui="modern"] .mu-desk-confhist .ch-line--add { background: rgba(52, 211, 153, .15); color: #bbf7d0; }
    html[data-ui="modern"] .mu-desk-confhist .ch-line--add b { background: rgba(52, 211, 153, .26); color: var(--ch-add); }
    html[data-ui="modern"] .ch-review__none { padding: 12px; font-size: 13px; color: rgba(255, 255, 255, .7); }

    html[data-ui="modern"] .ch-empty { display: grid; justify-items: center; gap: 12px; padding: 50px 20px; text-align: center; border-radius: 18px; color: rgba(255, 255, 255, .8); background: var(--ch-glass); -webkit-backdrop-filter: var(--ch-blur); backdrop-filter: var(--ch-blur); border: 1px dashed rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .ch-empty p { font-size: 15px; font-weight: 600; color: #fff; }

    @container chdesk (max-width: 560px) {
        html[data-ui="modern"] .ch-tape { padding-left: 30px; }
        html[data-ui="modern"] .ch-commit__node { left: -29px; }
        html[data-ui="modern"] .ch-commit__node::after { display: none; }
        html[data-ui="modern"] .ch-input { min-width: 0; width: 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-confhist *, html[data-ui="modern"] .mu-desk-confhist *::before, html[data-ui="modern"] .mu-desk-confhist *::after { animation: none !important; transition: none !important; }
    }
</style>

{{--
    Modern view, Windows sign-in > Account lifecycle: a "Timeline" app. An account's life is a horizontal track (Enabled, Orphan grace,
    Disabled, Deleted) whose arrows carry the real policy numbers; below it a two-step dock (1 Preview, 2 Run) shows what a run WOULD
    change before anything is applied; the policy is an inset grouped settings list with iOS switches. Same routes, field names,
    CSRF, confirmations and permission checks as the classic page, which stays underneath (hidden by data-dir-classic).
    Reads the view's own variables: $s, $counts, $last, $preview, $canManage, $accounts, $state, $filter and the label arrays.
--}}
@php
    $muRep = $last ?? null;
    $muPre = $preview ?? null;
    $muEnforce = ($s['mode'] ?? 'off') === 'enforce';
    $muNum = fn ($v) => (int) ($v ?? 0);
    $muOrphans = $muNum($muRep['accounts']['orphans'] ?? ($muPre['accounts']['orphans'] ?? 0));
    $muStages = [
        ['key' => 'enabled', 'label' => 'Enabled', 'n' => $muNum($counts['enabled'] ?? 0), 'tone' => 'success'],
        ['key' => 'orphan', 'label' => 'Orphans', 'n' => $muOrphans, 'tone' => $muOrphans > 0 ? 'warning' : null],
        ['key' => 'disabled', 'label' => 'Disabled', 'n' => $muNum($counts['disabled'] ?? 0), 'tone' => null],
        ['key' => 'deleted', 'label' => 'Deleted', 'n' => $muNum($counts['deleted'] ?? 0), 'tone' => null],
    ];
    $muLinks = [
        $s['orphan_action'] === 'disable' ? $s['orphan_grace_hours'].' h' : '-',
        '-',
        $s['delete_after_days'] > 0 ? $s['delete_after_days'].' d' : null,
    ];
    $muReports = array_filter(['Last run' => $muRep, 'Last preview' => $muPre]);
@endphp

<section class="mu-only mud mud-lc" data-mu-desk="logon-lifecycle" aria-label="Account lifecycle">
    <header class="mud-head mud-rise">
        <div>
            <p class="mud-eyebrow">Windows sign-in</p>
            <h1 class="mud-title">Account lifecycle</h1>
            <p class="mud-sub">Samba AD accounts follow OpenLDAP</p>
        </div>
        <span class="mud-chip" data-tone="{{ $muEnforce ? 'success' : 'warning' }}">{{ $modeLabels[$s['mode']] ?? $s['mode'] }}</span>
    </header>

    @if (! $muEnforce)
        <div class="mud-lc-warn mu-lg mud-rise" style="--i:1" role="alert">
            <strong>People who lose access in OpenLDAP still have a working Windows account.</strong>
            <span>DMS only reports what it would change. Check a preview, then choose "Make the changes" below.</span>
        </div>
    @endif

    {{-- The track --}}
    <div class="mud-lc-track mu-lg mud-glass--xl mud-rise" style="--i:2" aria-label="Life of an account">
        <ol class="mud-lc-stages">
            @foreach ($muStages as $i => $st)
                <li class="mud-lc-stage" data-stage="{{ $st['key'] }}" style="--k:{{ $i }}">
                    <span class="mud-lc-node" @if ($st['tone']) data-tone="{{ $st['tone'] }}" @endif><b translate="no">{{ $st['n'] }}</b></span>
                    <span class="mud-lc-name">{{ $st['label'] }}</span>
                    @if ($i < 3)
                        <span class="mud-lc-link" aria-hidden="true"><i></i>@if (! empty($muLinks[$i]) && $muLinks[$i] !== '-')<em translate="no">{{ $muLinks[$i] }}</em>@endif</span>
                    @endif
                </li>
            @endforeach
        </ol>
        <p class="mud-hint mud-lc-note">
            @if ($s['delete_after_days'] > 0)Accounts DMS disabled are deleted this many days after the person was deleted: <span translate="no">{{ $s['delete_after_days'] }}</span>.
            @else Never deletes accounts (recommended). Files and Windows profiles are never deleted. @endif
        </p>
    </div>

    {{-- Two-step dock: preview, then run --}}
    <div class="mud-lc-dock mud-rise" style="--i:3">
        <div class="mud-lc-step mu-lg mud-glass" data-step="1">
            <span class="mud-lc-num">1</span>
            <h2>Preview now</h2>
            <p class="mud-hint">A preview reads OpenLDAP data and the managed OU and changes nothing.</p>
            @if ($muPre && empty($muPre['aborted']))
                <dl class="mud-lc-plan">
                    <div><dt>to disable</dt><dd translate="no">{{ $muNum($muPre['planned']['disable'] ?? 0) }}</dd></div>
                    <div><dt>to enable again</dt><dd translate="no">{{ $muNum($muPre['planned']['enable'] ?? 0) }}</dd></div>
                    <div><dt>orphans</dt><dd translate="no">{{ $muNum($muPre['accounts']['orphans'] ?? 0) }}</dd></div>
                </dl>
            @endif
            @if ($canManage)
                <form method="POST" action="{{ route('admin.identity.logon.lifecycle.preview') }}">@csrf<button type="submit" class="mud-btn"><x-icon name="eye" :size="16" /> Preview now</button></form>
            @endif
        </div>
        <span class="mud-lc-arrow" aria-hidden="true"><x-icon name="arrow-right" :size="22" /></span>
        <div class="mud-lc-step mu-lg mud-glass" data-step="2">
            <span class="mud-lc-num">2</span>
            <h2>Run now</h2>
            <p class="mud-hint">Last run</p>
            <p class="mud-lc-when">@if ($muRep && $muRep['finished_at'])<span translate="no">{{ \Illuminate\Support\Carbon::parse($muRep['finished_at'])->diffForHumans() }}</span>@else Never @endif</p>
            @if ($canManage)
                @if ($muEnforce)
                    <form method="POST" action="{{ route('admin.identity.logon.lifecycle.run') }}">@csrf<button type="submit" class="mud-btn mud-btn--primary"><x-icon name="play" :size="16" /> Run now</button></form>
                    <details class="mud-sheet">
                        <summary class="mud-btn mud-btn--sm">Run past the safety limit</summary>
                        <div class="mud-sheet__body">
                            <form method="POST" action="{{ route('admin.identity.logon.lifecycle.run') }}" class="mud-form">
                                @csrf
                                <input type="hidden" name="force" value="1">
                                <label class="mud-field">Type DISABLE to confirm<input name="confirm" autocomplete="off" required maxlength="10"></label>
                                <div class="mud-actions"><button type="submit" class="mud-btn mud-btn--danger">Run anyway</button></div>
                            </form>
                        </div>
                    </details>
                @else
                    <p class="mud-hint">Preview only: every run reports what it would change. Make the changes: AD accounts are disabled and enabled.</p>
                @endif
            @endif
        </div>
    </div>

    {{-- Reports --}}
    @foreach ($muReports as $heading => $r)
        <div class="mu-lg mud-glass mud-rise mud-lc-report" style="--i:4" data-mu-report="{{ $heading === 'Last run' ? 'run' : 'preview' }}">
            <div class="mud-head" style="margin-bottom:10px">
                <h2 class="mud-lc-h">{{ $heading }}</h2>
                <span class="mud-hint" translate="no">{{ \Illuminate\Support\Carbon::parse($r['finished_at'] ?? $r['started_at'])->format('Y-m-d H:i') }}</span>
            </div>
            @if ($r['aborted'])
                <div class="mud-lc-warn" role="alert" data-tone="danger"><strong>Stopped, nothing was changed in AD.</strong><span>{{ $r['aborted'] }}</span></div>
            @else
                <p>@if ($r['dry_run'])<span class="mud-chip">Preview, nothing was changed</span>@else<span class="mud-chip" data-tone="success">Changes made</span>@endif</p>
                <ul class="mud-lc-figs">
                    <li><b translate="no">{{ $r['accounts']['total'] }}</b> accounts in the managed OU</li>
                    <li><b translate="no">{{ $r['accounts']['in_line'] }}</b> already in line</li>
                    <li><b translate="no">{{ $r['planned']['disable'] ?? 0 }}</b> to disable</li>
                    <li><b translate="no">{{ $r['planned']['enable'] ?? 0 }}</b> to enable again</li>
                    <li><b translate="no">{{ $r['accounts']['orphans'] }}</b> orphans</li>
                    <li @if ($r['done']['failed'] > 0) class="is-bad" @endif><b translate="no">{{ $r['done']['failed'] }}</b> failed</li>
                </ul>
                @if (($r['role_rules'] ?? 0) > 0 || ! empty($r['planned']['place']) || ! empty($r['planned']['group_add']) || ! empty($r['planned']['group_remove']))
                    <ul class="mud-lc-figs">
                        <li><b translate="no">{{ $r['role_rules'] ?? 0 }}</b> role rules in effect</li>
                        <li><b translate="no">{{ $r['planned']['place'] ?? 0 }}</b> to move to their role OU</li>
                        <li><b translate="no">{{ $r['planned']['group_add'] ?? 0 }}</b> group additions</li>
                        <li><b translate="no">{{ $r['planned']['group_remove'] ?? 0 }}</b> group removals</li>
                        <li><b translate="no">{{ $r['accounts']['placed_elsewhere'] ?? 0 }}</b> left in another OU</li>
                    </ul>
                @endif
                @if (! empty($r['placement_aborted']))
                    <div class="mud-lc-warn" role="alert"><strong>Role rules were not applied in this run.</strong><span>{{ $r['placement_aborted'] }}</span></div>
                @endif
            @endif
            @if (! empty($r['changes']))
                <ul class="mud-group mud-lc-changes">
                    @foreach ($r['changes'] as $c)
                        @php $c = is_array($c) ? $c : ['kind' => 'note', 'sam' => (string) $c]; @endphp
                        <li>
                            <span class="mud-row__main"><strong translate="no">{{ $c['sam'] }}</strong>
                                <small>@if (isset($c['detail']) && isset($reasonLabels[$c['detail']])){{ $reasonLabels[$c['detail']] }}@elseif (isset($c['detail']))<span translate="no">{{ $c['detail'] }}</span>@endif
                                    @isset($c['error']) <code>{{ $c['error'] }}</code>@endisset</small></span>
                            <span class="mud-chip" @if (in_array($c['kind'], ['failed'], true)) data-tone="danger" @elseif (in_array($c['kind'], ['disable', 'delete', 'orphan'], true)) data-tone="warning" @endif>{{ $kindLabels[$c['kind']] ?? $c['kind'] }}</span>
                        </li>
                    @endforeach
                </ul>
                @if (! empty($r['changes_truncated']))<p class="mud-hint" style="margin-top:8px">Only the first 200 lines are shown.</p>@endif
            @endif
        </div>
    @endforeach

    {{-- Policy: inset grouped settings --}}
    <form method="POST" action="{{ route('admin.identity.logon.lifecycle.update') }}" class="mud-lc-policy mud-rise" style="--i:5">
        @csrf
        <p class="mud-group-label">What DMS does</p>
        <div class="mud-lc-modes" role="radiogroup" aria-label="Mode">
            @foreach ($modeLabels as $k => $label)
                <label class="mud-lc-mode"><input type="radio" name="mode" value="{{ $k }}" @checked(old('mode', $s['mode']) === $k) @disabled(! $canManage)><span>{{ $label }}</span></label>
            @endforeach
        </div>
        <p class="mud-hint" style="margin:8px 6px 0">Only accounts inside the managed OU of the Samba AD connection are touched. Files and Windows profiles are never deleted.</p>
        <ul class="mud-group" style="margin-top:12px">
            <li><span class="mud-row__main"><strong>Run every (minutes)</strong><small>The longest time a person keeps Windows access after losing it in OpenLDAP is this plus the directory sync interval. DMS also runs right after every successful sync.</small></span>
                <input class="mud-num" type="number" name="interval_minutes" min="5" max="1440" value="{{ old('interval_minutes', $s['interval_minutes']) }}" @disabled(! $canManage)></li>
            <li><span class="mud-row__main"><strong>Newest sync it trusts (hours)</strong><small>If the last OpenLDAP sync is older, or was stopped, DMS changes nothing.</small></span>
                <input class="mud-num" type="number" name="max_sync_age_hours" min="1" max="168" value="{{ old('max_sync_age_hours', $s['max_sync_age_hours']) }}" @disabled(! $canManage)></li>
            <li><span class="mud-row__main"><strong>Enable the account again when the person is active in OpenLDAP again</strong><small>Only accounts DMS disabled. An account someone disabled in AD stays disabled.</small></span>
                <span class="mud-switch"><input type="hidden" name="reenable" value="0"><input type="checkbox" name="reenable" value="1" @checked(old('reenable', $s['reenable'])) @disabled(! $canManage)><i></i></span></li>
            <li><span class="mud-row__main"><strong>Sign the person out of the computers where they signed in during the last 12 hours</strong><small>Needs agent 1.9.0 or newer; older agents are skipped.</small></span>
                <span class="mud-switch"><input type="hidden" name="logoff_sessions" value="0"><input type="checkbox" name="logoff_sessions" value="1" @checked(old('logoff_sessions', $s['logoff_sessions'])) @disabled(! $canManage)><i></i></span></li>
        </ul>

        <p class="mud-group-label">Quarantine and deletion</p>
        <ul class="mud-group">
            <li><span class="mud-row__main"><strong>Move disabled accounts to a quarantine OU, and back when they are enabled again</strong></span>
                <span class="mud-switch"><input type="hidden" name="move_disabled" value="0"><input type="checkbox" name="move_disabled" value="1" @checked(old('move_disabled', $s['move_disabled'])) @disabled(! $canManage)><i></i></span></li>
            <li class="mud-lc-stack"><span class="mud-row__main"><strong>Quarantine OU</strong><small>Must be inside the managed OU. Empty: OU=Disabled by DMS inside the managed OU.</small></span>
                <input class="mud-wide-in" name="quarantine_ou" maxlength="500" value="{{ old('quarantine_ou', $s['quarantine_ou']) }}" placeholder="OU=Disabled by DMS,OU=DMS Managed Users,DC=example,DC=org" @disabled(! $canManage) aria-label="Quarantine OU"></li>
            <li><span class="mud-row__main"><strong>Delete accounts this many days after the person was deleted</strong><small>0: never delete (recommended). Only accounts DMS disabled. The Windows profile and files are not touched.</small></span>
                <input class="mud-num" type="number" name="delete_after_days" min="0" max="3650" value="{{ old('delete_after_days', $s['delete_after_days']) }}" @disabled(! $canManage)></li>
        </ul>

        <p class="mud-group-label">Orphans and safety limits</p>
        <ul class="mud-group">
            <li><span class="mud-row__main"><strong>Orphan accounts</strong><small>Accounts DMS aligned that no person from OpenLDAP matches any more.</small></span>
                <select class="mud-num mud-sel" name="orphan_action" @disabled(! $canManage) aria-label="Orphan accounts">
                    <option value="report" @selected(old('orphan_action', $s['orphan_action']) === 'report')>Report only</option>
                    <option value="disable" @selected(old('orphan_action', $s['orphan_action']) === 'disable')>Disable after the grace period</option>
                </select></li>
            <li><span class="mud-row__main"><strong>Grace period for orphans (hours)</strong></span>
                <input class="mud-num" type="number" name="orphan_grace_hours" min="1" max="720" value="{{ old('orphan_grace_hours', $s['orphan_grace_hours']) }}" @disabled(! $canManage)></li>
            <li><span class="mud-row__main"><strong>Most accounts per run</strong><small>A run that would disable more stops, unless the share below allows more.</small></span>
                <input class="mud-num" type="number" name="max_changes_per_run" min="1" max="100000" value="{{ old('max_changes_per_run', $s['max_changes_per_run']) }}" @disabled(! $canManage)></li>
            <li><span class="mud-row__main"><strong>Or this share of enabled accounts (%)</strong></span>
                <input class="mud-num" type="number" name="max_percent_per_run" min="1" max="100" value="{{ old('max_percent_per_run', $s['max_percent_per_run']) }}" @disabled(! $canManage)></li>
        </ul>
        @if ($canManage)<div class="mud-actions" style="margin-top:14px"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="check" :size="16" /> Save settings</button></div>@endif
    </form>

    {{-- Accounts --}}
    <div class="mud-lc-accounts mud-rise" style="--i:6" data-mu-accounts>
        <div class="mud-head" style="margin:22px 0 10px">
            <h2 class="mud-lc-h">Accounts</h2>
            <nav class="mud-seg" aria-label="Accounts">
                <a href="{{ route('admin.identity.logon.lifecycle') }}" class="{{ $state === null && $filter === null ? 'is-on' : '' }}">All</a>
                @foreach ($stateLabels as $k => $label)
                    <a href="{{ route('admin.identity.logon.lifecycle', ['state' => $k]) }}" class="{{ $state === $k ? 'is-on' : '' }}">{{ $label }}</a>
                @endforeach
                <a href="{{ route('admin.identity.logon.lifecycle', ['filter' => 'problems']) }}" class="{{ $filter === 'problems' ? 'is-on' : '' }}">Errors and orphans</a>
            </nav>
        </div>
        @if ($accounts->count() === 0)
            <div class="mu-lg mud-glass"><div class="mud-empty"><x-icon name="users" :size="30" /><h3>No accounts yet.</h3><p>They appear after the first preview or run.</p></div></div>
        @else
            <ul class="mud-group">
                @foreach ($accounts as $a)
                    <li>
                        <span class="mud-av" translate="no">{{ mb_strtoupper(mb_substr((string) $a->sam_account_name, 0, 2)) }}</span>
                        <span class="mud-row__main">
                            <strong translate="no">{{ $a->sam_account_name }}</strong>
                            <small>@if ($a->user)<span translate="no">{{ $a->user->display_name ?: $a->user->username }}</span>@else Orphan @endif
                                @if ($a->disabled_reason) &middot; {{ $reasonLabels[$a->disabled_reason] ?? $a->disabled_reason }}@endif
                                @if ($a->last_changed_at) &middot; <span translate="no">{{ $a->last_changed_at->format('Y-m-d H:i') }}</span>@endif</small>
                            @if ($a->last_error)<small class="is-bad"><code>{{ $a->last_error }}</code></small>@endif
                        </span>
                        <span class="mud-chip" data-tone="{{ ['enabled' => 'success', 'disabled' => 'warning', 'deleted' => 'danger'][$a->state] ?? 'none' }}">{{ $stateLabels[$a->state] ?? $a->state }}</span>
                    </li>
                @endforeach
            </ul>
            <div class="mud-pager">{{ $accounts->links() }}</div>
        @endif
    </div>
</section>

<style>
    html[data-ui="modern"] .mud-lc-warn { display: grid; gap: 4px; margin-bottom: 14px; padding: 14px 18px; border-radius: var(--lg-r-md); font-size: 14px; line-height: 1.45; border-left: 3px solid var(--lg-warn); background: rgba(255, 255, 255, .08); color: var(--lg-text); }
    html[data-ui="modern"] .mud-lc-warn[data-tone="danger"] { border-left-color: var(--lg-bad); }
    html[data-ui="modern"] .mud-lc-warn span { color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-lc-track { margin-bottom: 14px; overflow: hidden; }
    html[data-ui="modern"] .mud-lc-stages { list-style: none; margin: 0; padding: 6px 0 4px; display: grid; grid-template-columns: repeat(4, 1fr); }
    html[data-ui="modern"] .mud-lc-stage { position: relative; display: grid; justify-items: center; gap: 10px; animation: mud-rise .6s var(--lg-spring) backwards; animation-delay: calc(var(--k) * 120ms + .2s); }
    html[data-ui="modern"] .mud-lc-node { display: grid; place-items: center; width: 74px; height: 74px; border-radius: 50%; background: rgba(255, 255, 255, .1); border: 2px solid rgba(255, 255, 255, .5); position: relative; z-index: 1; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .4), 0 8px 22px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mud-lc-node b { font-size: 24px; font-weight: 750; letter-spacing: -.03em; }
    html[data-ui="modern"] .mud-lc-node[data-tone="success"] { border-color: var(--lg-ok); }
    html[data-ui="modern"] .mud-lc-node[data-tone="warning"] { border-color: var(--lg-warn); animation: mud-pulse 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mud-lc-name { font-size: 14px; font-weight: 650; color: var(--lg-text); }
    html[data-ui="modern"] .mud-lc-link { position: absolute; top: 37px; left: calc(50% + 44px); width: calc(100% - 88px); height: 0; z-index: 0; }
    html[data-ui="modern"] .mud-lc-link i { position: absolute; left: 0; right: 0; top: 0; height: 2px; border-radius: 2px; background: repeating-linear-gradient(90deg, rgba(255, 255, 255, .6) 0 8px, transparent 8px 14px); background-size: 28px 2px; animation: mud-lc-flow 1.6s linear infinite; }
    html[data-ui="modern"] .mud-lc-link em { position: absolute; left: 50%; top: -26px; transform: translateX(-50%); padding: 2px 10px; border-radius: 999px; background: rgba(0, 0, 0, .35); font-size: 12px; font-style: normal; font-weight: 650; color: var(--lg-text-2); white-space: nowrap; }
    @keyframes mud-lc-flow { to { background-position: 28px 0; } }
    html[data-ui="modern"] .mud-lc-note { margin-top: 18px; text-align: center; }
    html[data-ui="modern"] .mud-lc-dock { display: grid; grid-template-columns: 1fr auto 1fr; align-items: stretch; gap: 12px; margin-bottom: 14px; }
    html[data-ui="modern"] .mud-lc-step { display: grid; gap: 10px; align-content: start; justify-items: start; }
    html[data-ui="modern"] .mud-lc-step h2 { font-size: 20px; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"] .mud-lc-num { display: grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; background: var(--lg-control-on); color: var(--lg-on-light); font-weight: 750; font-size: 14px; }
    html[data-ui="modern"] .mud-lc-arrow { align-self: center; color: var(--lg-text-3); }
    html[data-ui="modern"] .mud-lc-when { font-size: 22px; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"] .mud-lc-plan { display: flex; flex-wrap: wrap; gap: 8px; margin: 0; }
    html[data-ui="modern"] .mud-lc-plan div { padding: 8px 14px; border-radius: 14px; background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .mud-lc-plan dt { font-size: 12px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mud-lc-plan dd { margin: 0; font-size: 22px; font-weight: 750; }
    html[data-ui="modern"] .mud-lc-report { margin-bottom: 14px; }
    html[data-ui="modern"] .mud-lc-h { font-size: 20px; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"] .mud-lc-figs { list-style: none; margin: 12px 0 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 8px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-lc-figs li { padding: 10px 14px; border-radius: 14px; background: rgba(255, 255, 255, .07); }
    html[data-ui="modern"] .mud-lc-figs b { display: block; font-size: 22px; font-weight: 750; color: var(--lg-text); letter-spacing: -.02em; }
    html[data-ui="modern"] .mud-lc-figs .is-bad b, html[data-ui="modern"] .mud .is-bad { color: var(--lg-bad); }
    html[data-ui="modern"] .mud-lc-changes { margin-top: 14px; max-height: 360px; overflow: auto; }
    html[data-ui="modern"] .mud-lc-modes { display: flex; flex-wrap: wrap; gap: 4px; padding: 4px; border-radius: 999px; background: rgba(0, 0, 0, .28); border: 1px solid var(--lg-sep); width: fit-content; max-width: 100%; }
    html[data-ui="modern"] .mud-lc-mode { position: relative; }
    html[data-ui="modern"] .mud-lc-mode input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
    html[data-ui="modern"] .mud-lc-mode span { display: block; padding: 9px 18px; border-radius: 999px; font-size: 14px; font-weight: 600; color: var(--lg-text-2); transition: background-color .25s var(--lg-spring), color .2s; }
    html[data-ui="modern"] .mud-lc-mode input:checked + span { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mud-lc-mode input:focus-visible + span { outline: 2px solid #f5f5f7; outline-offset: 2px; }
    html[data-ui="modern"] .mud-num { flex: none; width: 110px; min-height: 40px; padding: 6px 12px; border-radius: 12px; text-align: right; font: 600 15px/1 var(--lg-font); }
    html[data-ui="modern"] .mud-sel { width: auto; max-width: 230px; text-align: left; }
    html[data-ui="modern"] .mud-lc-stack { flex-wrap: wrap; }
    html[data-ui="modern"] .mud-wide-in { flex: 1 1 100%; min-height: 40px; padding: 6px 12px; border-radius: 12px; font: 500 13px/1.2 ui-monospace, Consolas, monospace; }
    html[data-ui="modern"] .mud-lc-accounts .mud-row__main small { display: block; }
    @media (max-width: 760px) {
        html[data-ui="modern"] .mud-lc-stages { grid-template-columns: 1fr 1fr; row-gap: 22px; }
        html[data-ui="modern"] .mud-lc-link { display: none; }
        html[data-ui="modern"] .mud-lc-dock { grid-template-columns: 1fr; }
        html[data-ui="modern"] .mud-lc-arrow { transform: rotate(90deg); justify-self: center; }
        html[data-ui="modern"] .mud-num { width: 96px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mud-lc-stage, html[data-ui="modern"] .mud-lc-link i, html[data-ui="modern"] .mud-lc-node { animation: none !important; }
    }
</style>

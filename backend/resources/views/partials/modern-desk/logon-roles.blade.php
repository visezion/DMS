{{--
    Modern view, Windows sign-in > Role rules: a "Rules" app. Every rule is a card that reads like a sentence: IF chips (the conditions and
    exceptions) then THEN chips (the OU and security groups it gives). Rules that wait for a second administrator rise to a lane at the top.
    The approval forms (request with a reason + own password, decide with a reason + own password, never faked), delete (with its
    confirmation) and the New rule sheet keep the classic routes, field names and checks. Reads the view's own variables ($rules,
    $states, $groups, $memberCounts, $canManage, $canApprove, $edit, $test, $attributeNames) and the helpers the classic page defines
    above it ($opLabels, $statusLabels, $conds, $excs, $form, $describe). Conditions are matched server side on OpenLDAP data: this
    page only displays and submits them; it never decides who gets rights.
--}}
@php
    $muPending = collect($rules)->filter(fn ($r) => ($states[$r->id]['status'] ?? 'off') === 'pending')->values();
    $ruleCounts = ['active' => 0, 'waiting' => 0];
    foreach ($rules as $r0) { $st0 = $states[$r0->id]['status'] ?? 'off'; if ($st0 === 'active') { $ruleCounts['active']++; } elseif (in_array($st0, ['pending', 'needs_request'], true)) { $ruleCounts['waiting']++; } }
    $muTone = ['active' => 'success', 'pending' => 'warning', 'needs_request' => 'warning', 'rejected' => 'danger', 'off' => null];
@endphp

<section class="mu-only mud mud-rl" data-mu-desk="logon-roles" aria-label="Role rules">
    <header class="mud-head mud-rise">
        <div>
            <p class="mud-eyebrow">Windows sign-in</p>
            <h1 class="mud-title">Role rules</h1>
            <p class="mud-sub">OU and security groups per role in Samba AD</p>
        </div>
        @if ($canManage)
            <a class="mud-btn mud-btn--primary" href="#mud-rl-sheet" data-mud-rl-open><x-icon name="plus" :size="16" /> New rule</a>
        @endif
    </header>

    <div class="mud-rl-meter mud-rise" style="--i:1" data-mu-role-summary>
        <span class="mu-lg"><b translate="no">{{ count($rules) }}</b> Rules</span>
        <span class="mu-lg"><b translate="no">{{ $ruleCounts['active'] }}</b> In effect</span>
        <span class="mu-lg" @if ($ruleCounts['waiting'] > 0) data-warn="1" @endif><b translate="no">{{ $ruleCounts['waiting'] }}</b> Waiting for approval</span>
        <span class="mu-lg"><b translate="no">{{ count($groups) }}</b> DMS security groups</span>
    </div>

    <div class="mud-rl-note mu-lg mud-rise" style="--i:2">
        <x-icon name="info" :size="18" />
        <div>
            <p>Rules decide, from OpenLDAP data, which OU inside the managed OU and which DMS security groups a person's Samba AD account gets. Link user Group Policy to those OUs or filter it by those groups, so participants, hosts and staff get different settings on the same PC.</p>
            <p>The account lifecycle applies the rules: run a preview there first. Rules that give administrator rights take effect after you confirm them with your password; every later edit needs a new confirmation.</p>
        </div>
    </div>

    <p class="mud-group-label">Rules</p>
    <p class="mud-hint" style="margin:-4px 6px 12px">Lowest priority number first. The first matching rule with a target OU decides the OU; the groups of all matching rules are combined.</p>

    @if ($muPending->isNotEmpty())
        <p class="mud-rl-lane" data-mu-pending><span class="mud-chip" data-tone="warning">Waiting for approval</span></p>
    @endif

    <div class="mud-rl-list">
        @forelse ($rules as $i => $rule)
            @php $st = $states[$rule->id]; @endphp
            <article class="mud-rl-card mu-lg mud-rise" style="--i:{{ min($i + 3, 12) }}" data-mu-role-rule="{{ $rule->id }}" data-status="{{ $st['status'] }}">
                <header class="mud-rl-card__head">
                    <span class="mud-rl-prio" translate="no" title="Priority">{{ $rule->priority }}</span>
                    <div class="mud-row__main">
                        <strong translate="no">{{ $rule->name }}</strong>
                        @if ($rule->description)<small translate="no">{{ $rule->description }}</small>@endif
                    </div>
                    @if ($rule->privileged)<span class="mud-chip" data-tone="danger">Administrator rights</span>@endif
                    <span class="mud-chip" @if ($muTone[$st['status']] ?? null) data-tone="{{ $muTone[$st['status']] }}" @endif>{{ $statusLabels[$st['status']] ?? $st['status'] }}</span>
                </header>

                <div class="mud-rl-sentence">
                    <div class="mud-rl-if">
                        <span class="mud-rl-kw">{{ ($rule->conditions['match'] ?? 'all') === 'any' ? 'Any of:' : 'All of:' }}</span>
                        <div class="mud-rl-chips">
                            @foreach ($rule->conditions['conditions'] ?? [] as $c)<span class="mud-rl-pill" translate="no">{{ $describe($c) }}</span>@endforeach
                        </div>
                        @if (! empty($rule->exceptions))
                            <span class="mud-rl-kw">Except:</span>
                            <div class="mud-rl-chips">@foreach ($rule->exceptions as $c)<span class="mud-rl-pill mud-rl-pill--not" translate="no">{{ $describe($c) }}</span>@endforeach</div>
                        @endif
                    </div>
                    <span class="mud-rl-arrow" aria-hidden="true"><x-icon name="arrow-right" :size="22" /></span>
                    <div class="mud-rl-then">
                        @if ($rule->target_ou)<span class="mud-rl-kw">OU:</span><div class="mud-rl-chips"><span class="mud-rl-pill mud-rl-pill--ou" translate="no">{{ $rule->target_ou }}</span></div>@endif
                        @if (! empty($rule->ad_groups))
                            <span class="mud-rl-kw">Groups:</span>
                            <div class="mud-rl-chips">@foreach ($rule->ad_groups as $g)<span class="mud-rl-pill mud-rl-pill--grp" translate="no">{{ $g }}</span>@endforeach</div>
                        @endif
                    </div>
                </div>

                @if ($st['status'] !== 'active' && $st['status'] !== 'off')<p class="mud-hint">{{ $st['message'] }}</p>@endif
                @if ($st['approval']?->decision_note && in_array($st['status'], ['active', 'rejected'], true))<p class="mud-hint" translate="no">{{ $st['approval']->decision_note }}</p>@endif

                @if ($canManage || $canApprove)
                    <footer class="mud-rl-foot">
                        @if ($canManage)
                            <a class="mud-btn mud-btn--sm" href="{{ route('admin.identity.logon.roles', ['edit' => $rule->id]) }}"><x-icon name="pencil" :size="14" /> Edit</a>
                            <form method="POST" action="{{ route('admin.identity.logon.roles.destroy', $rule) }}" onsubmit="return confirm('Delete this rule? Group memberships it gave are removed at the next run.')">@csrf<button type="submit" class="mud-btn mud-btn--sm mud-btn--danger"><x-icon name="trash-2" :size="14" /> Delete</button></form>
                            @if (in_array($st['status'], ['needs_request', 'rejected'], true))
                                <form method="POST" action="{{ route('admin.identity.logon.roles.request', $rule) }}" class="mud-rl-approve" data-role-request>
                                    @csrf
                                    <input name="reason" required minlength="5" maxlength="1000" placeholder="Why these people need these rights" aria-label="Why these people need these rights">
                                    <x-ui.confirm-password />
                                    <button type="submit" class="mud-btn mud-btn--sm">Confirm with your password</button>
                                </form>
                            @endif
                        @endif
                        @if ($canApprove && $st['status'] === 'pending')
                            <form method="POST" action="{{ route('admin.identity.logon.roles.decide', $rule) }}" class="mud-rl-approve" data-role-decide>
                                @csrf
                                <p class="mud-hint" style="flex:1 1 100%">Asked: <span translate="no">{{ $st['approval']->reason }}</span></p>
                                <input name="reason" required minlength="5" maxlength="1000" placeholder="Your reason" aria-label="Your reason">
                                <x-ui.confirm-password />
                                <button type="submit" name="decision" value="approve" class="mud-btn mud-btn--sm mud-btn--primary">Approve</button>
                                <button type="submit" name="decision" value="reject" class="mud-btn mud-btn--sm mud-btn--danger">Refuse</button>
                            </form>
                        @endif
                    </footer>
                @endif
            </article>
        @empty
            <div class="mu-lg mud-glass"><div class="mud-empty"><x-icon name="users" :size="30" /><h3>No rules yet.</h3><p>Without rules every account stays in the managed OU and gets no DMS groups.</p></div></div>
        @endforelse
    </div>

    {{-- Test a person --}}
    <div class="mud-rl-test mu-lg mud-glass mud-rise" style="--i:4">
        <h2 class="mud-lc-h">Test a person</h2>
        <p class="mud-hint">What the rules in effect give one person (approved rules only). Nothing is changed.</p>
        <form method="GET" action="{{ route('admin.identity.logon.roles') }}" class="mud-rl-search">
            <x-icon name="search" :size="16" />
            <input name="test" value="{{ $testName }}" maxlength="190" required placeholder="User name" aria-label="User name">
            <button type="submit" class="mud-btn mud-btn--sm mud-btn--primary">Test</button>
        </form>
        @if ($test !== null)
            <div class="mud-rl-result" data-mu-role-test>
                @if ($test['person'] === null)
                    <p>No person with that user name.</p>
                @else
                    <p><strong translate="no">{{ $test['person']->display_name ?: $test['person']->username }}</strong> @if ($test['person']->state !== 'active')<span class="mud-chip" data-tone="warning">Not active: rules are not applied</span>@endif</p>
                    <p>OU: @if ($test['result']['ou'])<code translate="no">{{ $test['result']['ou'] }}</code> (rule <span translate="no">{{ $test['result']['ou_rule'] }}</span>)@else the managed OU itself (no rule gives an OU)@endif</p>
                    <p>Groups: @forelse ($test['result']['groups'] as $g => $ruleName)<span class="mud-rl-pill mud-rl-pill--grp" translate="no">{{ $g }} ({{ $ruleName }})</span> @empty none @endforelse</p>
                @endif
            </div>
        @endif
    </div>

    {{-- New / edit rule sheet --}}
    @if ($canManage)
        <details class="mud-sheet mud-rl-sheet" id="mud-rl-sheet" @if ($form || $errors->any()) open @endif data-mu-role-rule-form>
            <summary class="mud-btn">{{ $form ? 'Edit rule' : 'New rule' }}</summary>
            <div class="mud-sheet__body mu-lg mud-glass--xl">
                <form method="POST" action="{{ $form ? route('admin.identity.logon.roles.update', $form) : route('admin.identity.logon.roles.store') }}" class="mud-rl-form">
                    @csrf
                    <p class="mud-group-label" style="margin-top:0">Name the rule</p>
                    <div class="mud-form">
                        <label class="mud-field">Name<input name="name" required maxlength="120" value="{{ old('name', $form?->name) }}"></label>
                        <label class="mud-field">Priority<input type="number" name="priority" min="1" max="100000" value="{{ old('priority', $form?->priority ?? 100) }}"><span class="mud-hint">Lower runs first.</span></label>
                        <label class="mud-field mud-wide">Description (optional)<input name="description" maxlength="1000" value="{{ old('description', $form?->description) }}"></label>
                    </div>
                    <ul class="mud-group" style="margin-top:12px"><li><span class="mud-row__main"><strong>Turned on</strong></span>
                        <span class="mud-switch"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $form?->enabled ?? true))><i></i></span></li></ul>

                    <p class="mud-group-label">Choose who it applies to</p>
                    <div class="mud-rl-when">
                        <strong>When</strong>
                        <select name="match" aria-label="When">
                            <option value="all" @selected(old('match', $form?->conditions['match'] ?? 'all') === 'all')>all of these are true</option>
                            <option value="any" @selected(old('match', $form?->conditions['match'] ?? 'all') === 'any')>any of these is true</option>
                        </select>
                    </div>
                    @foreach ($conds as $c)
                        <div class="mud-rl-cond">
                            <input class="mono" name="cond_attribute[]" list="mud-rl-attrs" value="{{ $c['attribute'] }}" maxlength="70" aria-label="Attribute">
                            <select name="cond_op[]" aria-label="Operator">@foreach ($opLabels as $k => $label)<option value="{{ $k }}" @selected($c['op'] === $k)>{{ $label }}</option>@endforeach</select>
                            <input name="cond_value[]" value="{{ $c['value'] }}" maxlength="500" aria-label="Value">
                        </div>
                    @endforeach
                    <p class="mud-hint">group: a synced directory group (nested membership counts). username, department, title, location, employee_id, email, ou, or attr.&lt;name&gt; for an extra attribute the directory source copies. "has the value" checks one value of an attribute with several values.</p>

                    <p class="mud-group-label">Except when any of these is true (optional)</p>
                    @foreach ($excs as $c)
                        <div class="mud-rl-cond">
                            <input class="mono" name="exc_attribute[]" list="mud-rl-attrs" value="{{ $c['attribute'] }}" maxlength="70" aria-label="Attribute">
                            <select name="exc_op[]" aria-label="Operator">@foreach ($opLabels as $k => $label)<option value="{{ $k }}" @selected($c['op'] === $k)>{{ $label }}</option>@endforeach</select>
                            <input name="exc_value[]" value="{{ $c['value'] }}" maxlength="500" aria-label="Value">
                        </div>
                    @endforeach

                    <p class="mud-group-label">Choose what they get</p>
                    <div class="mud-form">
                        <label class="mud-field">Target OU inside the managed OU<input name="target_ou" maxlength="500" value="{{ old('target_ou', $form?->target_ou) }}"><span class="mud-hint">Levels separated by /, for example Participants/Team 1. DMS creates the OUs. Empty: the rule does not move anybody.</span></label>
                        <label class="mud-field">DMS security groups<input name="ad_groups" maxlength="1000" list="mud-rl-groups" value="{{ old('ad_groups', implode(', ', $form?->ad_groups ?? [])) }}"><span class="mud-hint">Comma-separated. Created in OU=DMS Groups. Built-in AD groups are refused.</span></label>
                    </div>
                    <ul class="mud-group" style="margin-top:12px"><li><span class="mud-row__main"><strong>This rule gives administrator rights (for example its group is made a local administrator through Group Policy)</strong>
                        <small>You confirm it with your password (again after every edit), and it must require a named directory group or list the people. Groups whose name contains admin, operator, owner, root or sudo are always treated this way.</small></span>
                        <span class="mud-switch"><input type="hidden" name="privileged" value="0"><input type="checkbox" name="privileged" value="1" @checked(old('privileged', $form?->privileged))><i></i></span></li></ul>

                    <p class="mud-group-label">Confirm</p>
                    <div class="mud-form">
                        <label class="mud-field">Confirm with your password<input type="password" name="confirm_password" autocomplete="current-password"><span class="mud-hint">Needed when the rule gives administrator rights, and again after every edit of such a rule.</span>@error('confirm_password')<span class="mud-err">{{ $message }}</span>@enderror</label>
                    </div>

                    <div class="mud-actions" style="margin-top:16px">
                        <button type="submit" class="mud-btn mud-btn--primary"><x-icon name="check" :size="16" /> Save rule</button>
                        @if ($form)<a class="mud-btn" href="{{ route('admin.identity.logon.roles') }}">Cancel</a>@endif
                    </div>
                    <datalist id="mud-rl-attrs">@foreach ($attributeNames as $a)<option value="{{ $a }}">@endforeach</datalist>
                    <datalist id="mud-rl-groups">@foreach ($groups as $g)<option value="{{ $g->name }}">@endforeach</datalist>
                </form>
            </div>
        </details>
    @endif

    {{-- Security groups --}}
    <p class="mud-group-label">DMS security groups</p>
    <p class="mud-hint" style="margin:-4px 6px 10px">Groups DMS created in OU=DMS Groups for the rules. DMS removes only the members it added; members someone added by hand stay. Groups are never deleted.</p>
    @if ($groups->isEmpty())
        <p class="mud-hint" style="margin-left:6px">None yet. They are created at the first account lifecycle run with rules.</p>
    @else
        <ul class="mud-group" data-mu-role-groups>
            @foreach ($groups as $g)
                <li>
                    <span class="mud-row__main"><strong translate="no">{{ $g->name }}</strong><small translate="no">{{ $g->dn }}</small>
                        <small>Members DMS added: <span translate="no">{{ $memberCounts[$g->id] ?? 0 }}</span> &middot; Last used <span translate="no">{{ $g->last_seen_at?->format('Y-m-d H:i') ?? '-' }}</span></small></span>
                    @if ($g->privileged)<span class="mud-chip" data-tone="danger">Administrator rights</span>@endif
                </li>
            @endforeach
        </ul>
    @endif
</section>

<script>
    (function () {
        // "New rule" opens the sheet and scrolls to it.
        document.querySelectorAll('[data-mud-rl-open]').forEach(function (a) {
            a.addEventListener('click', function (e) {
                var d = document.getElementById('mud-rl-sheet');
                if (!d) return;
                e.preventDefault();
                d.open = true;
                d.scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
        });
    })();
</script>

<style>
    html[data-ui="modern"] .mud-rl-meter { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
    html[data-ui="modern"] .mud-rl-meter > span { display: inline-flex; align-items: baseline; gap: 8px; padding: 10px 18px; border-radius: 999px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-rl-meter b { font-size: 22px; font-weight: 750; letter-spacing: -.02em; color: var(--lg-text); }
    html[data-ui="modern"] .mud-rl-meter > span[data-warn] b { color: var(--lg-warn); }
    html[data-ui="modern"] .mud-rl-note { display: flex; gap: 12px; padding: 14px 18px; border-radius: var(--lg-r-md); font-size: 14px; line-height: 1.5; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-rl-note p + p { margin-top: 6px; }
    html[data-ui="modern"] .mud-rl-lane { margin: 0 6px 8px; }
    html[data-ui="modern"] .mud-rl-list { display: grid; gap: 12px; }
    html[data-ui="modern"] .mud-rl-card { display: grid; gap: 14px; padding: 18px 20px; border-radius: var(--lg-r-lg); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mud-rl-card:hover { transform: translateY(-2px); }
    html[data-ui="modern"] .mud-rl-card[data-status="pending"] { order: -1; border-color: var(--lg-warn); }
    html[data-ui="modern"] .mud-rl-card__head { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
    html[data-ui="modern"] .mud-rl-prio { display: grid; place-items: center; min-width: 38px; height: 38px; padding: 0 8px; border-radius: 12px; background: rgba(255, 255, 255, .12); font-weight: 750; font-size: 15px; }
    html[data-ui="modern"] .mud-rl-sentence { display: grid; grid-template-columns: minmax(0, 1.4fr) auto minmax(0, 1fr); gap: 14px; align-items: center; }
    html[data-ui="modern"] .mud-rl-if, html[data-ui="modern"] .mud-rl-then { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 12px 14px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .22); min-width: 0; }
    html[data-ui="modern"] .mud-rl-kw { font-size: 12px; font-weight: 650; letter-spacing: .05em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mud-rl-chips { display: flex; flex-wrap: wrap; gap: 6px; min-width: 0; }
    html[data-ui="modern"] .mud-rl-pill { display: inline-block; max-width: 100%; padding: 5px 12px; border-radius: 999px; background: rgba(255, 255, 255, .14); border: 1px solid var(--lg-sep); font-size: 13px; font-weight: 550; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-rl-pill--not { background: transparent; border-style: dashed; text-decoration: line-through; text-decoration-color: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mud-rl-pill--ou { background: var(--lg-control-on); color: var(--lg-on-light); }
    html[data-ui="modern"] .mud-rl-arrow { color: var(--lg-text-3); animation: mud-rl-nudge 2.6s ease-in-out infinite; }
    @keyframes mud-rl-nudge { 50% { transform: translateX(5px); } }
    html[data-ui="modern"] .mud-rl-foot { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 10px; padding-top: 12px; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mud-rl-approve { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 8px; flex: 1 1 320px; }
    html[data-ui="modern"] .mud-rl-approve input { min-height: 36px; padding: 6px 12px; border-radius: 12px; font-size: 13.5px; }
    html[data-ui="modern"] .mud-rl-approve label { font-size: 12px; color: var(--lg-text-3) !important; }
    html[data-ui="modern"] .mud-rl-test { margin-top: 18px; display: grid; gap: 10px; }
    html[data-ui="modern"] .mud-rl-search { display: flex; align-items: center; gap: 10px; padding: 6px 8px 6px 16px; border-radius: 999px; background: rgba(0, 0, 0, .28); border: 1px solid var(--lg-sep); max-width: 460px; }
    html[data-ui="modern"] .mud-rl-search input { flex: 1 1 auto; min-width: 0; border: 0 !important; background: none !important; box-shadow: none !important; outline: 0; font: 500 15px/1.2 var(--lg-font); color: var(--lg-text) !important; padding: 6px 0; }
    html[data-ui="modern"] .mud-rl-result { display: grid; gap: 6px; font-size: 14px; }
    html[data-ui="modern"] .mud-rl-sheet { margin: 18px 0 8px; }
    html[data-ui="modern"] .mud-rl-form input.mono { font-family: ui-monospace, Consolas, monospace; }
    html[data-ui="modern"] .mud-rl-form :is(input:not([type="checkbox"]):not([type="hidden"]), select) { min-height: 42px; padding: 8px 14px; border-radius: 14px; font: 500 14.5px/1.2 var(--lg-font); }
    html[data-ui="modern"] .mud-rl-when { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; }
    html[data-ui="modern"] .mud-rl-cond { display: grid; grid-template-columns: 1fr 160px 1.2fr; gap: 8px; margin-bottom: 8px; }
    @media (max-width: 860px) {
        html[data-ui="modern"] .mud-rl-sentence { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mud-rl-arrow { transform: rotate(90deg); justify-self: center; animation: none; }
        html[data-ui="modern"] .mud-rl-cond { grid-template-columns: 1fr; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mud-rl-arrow { animation: none !important; }
        html[data-ui="modern"] .mud-rl-card { transition: none !important; }
    }
</style>

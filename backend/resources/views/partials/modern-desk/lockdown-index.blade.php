{{--
    Modern view, Application control overview: "The gate". One horizontal gate track (Learn, Approve, Enforce) shows where the fleet is; below it
    the queue of apps waiting at the gate (allow forms kept: same routes, fields and password check), the policies' readiness rings with the
    pending approvals beside them, and the computers as a filterable tile wall. Reads the view's $devices, $apps, $cards, $approvals, $can, $userId.
    No extra queries. Shown only in the modern view (.mu-only); it hides the classic blocks (data-gl-classic).
--}}
@include('partials.modern-desk.gl-kit')
@php
    use App\Services\Lockdown\LockdownText;

    $glBy = collect($devices)->groupBy('mode')->map->count();
    $glAudit = (int) ($glBy['audit'] ?? 0);
    $glEnforce = (int) ($glBy['enforce'] ?? 0);
    $glNone = count($devices) - $glAudit - $glEnforce;
    $glReady = collect($devices)->where('ready', true)->count();
    $glDms = collect($devices)->filter(fn ($d) => $d['dms_would_block'] > 0 || $d['dms_blocked'] > 0)->count();
    $glAllow = $can['audit'] || $can['enforce'];
    $glStage = $glEnforce > 0 ? 3 : (count($apps) > 0 && $glAudit > 0 ? 2 : ($glAudit > 0 ? 2 : 1));
    $glTitle = $glDms > 0 ? 'DMS would be blocked on some PCs' : ($glEnforce > 0 ? 'Blocking is on' : ($glAudit > 0 ? 'Learning what your PCs run' : 'Application control is not set up'));
    $glText = $glDms > 0 ? 'Fix this before you turn blocking on.' : ($glEnforce > 0 ? 'Unapproved programs are blocked on the PCs that enforce.' : ($glAudit > 0 ? 'Nothing is blocked yet. Approve the apps you need, then turn blocking on.' : 'Create the audit policy under Policies to start learning what your PCs run.'));
    $glTone = $glDms > 0 ? 'bad' : ($glEnforce > 0 ? 'ok' : ($glAudit > 0 ? 'warn' : 'none'));
@endphp
<section class="mu-only gl-app gl-lock" data-mu-desk="lockdown-index" data-gl-stage="{{ $glStage }}" aria-label="Application control">
    <div class="gl-head gl-rise" style="--i: 0">
        <div>
            <p class="gl-cap"><x-icon name="app-window" :size="14" /> <span>Application control</span></p>
            <h1>The gate</h1>
        </div>
        <nav class="gl-seg" aria-label="Application control sections">
            <a href="{{ route('admin.lockdown.index') }}" aria-current="page"><x-icon name="app-window" :size="15" /><span>Overview</span></a>
            <a href="{{ route('admin.lockdown.policies') }}"><x-icon name="list-checks" :size="15" /><span>Policies</span></a>
        </nav>
    </div>

    <div class="gl-lk-hero mu-lg gl-rise" style="--i: 1" data-gl-hero data-tone="{{ $glTone }}">
        <div class="gl-lk-hero__text">
            <p class="gl-pill" data-tone="{{ $glTone === 'none' ? '' : $glTone }}" @if ($glTone !== 'none') data-live @endif><span>{{ $glDms > 0 ? 'Needs attention' : ($glEnforce > 0 ? 'Enforcing' : ($glAudit > 0 ? 'Learning (audit)' : 'Not set up')) }}</span></p>
            <h2>{{ $glTitle }}</h2>
            <p>{{ $glText }}</p>
            <div class="gl-lk-hero__btns">
                <a class="gl-btn" data-primary href="{{ route('admin.lockdown.policies') }}"><x-icon name="list-checks" :size="16" /><span>Policies</span></a>
                @if (count($apps) > 0)<a class="gl-btn" href="#apps-to-approve"><x-icon name="app-window" :size="16" /><span>Apps to approve</span></a>@endif
            </div>
        </div>
        <ol class="gl-track" aria-label="Where your PCs are">
            <li data-on="{{ $glStage >= 1 ? 1 : 0 }}" data-now="{{ $glStage === 1 ? 1 : 0 }}" style="--k: 0"><span class="gl-track__dot"><x-icon name="eye" :size="16" /></span><strong translate="no">{{ number_format($glAudit) }}</strong><span>Learning (audit)</span><small>Nothing is blocked yet</small></li>
            <li data-on="{{ $glStage >= 2 ? 1 : 0 }}" data-now="{{ $glStage === 2 ? 1 : 0 }}" style="--k: 1"><span class="gl-track__dot"><x-icon name="app-window" :size="16" /></span><strong translate="no">{{ number_format(count($apps)) }}</strong><span>Apps to approve</span><small>Allow what your users need</small></li>
            <li data-on="{{ $glStage >= 3 ? 1 : 0 }}" data-now="{{ $glStage === 3 ? 1 : 0 }}" style="--k: 2"><span class="gl-track__dot"><x-icon name="shield-check" :size="16" /></span><strong translate="no">{{ number_format($glEnforce) }}</strong><span>Enforcing</span><small>Unapproved programs are blocked</small></li>
        </ol>
        <ul class="gl-lk-facts">
            <li><b translate="no">{{ number_format($glReady) }}</b> <span>Ready to enforce</span></li>
            <li data-bad="{{ $glDms > 0 ? 1 : 0 }}"><b translate="no">{{ number_format($glDms) }}</b> <span>DMS would be blocked</span></li>
            <li><b translate="no">{{ number_format($glNone) }}</b> <span>Not set up</span></li>
        </ul>
    </div>

    @php $glPendingApprovals = $approvals; @endphp
    @if ($glPendingApprovals->isNotEmpty())
        <section class="gl-card mu-lg gl-rise" style="--i: 2" data-gl-approvals aria-label="Waiting for approval">
            <div class="gl-card__head"><h2>Waiting for approval</h2></div>
            <p class="gl-card__sub">Older requests that were never decided. Confirm with your password to approve one. Nothing is blocked before then.</p>
            <ul class="gl-list" style="margin-top: 12px">
                @foreach ($glPendingApprovals as $approval)
                    <li class="gl-row gl-row--flat" data-gl-approval="{{ $approval->display_id }}">
                        <div class="gl-row__main">
                            <strong><span class="gl-mono" translate="no">{{ $approval->display_id }}</span> &middot; {{ $approval->kind === 'enforce' ? 'Switch to enforce' : 'Allow another app while enforcing' }}</strong>
                            <small>Asked by {{ $approval->requested_by_label ?? 'someone' }} {{ $approval->created_at?->diffForHumans() }}. {{ $approval->reason }}</small>
                        </div>
                        @if ($can['enforce'] ?? false)
                            <form method="post" action="{{ route('admin.lockdown.approvals.approve', ['approvalId' => $approval->id]) }}" class="gl-inline">@csrf
                                <x-ui.confirm-password />
                                <button type="submit" class="gl-btn" data-primary data-sm><x-icon name="check" :size="15" /><span>Approve and publish</span></button>
                            </form>
                            <form method="post" action="{{ route('admin.lockdown.approvals.reject', ['approvalId' => $approval->id]) }}" class="gl-inline">@csrf
                                <button type="submit" class="gl-btn" data-sm><x-icon name="x" :size="15" /><span>Reject</span></button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <div class="gl-split">
        <section class="gl-card mu-lg gl-rise" style="--i: 3" id="apps-to-approve" data-gl-apps aria-label="Apps to approve">
            <div class="gl-card__head"><h2>Apps to approve</h2><span class="gl-pill gl-pill--plain" translate="no">{{ number_format(count($apps)) }}</span></div>
            <p class="gl-card__sub">Programs the PCs would have blocked, most PCs first. Allow the ones your users need; the rest stay blocked once you enforce.</p>
            @if (count($apps) === 0)
                <div class="gl-empty"><x-icon name="circle-check" :size="26" /><strong>Nothing to approve right now</strong><span>When a PC in audit starts a program that is not part of Windows, not signed by Microsoft and not yet allowed, it shows up here.</span></div>
            @else
                <ul class="gl-list gl-apps" style="margin-top: 12px">
                    @foreach ($apps as $app)
                        @php $policyOptions = $app['policy_ids']; @endphp
                        <li class="gl-row gl-row--flat gl-app-row" data-gl-app="{{ $app['key'] }}" style="--i: {{ min($loop->index, 8) }}">
                            <div class="gl-row__main">
                                <strong translate="no">{{ $app['name'] }}</strong>
                                <small class="gl-mono" translate="no" title="{{ $app['file'] }}">{{ $app['file'] }}</small>
                                <small><span>Seen on</span> <span translate="no">{{ implode(', ', $app['device_names']) }}</span>@if ($app['device_count'] > 3) <span>and {{ $app['device_count'] - 3 }} more</span>@endif</small>
                                @if ($app['last_seen'])<small><span>Last seen</span> <span translate="no">{{ $app['last_seen']->diffForHumans() }}</span></small>@endif
                            </div>
                            <div class="gl-chips">
                                <span class="gl-pill gl-pill--plain"><x-icon name="monitor" :size="13" /> {{ $app['device_count'] }} {{ $app['device_count'] === 1 ? 'PC' : 'PCs' }}</span>
                                <span class="gl-pill" data-tone="warn">{{ $app['would_block'] }} would be blocked</span>
                                @if ($app['blocked'] > 0)<span class="gl-pill" data-tone="bad">{{ $app['blocked'] }} blocked</span>@endif
                                @if (! $app['sha256'])<span class="gl-pill gl-pill--plain">no fingerprint</span>@endif
                            </div>
                            <div class="gl-app-act">
                                @if ($app['dms_component'])
                                    <p class="gl-notice mu-lg" data-tone="bad">This is part of DMS itself. Do not enforce until it is fixed; it cannot be allowed here.</p>
                                @elseif ($glAllow && count($policyOptions) > 0)
                                    <details class="gl-more">
                                        <summary class="gl-btn" data-sm><x-icon name="check" :size="14" /><span>Allow this app</span></summary>
                                        <form method="post" action="{{ route('admin.lockdown.apps.allow') }}" class="gl-form" data-gl-allow>
                                            @csrf
                                            <input type="hidden" name="name" value="{{ $app['name'] }}">
                                            <input type="hidden" name="sha256" value="{{ $app['sha256'] }}">
                                            <input type="hidden" name="path" value="{{ $app['folder_rule'] }}">
                                            @if (count($policyOptions) > 1)
                                                <label class="gl-field">For policy
                                                    <select name="policy_id">@foreach ($policyOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                                                </label>
                                            @else
                                                <input type="hidden" name="policy_id" value="{{ array_key_first($policyOptions) }}">
                                            @endif
                                            <label class="gl-field">Confirm with your password (only when the policy is enforcing)
                                                <input type="password" name="confirm_password" autocomplete="current-password">
                                            </label>
                                            @error('confirm_password')<p class="gl-err">{{ $message }}</p>@enderror
                                            <div class="gl-form__btns">
                                                <button type="submit" name="kind" value="hash" class="gl-btn" data-primary data-sm @disabled(! $app['can_allow_hash'])><x-icon name="check" :size="15" /><span>Allow this app</span></button>
                                                @if ($app['can_allow_folder'])
                                                    <button type="submit" name="kind" value="path" class="gl-btn" data-sm><x-icon name="folder-open" :size="15" /><span>Allow its whole folder</span></button>
                                                @endif
                                            </div>
                                            @if (! $app['can_allow_hash'])
                                                <p class="gl-card__sub"><span>This file has no fingerprint in the report, so it cannot be allowed by fingerprint.</span>@if (! $app['can_allow_folder']) <span>{{ $app['folder_problem'] }}</span>@endif</p>
                                            @endif
                                        </form>
                                    </details>
                                @elseif (count($policyOptions) === 0)
                                    <p class="gl-card__sub">These PCs have no application control policy to add it to.</p>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <aside class="gl-side">
            <section class="gl-card mu-lg gl-rise" style="--i: 4" id="ready-to-enforce" data-gl-ready aria-label="Ready to enforce">
                <div class="gl-card__head"><h2>Ready to enforce</h2></div>
                <p class="gl-card__sub">A policy can be switched to blocking only when every PC it reaches has audited long enough and DMS itself would not be blocked.</p>
                @forelse ($cards as $card)
                    @php $gate = $card['gate']; $glPct = $gate['total'] > 0 ? (int) round($gate['ready_count'] / $gate['total'] * 100) : 0; @endphp
                    <div class="gl-policy" data-gl-policy="{{ $card['policy']->id }}" data-ready="{{ $card['ready_to_enforce'] ? '1' : '0' }}">
                        <div class="gl-ring" style="--p: {{ $glPct }}" @if ($gate['total'] > 0 && $gate['ready_count'] === $gate['total']) data-tone="ok" @endif><b translate="no">{{ $glPct }}%</b></div>
                        <div class="gl-policy__main">
                            <a href="{{ route('admin.lockdown.policies.show', ['policyId' => $card['policy']->id]) }}" translate="no">{{ $card['policy']->name }}</a>
                            <small>{{ $gate['ready_count'] }} of {{ $gate['total'] }} PCs ready, {{ $card['required_hours'] }} hours of audit required</small>
                            <span class="gl-pill" data-tone="{{ $card['mode'] === 'enforce' ? 'ok' : ($card['mode'] === 'audit' ? 'warn' : '') }}">{{ LockdownText::mode($card['mode']) }}</span>
                            @if ($card['mode'] === 'audit')
                                @if ($card['ready_to_enforce'])
                                    <small class="gl-ok">Every PC passed. You can enforce. <a href="{{ route('admin.lockdown.policies.show', ['policyId' => $card['policy']->id]) }}#enforce"><u>Review and enforce</u></a></small>
                                @elseif ($card['pending'])
                                    <small class="gl-warn">Request {{ $card['pending']->display_id }} is waiting for approval.</small>
                                @else
                                    @foreach (collect($gate['devices'])->where('ready', false)->take(3) as $d)
                                        <small><span translate="no">{{ $d['hostname'] }}</span>: <span>{{ $d['reason'] }}</span>@if ($d['code'] === 'audit_period_not_met' && $d['audit_hours'] !== null) <span>({{ $d['audit_hours'] }} of {{ $d['required_hours'] }} hours)</span>@endif</small>
                                    @endforeach
                                    @if ($gate['total'] === 0)<small>This policy is not assigned to a PC yet.</small>@endif
                                @endif
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="gl-empty"><x-icon name="shield-check" :size="26" /><strong>No application control policy yet</strong><span>Create the audit policy under Policies to start learning what your PCs run.</span>
                        <a class="gl-btn" data-primary data-sm href="{{ route('admin.lockdown.policies') }}"><x-icon name="plus" :size="15" /><span>Policies</span></a></div>
                @endforelse
            </section>
            <section class="gl-card mu-lg gl-rise gl-honest" style="--i: 5" data-gl-notes aria-label="What this does and does not do">
                <div class="gl-card__head"><h2>What this does and does not do</h2></div>
                <ul class="gl-notes">
                    <li>{{ LockdownText::UNSIGNED_NOTE }}</li>
                    <li>{{ LockdownText::ADMIN_NOTE }}</li>
                    <li>{{ LockdownText::TOOLS_NOTE }}</li>
                </ul>
            </section>
        </aside>
    </div>

    <section class="gl-card mu-lg gl-rise" style="--i: 6" id="computers" data-gl-devices aria-label="Computers">
        <div class="gl-card__head">
            <h2>Computers</h2>
            @if (count($devices) > 0)
                <div class="gl-filters">
                    <label class="gl-search"><span class="sr-only">Search computers</span><input type="search" placeholder="Search computers" data-gl-find autocomplete="off"></label>
                    <div class="gl-seg" role="group" aria-label="Filter by mode">
                        <button type="button" data-gl-mode="all" aria-pressed="true">All <span class="gl-n" translate="no">{{ count($devices) }}</span></button>
                        <button type="button" data-gl-mode="audit" aria-pressed="false">Learning (audit) <span class="gl-n" translate="no">{{ $glAudit }}</span></button>
                        <button type="button" data-gl-mode="enforce" aria-pressed="false">Enforcing <span class="gl-n" translate="no">{{ $glEnforce }}</span></button>
                    </div>
                </div>
            @endif
        </div>
        @if (count($devices) === 0)
            <div class="gl-empty"><x-icon name="monitor" :size="26" /><strong>No computers have reported yet</strong><span>After a policy reaches a PC, its mode and audit progress appear here.</span></div>
        @else
            <ul class="gl-wall" data-gl-wall>
                @foreach ($devices as $row)
                    @php $glDmsHit = $row['dms_would_block'] > 0 || $row['dms_blocked'] > 0; @endphp
                    <li data-gl-device="{{ $row['device_id'] }}" data-gl-m="{{ $row['mode'] }}" data-gl-name="{{ strtolower($row['hostname']) }}" style="--i: {{ min($loop->index, 14) }}">
                        <a class="gl-tile" href="{{ route('admin.lockdown.devices.show', ['deviceId' => $row['device_id']]) }}">
                            <span class="gl-tile__top"><strong translate="no">{{ $row['hostname'] }}</strong><span class="gl-pill" data-tone="{{ $row['mode'] === 'enforce' ? 'ok' : ($row['mode'] === 'audit' ? 'warn' : '') }}">{{ LockdownText::mode($row['mode']) }}</span></span>
                            @if ($row['mode'] === 'audit')
                                <span class="gl-bar" style="--p: {{ (int) $row['progress'] }}%" aria-hidden="true"><i></i></span>
                                <small>{{ $row['audit_hours'] ?? 0 }} / {{ $row['required_hours'] }} hours</small>
                            @elseif ($row['mode'] === 'enforce')
                                <small>Enforcing</small>
                            @else
                                <small>-</small>
                            @endif
                            <small>Would be blocked: <b translate="no">{{ number_format($row['would_block']) }}</b>@if ($row['blocked'] > 0) <span class="gl-bad">({{ $row['blocked'] }} blocked)</span>@endif</small>
                            <span class="gl-chips">
                                @if ($glDmsHit)<span class="gl-pill" data-tone="bad">DMS affected</span>@endif
                                @if ($row['drift'])<span class="gl-pill" data-tone="bad">Policy missing</span>@endif
                                @if ($row['reboot_required'])<span class="gl-pill" data-tone="warn">Restart needed</span>@endif
                            </span>
                            <small class="gl-dim">{{ $row['reported_at']?->diffForHumans() ?? 'never' }}</small>
                        </a>
                    </li>
                @endforeach
            </ul>
            <p class="gl-empty" data-gl-none hidden><strong>No computer matches</strong></p>
        @endif
    </section>
</section>

<style>
    html[data-ui="modern"] .gl-lock .gl-lk-hero { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 1.4fr); gap: 22px 36px; padding: 30px 32px; border-radius: var(--lg-r-xl); overflow: hidden; }
    html[data-ui="modern"] .gl-lock .gl-lk-hero__text { display: grid; gap: 10px; align-content: center; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .gl-lock .gl-lk-hero h2 { font-size: clamp(1.7rem, 2.8vw, 2.5rem); font-weight: 700; letter-spacing: -.035em; line-height: 1.05; }
    html[data-ui="modern"] .gl-lock .gl-lk-hero p:not(.gl-pill) { color: var(--lg-text-2); font-size: 15px; max-width: 46ch; }
    html[data-ui="modern"] .gl-lock .gl-lk-hero__btns { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
    html[data-ui="modern"] .gl-lock .gl-track { position: relative; display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; align-self: center; padding: 0 0 6px; }
    html[data-ui="modern"] .gl-lock .gl-track::before { content: ""; position: absolute; top: 25px; left: 16.6%; right: 16.6%; height: 3px; border-radius: 3px; background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .gl-lock .gl-track::after { content: ""; position: absolute; top: 25px; left: 16.6%; height: 3px; border-radius: 3px; background: #f4f4f5; width: calc((var(--gl-reach, 0)) * 33.3%); transform-origin: left; animation: gl-draw 1.2s var(--lg-spring) backwards .5s; }
    html[data-ui="modern"] .gl-lock[data-gl-stage="1"] .gl-track { --gl-reach: 0; }
    html[data-ui="modern"] .gl-lock[data-gl-stage="2"] .gl-track { --gl-reach: 1; }
    html[data-ui="modern"] .gl-lock[data-gl-stage="3"] .gl-track { --gl-reach: 2; }
    html[data-ui="modern"] .gl-lock .gl-track li { position: relative; z-index: 1; display: grid; justify-items: center; text-align: center; gap: 3px; animation: gl-rise .6s var(--lg-spring) backwards; animation-delay: calc(.3s + var(--k) * 120ms); }
    html[data-ui="modern"] .gl-lock .gl-track__dot { display: grid; place-items: center; width: 50px; height: 50px; border-radius: 50%; background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-border); color: var(--lg-text-2); box-shadow: var(--lg-edge); }
    html[data-ui="modern"] .gl-lock .gl-track li[data-on="1"] .gl-track__dot { background: #f4f4f5; color: #0b0b0f; }
    html[data-ui="modern"] .gl-lock .gl-track li[data-now="1"] .gl-track__dot { box-shadow: 0 0 0 6px rgba(255, 255, 255, .16), var(--lg-edge); }
    html[data-ui="modern"] .gl-lock .gl-track strong { font-size: 2rem; font-weight: 300; letter-spacing: -.04em; color: #fff; line-height: 1; margin-top: 6px; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gl-lock .gl-track li > span:not(.gl-track__dot) { font-size: 13px; font-weight: 600; color: #fff; }
    html[data-ui="modern"] .gl-lock .gl-track small { font-size: 12px; color: var(--lg-text-3); max-width: 15ch; }
    html[data-ui="modern"] .gl-lock .gl-lk-facts { grid-column: 1 / -1; display: flex; flex-wrap: wrap; gap: 8px 28px; padding-top: 16px; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .gl-lock .gl-lk-facts li { display: flex; align-items: baseline; gap: 8px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-lock .gl-lk-facts b { font-size: 1.25rem; font-weight: 650; color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gl-lock .gl-lk-facts li[data-bad="1"] b { color: var(--lg-bad); }

    html[data-ui="modern"] .gl-lock .gl-split { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(280px, 1fr); gap: 16px; align-items: start; }
    html[data-ui="modern"] .gl-lock .gl-side { display: grid; gap: 16px; position: sticky; top: 12px; min-width: 0; }
    html[data-ui="modern"] .gl-lock .gl-inline { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; }
    html[data-ui="modern"] .gl-lock .gl-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .gl-lock .gl-app-act { flex: 1 1 100%; min-width: 0; }
    html[data-ui="modern"] .gl-lock .gl-app-row { animation: gl-rise .5s var(--lg-spring) backwards; animation-delay: calc(.35s + var(--i, 0) * 50ms); }
    html[data-ui="modern"] .gl-lock .gl-form { display: grid; gap: 10px; max-width: 460px; padding: 14px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .22); }
    html[data-ui="modern"] .gl-lock .gl-form__btns { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .gl-lock .gl-err { font-size: 12.5px; color: var(--lg-bad); }
    html[data-ui="modern"] .gl-lock .gl-policy { display: flex; gap: 14px; align-items: flex-start; padding: 14px 0; }
    html[data-ui="modern"] .gl-lock .gl-policy + .gl-policy { border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .gl-lock .gl-policy__main { display: grid; gap: 4px; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .gl-lock .gl-policy__main > a { font-weight: 650; color: #fff; font-size: 15px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-lock .gl-policy small { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-lock .gl-ok { color: var(--lg-ok); }
    html[data-ui="modern"] .gl-lock .gl-warn { color: var(--lg-warn); }
    html[data-ui="modern"] .gl-lock .gl-bad { color: var(--lg-bad); }
    html[data-ui="modern"] .gl-lock .gl-dim { color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-lock .gl-notes { display: grid; gap: 9px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-lock .gl-notes li { position: relative; padding-left: 16px; }
    html[data-ui="modern"] .gl-lock .gl-notes li::before { content: ""; position: absolute; left: 0; top: .6em; width: 6px; height: 6px; border-radius: 50%; background: rgba(255, 255, 255, .45); }

    html[data-ui="modern"] .gl-lock .gl-filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
    html[data-ui="modern"] .gl-lock .gl-wall { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 10px; max-height: 640px; overflow-y: auto; padding: 2px; margin-top: 4px; }
    html[data-ui="modern"] .gl-lock .gl-wall > li { animation: gl-rise .5s var(--lg-spring) backwards; animation-delay: calc(.4s + var(--i, 0) * 40ms); min-width: 0; }
    html[data-ui="modern"] .gl-lock .gl-tile { display: grid; gap: 6px; height: 100%; padding: 14px 15px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .07); border: 1px solid rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .22); font-size: 13px; color: var(--lg-text-2); transition: transform .35s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .gl-lock .gl-tile:hover { transform: translateY(-3px) scale(1.01); background: rgba(255, 255, 255, .13); }
    html[data-ui="modern"] .gl-lock .gl-tile:active { transform: scale(.97); }
    html[data-ui="modern"] .gl-lock .gl-tile__top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; }
    html[data-ui="modern"] .gl-lock .gl-tile strong { color: #fff; font-size: 14.5px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-lock .gl-tile b { color: #fff; }
    html[data-ui="modern"] .gl-lock .gl-tile small { font-size: 12.5px; }

    @media (max-width: 980px) {
        html[data-ui="modern"] .gl-lock .gl-lk-hero { grid-template-columns: minmax(0, 1fr); padding: 22px; }
        html[data-ui="modern"] .gl-lock .gl-split { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .gl-lock .gl-side { position: static; }
    }
    @media (max-width: 520px) {
        html[data-ui="modern"] .gl-lock .gl-track strong { font-size: 1.5rem; }
        html[data-ui="modern"] .gl-lock .gl-track__dot { width: 42px; height: 42px; }
        html[data-ui="modern"] .gl-lock .gl-track::before, html[data-ui="modern"] .gl-lock .gl-track::after { top: 21px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .gl-lock .gl-track::after { animation: none !important; }
        html[data-ui="modern"] .gl-lock :is(.gl-track li, .gl-app-row, .gl-wall > li) { animation: none !important; }
    }
</style>

<script>
    (function () {
        var root = document.querySelector('[data-mu-desk="lockdown-index"]');
        if (!root) return;
        var find = root.querySelector('[data-gl-find]');
        var items = [].slice.call(root.querySelectorAll('[data-gl-device]'));
        var none = root.querySelector('[data-gl-none]');
        var mode = 'all';
        function apply() {
            var q = find ? find.value.trim().toLowerCase() : '';
            var shown = 0;
            items.forEach(function (li) {
                var ok = (mode === 'all' || li.getAttribute('data-gl-m') === mode) && (q === '' || li.getAttribute('data-gl-name').indexOf(q) !== -1);
                li.hidden = !ok;
                if (ok) shown++;
            });
            if (none) none.hidden = shown !== 0;
        }
        if (find) find.addEventListener('input', apply);
        [].forEach.call(root.querySelectorAll('[data-gl-mode]'), function (b) {
            b.addEventListener('click', function () {
                mode = b.getAttribute('data-gl-mode');
                [].forEach.call(root.querySelectorAll('[data-gl-mode]'), function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
                apply();
            });
        });
    })();
</script>

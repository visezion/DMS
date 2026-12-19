{{--
    Modern view, one application control policy: "The release rail". An object view: the policy name, its mode and an actions dock (Back to audit,
    kept as the same one-click form), a three-stop rail Audit, Every PC ready, Enforce with the real state, the PCs as pass/not-yet tiles, pending
    approvals, the revision history as a vertical timeline, and the Enforce sheet with every confirmation of the classic page (reason, ENFORCE
    phrase, password). Reads $policy, $mode, $revision, $required_hours, $config, $gate, $approvals, $revisions, $can, $userId. Shown only in the modern view.
--}}
@include('partials.modern-desk.gl-kit')
@php
    use App\Services\Lockdown\LockdownText;

    $glPending = $approvals->firstWhere('status', 'pending');
    $glReadyToAsk = $mode === 'audit' && $gate['ready'] && ! ($glPending && $glPending->expires_at?->isFuture());
    $glOpen = $approvals->where('status', 'pending')->where('expires_at', '>', now());
    $glPct = $gate['total'] > 0 ? (int) round($gate['ready_count'] / $gate['total'] * 100) : 0;
    $glStop = $mode === 'enforce' ? 3 : ($gate['total'] > 0 && $gate['ready_count'] === $gate['total'] ? 2 : 1);
    $glTone = $mode === 'enforce' ? 'ok' : ($mode === 'audit' ? 'warn' : '');
@endphp
<section class="mu-only gl-app gl-pol" data-mu-desk="lockdown-policy" data-gl-mode="{{ $mode }}" aria-label="Policy">
    <div class="gl-head gl-rise" style="--i: 0">
        <div>
            <p class="gl-cap"><a href="{{ route('admin.lockdown.policies') }}"><x-icon name="chevron-left" :size="14" /> <span>Policies</span></a></p>
            <h1 translate="no">{{ $policy->name }}</h1>
            <p class="gl-sub">Mode, audit evidence, who approved what, and the buttons to go forward or back.</p>
        </div>
        <nav class="gl-seg" aria-label="Application control sections">
            <a href="{{ route('admin.lockdown.index') }}"><x-icon name="app-window" :size="15" /><span>Overview</span></a>
            <a href="{{ route('admin.lockdown.policies') }}" aria-current="page"><x-icon name="list-checks" :size="15" /><span>Policies</span></a>
        </nav>
    </div>

    <div class="gl-pol__hero mu-lg gl-rise" style="--i: 1" data-gl-hero>
        <div class="gl-pol__state">
            <span class="gl-pill" data-tone="{{ $glTone }}" @if ($glTone !== '') data-live @endif>{{ LockdownText::mode($mode) }}</span>
            <h2>{{ LockdownText::mode($mode) }}</h2>
            <p>{{ LockdownText::MODE_HINTS[$mode] }}.</p>
            <p class="gl-dim">Revision {{ $revision }}, audit of {{ $required_hours }} hours required, {{ count((array) ($config['allow_hashes'] ?? [])) }} apps and {{ count((array) ($config['allow_paths'] ?? [])) }} folders allowed.</p>
            <div class="gl-dock">
                @if ($mode === 'audit' && $can['enforce'])
                    <a class="gl-btn" data-primary href="#enforce"><x-icon name="shield-check" :size="16" /><span>Switch to blocking (enforce)</span></a>
                @endif
                @if ($can['killswitch'] && $mode === 'enforce')
                    <form method="post" action="{{ route('admin.lockdown.policies.back-to-audit', ['policyId' => $policy->id]) }}" class="gl-inline">@csrf
                        <input type="hidden" name="reason" value="Back to audit from the policy page">
                        <button type="submit" class="gl-btn" data-danger data-back-to-audit><x-icon name="undo-2" :size="16" /><span>Back to audit for every PC</span></button>
                    </form>
                    <small class="gl-dim">One click, no approval. Nothing is blocked in audit mode.</small>
                @endif
            </div>
        </div>
        <ol class="gl-rail" aria-label="Release rail" data-stop="{{ $glStop }}">
            <li data-on="1"><span class="gl-rail__dot"><x-icon name="eye" :size="15" /></span><strong>Learning (audit)</strong><small>Nothing is blocked; DMS is learning what runs</small></li>
            <li data-on="{{ $glStop >= 2 ? 1 : 0 }}"><span class="gl-rail__dot"><x-icon name="list-checks" :size="15" /></span><strong>Is every PC ready to enforce?</strong><small>{{ $gate['ready_count'] }} of {{ $gate['total'] }} PCs passed.</small></li>
            <li data-on="{{ $glStop >= 3 ? 1 : 0 }}"><span class="gl-rail__dot"><x-icon name="shield-check" :size="15" /></span><strong>Enforcing</strong><small>Unapproved programs are blocked</small></li>
        </ol>
    </div>

    <section class="gl-card mu-lg gl-rise" style="--i: 2" id="gl-gate" data-gl-gate aria-label="Is every PC ready to enforce?">
        <div class="gl-card__head">
            <h2>Is every PC ready to enforce?</h2>
            <span class="gl-card__sub" style="margin: 0">{{ $gate['ready_count'] }} of {{ $gate['total'] }} PCs passed.</span>
        </div>
        @if ($gate['total'] > 0)
            <span class="gl-bar" style="--p: {{ $glPct }}%" @if ($gate['ready_count'] === $gate['total']) data-tone="ok" @endif aria-hidden="true"><i></i></span>
            <ul class="gl-pol__tiles">
                @foreach ($gate['devices'] as $d)
                    <li data-gl-gate-row="{{ $d['device_id'] }}" data-ready="{{ $d['ready'] ? '1' : '0' }}" style="--i: {{ min($loop->index, 14) }}">
                        <a href="{{ route('admin.lockdown.devices.show', ['deviceId' => $d['device_id']]) }}">
                            <span class="gl-pol__tile-top"><strong translate="no">{{ $d['hostname'] }}</strong><span class="gl-pill" data-tone="{{ $d['ready'] ? 'ok' : 'warn' }}">{{ $d['ready'] ? 'Ready' : 'Not ready' }}</span></span>
                            <small>{{ $d['audit_hours'] ?? 0 }} / {{ $d['required_hours'] }} hours</small>
                            @if (! $d['ready'])<small class="gl-dim">{{ $d['reason'] }}</small>@endif
                        </a>
                    </li>
                @endforeach
            </ul>
        @else
            <div class="gl-empty"><x-icon name="monitor" :size="26" /><strong>No PC reached by this policy</strong><span>Assign it to a room or a PC first.</span></div>
        @endif
    </section>

    @if ($glOpen->isNotEmpty())
        <section class="gl-card mu-lg gl-rise" style="--i: 3" data-gl-approvals aria-label="Waiting for approval">
            <div class="gl-card__head"><h2>Waiting for approval</h2></div>
            <p class="gl-card__sub">Older requests that were never decided. Confirm with your password to approve one. Nothing is blocked before then.</p>
            <ul class="gl-list" style="margin-top: 12px">
                @foreach ($glOpen as $approval)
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

    <div class="gl-pol__cols">
        <section class="gl-card mu-lg gl-rise" style="--i: 4" data-gl-history aria-label="History">
            <div class="gl-card__head"><h2>History</h2></div>
            <p class="gl-card__sub">Every published change, with the approval that allowed it.</p>
            <ol class="gl-tl">
                @foreach ($revisions as $rev)
                    <li data-gl-revision="{{ $rev->revision }}" style="--i: {{ min($loop->index, 10) }}">
                        <span class="gl-tl__dot" data-tone="{{ $rev->mode === 'enforce' ? 'ok' : ($rev->mode === 'audit' ? 'warn' : '') }}"></span>
                        <div>
                            <strong>Revision {{ $rev->revision }}</strong> <span class="gl-pill" data-tone="{{ $rev->mode === 'enforce' ? 'ok' : ($rev->mode === 'audit' ? 'warn' : '') }}">{{ LockdownText::mode($rev->mode) }}</span>
                            <small>{{ $rev->created_at?->diffForHumans() }} ({{ $rev->change_kind }})</small>
                            @if ($rev->change_note)<p>{{ $rev->change_note }}</p>@endif
                        </div>
                    </li>
                @endforeach
            </ol>
            @if ($approvals->isNotEmpty())
                <h3 class="gl-sec">Approvals</h3>
                <ul class="gl-list">
                    @foreach ($approvals as $a)
                        <li class="gl-row gl-row--flat" data-gl-approval-history="{{ $a->display_id }}"><div class="gl-row__main"><strong><span class="gl-mono" translate="no">{{ $a->display_id }}</span> {{ $a->status }}</strong><small>asked by {{ $a->requested_by_label }}@if ($a->approved_by_label), decided by {{ $a->approved_by_label }}@endif</small></div></li>
                    @endforeach
                </ul>
            @endif
        </section>

        <div class="gl-pol__col">
            <section class="gl-card mu-lg gl-rise" style="--i: 5" data-gl-change-note aria-label="Change or remove this policy">
                <div class="gl-card__head"><h2>Change or remove this policy</h2></div>
                <ul class="gl-notes">
                    <li>The list of allowed apps only grows: allow a program or folder from the <a href="{{ route('admin.lockdown.index') }}"><u>Application control overview</u></a> (blocked programs list). Every change appears as a new revision in the history.</li>
                    <li>To loosen or stop blocking, use "Back to audit". Nothing is blocked in audit mode.</li>
                    <li>To take application control off a PC, open the PC from the list of PCs and use "Remove application control from this PC". A policy cannot be deleted here, because deleting it would leave the PCs with rules that DMS can no longer change.</li>
                </ul>
            </section>
            <section class="gl-card mu-lg gl-rise" style="--i: 6" data-gl-notes aria-label="What this does and does not do">
                <div class="gl-card__head"><h2>What this does and does not do</h2></div>
                <ul class="gl-notes">
                    <li>{{ LockdownText::UNSIGNED_NOTE }}</li>
                    <li>{{ LockdownText::ADMIN_NOTE }}</li>
                    <li>{{ LockdownText::TOOLS_NOTE }}</li>
                </ul>
            </section>
        </div>
    </div>

    @if ($mode === 'audit' && $can['enforce'])
        <section class="gl-card mu-lg gl-rise gl-danger" style="--i: 7" id="gl-enforce" data-gl-enforce aria-label="Switch to blocking (enforce)">
            <span id="enforce" class="gl-anchor"></span>
            <div class="gl-card__head"><h2>Switch to blocking (enforce)</h2></div>
            <ul class="gl-notes">
                <li>Programs that are not Windows, not signed by Microsoft and not allowed by you will not start.</li>
                <li>PowerShell runs in a restricted mode for scripts you have not approved.</li>
                <li>New software and updates appear as blocked until you allow them.</li>
                <li>{{ LockdownText::UNSIGNED_NOTE }}</li>
                <li>{{ LockdownText::ADMIN_NOTE }}</li>
            </ul>
            @if ($glPending && $glPending->expires_at?->isFuture())
                <p class="gl-notice mu-lg" data-tone="warn">Request {{ $glPending->display_id }} is waiting for approval (older request). Decide it below.</p>
            @elseif (! $glReadyToAsk)
                <p class="gl-notice mu-lg" data-tone="warn">Not available yet: not every PC passed the audit (see above).</p>
            @else
                <form method="post" action="{{ route('admin.lockdown.policies.request-enforce', ['policyId' => $policy->id]) }}" class="gl-form">@csrf
                    <label class="gl-field">Why now? (optional)<input type="text" name="reason" maxlength="300"></label>
                    <label class="gl-field">Type ENFORCE to confirm<input type="text" name="confirm" autocomplete="off" required></label>
                    <x-ui.confirm-password class="max-w-xs" />
                    <button type="submit" class="gl-btn" data-danger data-primary data-gl-request-enforce><x-icon name="shield-check" :size="16" /><span>Enforce</span></button>
                </form>
            @endif
        </section>
    @endif
</section>

<style>
    html[data-ui="modern"] .gl-pol .gl-pol__hero { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr); gap: 24px 40px; padding: 30px 32px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .gl-pol .gl-pol__state { display: grid; gap: 10px; align-content: center; justify-items: start; min-width: 0; }
    html[data-ui="modern"] .gl-pol .gl-pol__state h2 { font-size: clamp(1.7rem, 2.8vw, 2.4rem); font-weight: 700; letter-spacing: -.035em; line-height: 1.05; }
    html[data-ui="modern"] .gl-pol .gl-pol__state p { color: var(--lg-text-2); font-size: 14.5px; }
    html[data-ui="modern"] .gl-pol .gl-pol__state .gl-dim, html[data-ui="modern"] .gl-pol .gl-dim { color: var(--lg-text-3); font-size: 13px; }
    html[data-ui="modern"] .gl-pol .gl-dock { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-top: 6px; }
    html[data-ui="modern"] .gl-pol .gl-inline { display: inline-flex; margin: 0; }
    html[data-ui="modern"] .gl-pol .gl-rail { position: relative; display: grid; gap: 22px; align-content: center; padding-left: 8px; }
    html[data-ui="modern"] .gl-pol .gl-rail::before { content: ""; position: absolute; left: 25px; top: 20px; bottom: 20px; width: 3px; border-radius: 3px; background: rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .gl-pol .gl-rail::after { content: ""; position: absolute; left: 25px; top: 20px; width: 3px; border-radius: 3px; background: #f4f4f5; height: calc((100% - 40px) * (var(--gl-stop, 1) - 1) / 2); transform-origin: top; animation: gl-draw-y 1.1s var(--lg-spring) backwards .4s; }
    html[data-ui="modern"] .gl-pol .gl-rail[data-stop="1"] { --gl-stop: 1; }
    html[data-ui="modern"] .gl-pol .gl-rail[data-stop="2"] { --gl-stop: 2; }
    html[data-ui="modern"] .gl-pol .gl-rail[data-stop="3"] { --gl-stop: 3; }
    @keyframes gl-draw-y { from { transform: scaleY(0); } }
    html[data-ui="modern"] .gl-pol .gl-rail li { position: relative; z-index: 1; display: grid; grid-template-columns: 36px 1fr; column-gap: 14px; align-items: center; animation: gl-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .gl-pol .gl-rail li:nth-child(2) { animation-delay: .2s; }
    html[data-ui="modern"] .gl-pol .gl-rail li:nth-child(3) { animation-delay: .35s; }
    html[data-ui="modern"] .gl-pol .gl-rail__dot { grid-row: span 2; display: grid; place-items: center; width: 36px; height: 36px; border-radius: 50%; background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-border); color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-pol .gl-rail li[data-on="1"] .gl-rail__dot { background: #f4f4f5; color: #0b0b0f; }
    html[data-ui="modern"] .gl-pol .gl-rail strong { color: #fff; font-size: 15px; font-weight: 650; }
    html[data-ui="modern"] .gl-pol .gl-rail small { color: var(--lg-text-3); font-size: 12.5px; }
    html[data-ui="modern"] .gl-pol .gl-bar { margin: 4px 0 14px; }
    html[data-ui="modern"] .gl-pol .gl-pol__tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px; max-height: 520px; overflow-y: auto; padding: 2px; }
    html[data-ui="modern"] .gl-pol .gl-pol__tiles li { animation: gl-rise .5s var(--lg-spring) backwards; animation-delay: calc(.35s + var(--i, 0) * 40ms); min-width: 0; }
    html[data-ui="modern"] .gl-pol .gl-pol__tiles a { display: grid; gap: 4px; height: 100%; padding: 13px 15px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .07); border: 1px solid rgba(255, 255, 255, .12); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .22); font-size: 13px; transition: transform .35s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .gl-pol .gl-pol__tiles a:hover { transform: translateY(-3px); background: rgba(255, 255, 255, .13); }
    html[data-ui="modern"] .gl-pol .gl-pol__tiles a:active { transform: scale(.97); }
    html[data-ui="modern"] .gl-pol .gl-pol__tile-top { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 6px; }
    html[data-ui="modern"] .gl-pol .gl-pol__tiles strong { color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-pol .gl-pol__tiles small { color: var(--lg-text-2); font-size: 12.5px; }
    html[data-ui="modern"] .gl-pol .gl-pol__cols { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr); gap: 16px; align-items: start; }
    html[data-ui="modern"] .gl-pol .gl-pol__col { display: grid; gap: 16px; min-width: 0; }
    html[data-ui="modern"] .gl-pol .gl-tl { position: relative; display: grid; gap: 16px; margin-top: 14px; padding-left: 4px; }
    html[data-ui="modern"] .gl-pol .gl-tl::before { content: ""; position: absolute; left: 9px; top: 8px; bottom: 8px; width: 2px; background: var(--lg-sep); }
    html[data-ui="modern"] .gl-pol .gl-tl li { position: relative; display: grid; grid-template-columns: 12px 1fr; gap: 14px; animation: gl-rise .5s var(--lg-spring) backwards; animation-delay: calc(.4s + var(--i, 0) * 60ms); }
    html[data-ui="modern"] .gl-pol .gl-tl__dot { position: relative; z-index: 1; width: 12px; height: 12px; margin-top: 5px; border-radius: 50%; background: rgba(255, 255, 255, .55); box-shadow: 0 0 0 4px rgba(12, 12, 16, .6); }
    html[data-ui="modern"] .gl-pol .gl-tl__dot[data-tone="ok"] { background: var(--lg-ok); }
    html[data-ui="modern"] .gl-pol .gl-tl__dot[data-tone="warn"] { background: var(--lg-warn); }
    html[data-ui="modern"] .gl-pol .gl-tl strong { color: #fff; margin-right: 6px; }
    html[data-ui="modern"] .gl-pol .gl-tl small { display: block; color: var(--lg-text-3); font-size: 12.5px; margin-top: 3px; }
    html[data-ui="modern"] .gl-pol .gl-tl p { color: var(--lg-text-2); font-size: 13px; margin-top: 2px; }
    html[data-ui="modern"] .gl-pol .gl-sec { font-size: .95rem; font-weight: 650; margin: 18px 0 8px; }
    html[data-ui="modern"] .gl-pol .gl-notes { display: grid; gap: 9px; font-size: 13px; color: var(--lg-text-2); margin-top: 8px; }
    html[data-ui="modern"] .gl-pol .gl-notes li { position: relative; padding-left: 16px; }
    html[data-ui="modern"] .gl-pol .gl-notes li::before { content: ""; position: absolute; left: 0; top: .6em; width: 6px; height: 6px; border-radius: 50%; background: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .gl-pol .gl-notes a { color: #fff; }
    html[data-ui="modern"] .gl-pol .gl-form { display: grid; gap: 12px; max-width: 440px; margin-top: 14px; }
    html[data-ui="modern"] .gl-pol .gl-form .gl-btn { justify-self: start; }
    html[data-ui="modern"] .gl-pol .gl-notice { margin-top: 12px; }
    html[data-ui="modern"] .gl-pol .gl-danger { box-shadow: var(--lg-edge), var(--lg-shadow), inset 0 0 0 1px rgba(251, 113, 133, .35); }
    html[data-ui="modern"] .gl-pol .gl-anchor { position: absolute; top: -90px; }
    @media (max-width: 980px) {
        html[data-ui="modern"] .gl-pol .gl-pol__hero, html[data-ui="modern"] .gl-pol .gl-pol__cols { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .gl-pol .gl-pol__hero { padding: 22px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .gl-pol .gl-rail::after { animation: none !important; }
        html[data-ui="modern"] .gl-pol :is(.gl-rail li, .gl-pol__tiles li, .gl-tl li) { animation: none !important; }
    }
</style>

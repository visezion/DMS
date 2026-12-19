{{--
    Modern view, Application control policies: "The rulebook". A sticky "new rule" sheet (the create form, same route and fields) beside the ledger of
    application control policies (readiness ring, mode, revision, allowed apps) and the USB rules as plain chips; pending approvals on top as tickets.
    Reads $cards, $usbPolicies, $presets, $groups, $devices, $approvals, $can, $userId. No extra queries. Shown only in the modern view (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php
    use App\Services\Lockdown\LockdownText;

    $glEnf = collect($cards)->where('mode', 'enforce')->count();
    $glAud = collect($cards)->where('mode', 'audit')->count();
    $glCanCreate = $can['audit'] || $can['device_control'];
@endphp
<section class="mu-only gl-app gl-rules" data-mu-desk="lockdown-policies" aria-label="Policies">
    <div class="gl-head gl-rise" style="--i: 0">
        <div>
            <p class="gl-cap"><x-icon name="list-checks" :size="14" /> <span>Application control</span></p>
            <h1>The rulebook</h1>
            <p class="gl-sub">Application control and USB rules. Start with the audit policy: it blocks nothing.</p>
        </div>
        <nav class="gl-seg" aria-label="Application control sections">
            <a href="{{ route('admin.lockdown.index') }}"><x-icon name="app-window" :size="15" /><span>Overview</span></a>
            <a href="{{ route('admin.lockdown.policies') }}" aria-current="page"><x-icon name="list-checks" :size="15" /><span>Policies</span></a>
        </nav>
    </div>

    <ul class="gl-rules__counts gl-rise" style="--i: 1">
        <li class="mu-lg"><b translate="no">{{ number_format($glAud) }}</b><span>Learning (audit)</span></li>
        <li class="mu-lg"><b translate="no">{{ number_format($glEnf) }}</b><span>Enforcing</span></li>
        <li class="mu-lg"><b translate="no">{{ number_format(count($usbPolicies)) }}</b><span>USB and device rules</span></li>
    </ul>

    @if ($approvals->isNotEmpty())
        <section class="gl-card mu-lg gl-rise" style="--i: 2" data-gl-approvals aria-label="Waiting for approval">
            <div class="gl-card__head"><h2>Waiting for approval</h2></div>
            <p class="gl-card__sub">Older requests that were never decided. Confirm with your password to approve one. Nothing is blocked before then.</p>
            <ul class="gl-list" style="margin-top: 12px">
                @foreach ($approvals as $approval)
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

    <div class="gl-rules__split">
        @if ($glCanCreate)
            <section class="gl-card mu-lg gl-rise gl-sheet" style="--i: 3" data-gl-create aria-label="Create a policy">
                <div class="gl-card__head"><h2>Create a policy</h2></div>
                <p class="gl-card__sub">Pick what to do and where. A PC can have one application control policy. Enforce is not on this list: you reach it from an audit policy, confirmed with your password.</p>
                <form method="post" action="{{ route('admin.lockdown.policies.store') }}" class="gl-form">
                    @csrf
                    <label class="gl-field">What
                        <select name="preset">
                            @foreach ($presets as $preset)
                                @if (($preset['rule_type'] === 'app_control' && $can['audit']) || ($preset['rule_type'] === 'device_control' && $can['device_control']))
                                    <option value="{{ $preset['key'] }}">{{ $preset['label'] }}</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                    <label class="gl-field">Applies to
                        <select name="target">
                            <optgroup label="Rooms and groups">@foreach ($groups as $group)<option value="group:{{ $group->id }}">{{ $group->name }}</option>@endforeach</optgroup>
                            <optgroup label="One PC">@foreach ($devices as $device)<option value="device:{{ $device->id }}">{{ $device->hostname }}</option>@endforeach</optgroup>
                        </select>
                    </label>
                    <button type="submit" class="gl-btn" data-primary><x-icon name="rocket" :size="16" /><span>Create and send to the PCs</span></button>
                </form>
            </section>
        @endif

        <div class="gl-rules__col">
            <section class="gl-card mu-lg gl-rise" style="--i: 4" data-gl-ledger aria-label="Application control policies">
                <div class="gl-card__head"><h2>Application control policies</h2><span class="gl-pill gl-pill--plain" translate="no">{{ count($cards) }}</span></div>
                @forelse ($cards as $card)
                    @php
                        $gate = $card['gate'];
                        $glPct = $gate['total'] > 0 ? (int) round($gate['ready_count'] / $gate['total'] * 100) : 0;
                        $glAllowed = $card['allow_hash_count'] + $card['allow_path_count'];
                    @endphp
                    <a class="gl-ledger" href="{{ route('admin.lockdown.policies.show', ['policyId' => $card['policy']->id]) }}" data-gl-policy="{{ $card['policy']->id }}" style="--i: {{ min($loop->index, 8) }}">
                        <span class="gl-ring" style="--p: {{ $glPct }}" @if ($gate['total'] > 0 && $gate['ready_count'] === $gate['total']) data-tone="ok" @endif><b translate="no">{{ $glPct }}%</b></span>
                        <span class="gl-ledger__main">
                            <strong translate="no">{{ $card['policy']->name }}</strong>
                            <small>Revision {{ $card['revision'] }}, {{ $glAllowed }} allowed {{ \Illuminate\Support\Str::plural('app', $glAllowed) }}, {{ $gate['ready_count'] }} of {{ $gate['total'] }} PCs ready</small>
                        </span>
                        <span class="gl-pill" data-tone="{{ $card['mode'] === 'enforce' ? 'ok' : ($card['mode'] === 'audit' ? 'warn' : '') }}">{{ LockdownText::mode($card['mode']) }}</span>
                        <x-icon name="chevron-right" :size="18" />
                    </a>
                @empty
                    <div class="gl-empty"><x-icon name="app-window" :size="26" /><strong>No application control policy yet</strong><span>Create "App Control — audit (recommended start)" on the left.</span></div>
                @endforelse
            </section>

            <section class="gl-card mu-lg gl-rise" style="--i: 5" data-gl-usb aria-label="USB and device rules">
                <div class="gl-card__head"><h2>USB and device rules</h2><span class="gl-pill gl-pill--plain" translate="no">{{ count($usbPolicies) }}</span></div>
                @if (count($usbPolicies) === 0)
                    <div class="gl-empty"><x-icon name="usb" :size="26" /><strong>No USB rule yet</strong><span>Create "Block USB storage" or "Read-only USB storage" on the left.</span></div>
                @else
                    <ul class="gl-list">
                        @foreach ($usbPolicies as $policy)
                            <li class="gl-row gl-row--flat"><x-icon name="usb" :size="17" /><div class="gl-row__main"><strong translate="no">{{ $policy->name }}</strong></div></li>
                        @endforeach
                    </ul>
                @endif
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
</section>

<style>
    html[data-ui="modern"] .gl-rules .gl-rules__counts { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
    html[data-ui="modern"] .gl-rules .gl-rules__counts li { display: grid; gap: 2px; padding: 16px 20px; border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] .gl-rules .gl-rules__counts b { font-size: 2.4rem; font-weight: 250; letter-spacing: -.05em; color: #fff; line-height: 1; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .gl-rules .gl-rules__counts span { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-rules .gl-rules__split { display: grid; grid-template-columns: minmax(280px, 360px) minmax(0, 1fr); gap: 16px; align-items: start; }
    html[data-ui="modern"] .gl-rules .gl-rules__split:not(:has(.gl-sheet)) { grid-template-columns: minmax(0, 1fr); }
    html[data-ui="modern"] .gl-rules .gl-rules__col { display: grid; gap: 16px; min-width: 0; }
    html[data-ui="modern"] .gl-rules .gl-sheet { position: sticky; top: 12px; }
    html[data-ui="modern"] .gl-rules .gl-form { display: grid; gap: 12px; margin-top: 14px; }
    html[data-ui="modern"] .gl-rules .gl-inline { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; }
    html[data-ui="modern"] .gl-rules .gl-ledger { display: flex; align-items: center; gap: 14px; padding: 13px 10px; margin: 0 -10px; border-radius: var(--lg-r-md); transition: background .2s, transform .35s var(--lg-spring); animation: gl-rise .55s var(--lg-spring) backwards; animation-delay: calc(.3s + var(--i, 0) * 60ms); }
    html[data-ui="modern"] .gl-rules .gl-ledger + .gl-ledger { box-shadow: 0 -1px 0 var(--lg-sep); }
    html[data-ui="modern"] .gl-rules .gl-ledger:hover { background: rgba(255, 255, 255, .08); transform: translateX(3px); }
    html[data-ui="modern"] .gl-rules .gl-ledger:active { transform: scale(.985); }
    html[data-ui="modern"] .gl-rules .gl-ledger__main { flex: 1; min-width: 0; display: grid; gap: 2px; }
    html[data-ui="modern"] .gl-rules .gl-ledger__main strong { color: #fff; font-size: 15.5px; font-weight: 650; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-rules .gl-ledger__main small { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-rules .gl-ledger > .ds-icon:last-child { color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-rules .gl-notes { display: grid; gap: 9px; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .gl-rules .gl-notes li { position: relative; padding-left: 16px; }
    html[data-ui="modern"] .gl-rules .gl-notes li::before { content: ""; position: absolute; left: 0; top: .6em; width: 6px; height: 6px; border-radius: 50%; background: rgba(255, 255, 255, .45); }
    @media (max-width: 900px) {
        html[data-ui="modern"] .gl-rules .gl-rules__split { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .gl-rules .gl-sheet { position: static; }
    }
    @media (max-width: 520px) {
        html[data-ui="modern"] .gl-rules .gl-rules__counts { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .gl-rules .gl-ledger { flex-wrap: wrap; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .gl-rules .gl-ledger { animation: none !important; }
    }
</style>

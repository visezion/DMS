{{-- Modern view, Directory > Temporary admin rights: "Boarding passes". Needs $grants, $devices, $users, $canApprove, $canRequest, $allDevices, $people. --}}
@php
    $mudTone = ['requested' => 'warning', 'approved' => 'warning', 'active' => 'success', 'rejected' => 'neutral', 'expired' => 'neutral', 'revoked' => 'neutral', 'revoking' => 'warning', 'failed' => 'danger'];
    $mudRows = $grants->values();
@endphp
<section class="mu-only mud mud-pass" data-mud="access" aria-label="Temporary administrator rights">
    <header class="mud-head">
        <div>
            <p class="mud-eyebrow">Temporary admin rights</p>
            <h1 class="mud-title">Temporary administrator rights</h1>
            <p class="mud-sub">Give someone administrator rights on one computer for a limited time. You confirm with your own password, the computer removes the rights on time by itself, and everything is audited.</p>
        </div>
        @if($canRequest)
            <details class="mud-sheet mud-pass__new" @if($errors->hasAny(['device_id', 'directory_user_id', 'account', 'minutes', 'ticket', 'reason', 'confirm_password'])) open @endif>
                <summary class="mud-btn mud-btn--primary"><x-icon name="shield-check" :size="16" /> <span>Give temporary administrator rights</span></summary>
                <div class="mud-sheet__body mu-lg mud-glass mud-pass__sheet">
                    <form method="POST" action="{{ route('admin.directory.access.request') }}" class="mud-form">
                        @csrf
                        <label class="mud-field"><span>Computer *</span><select name="device_id" required><option value="">Choose...</option>@foreach($allDevices as $d)<option value="{{ $d->id }}" @selected(old('device_id') === $d->id)>{{ $d->hostname }}</option>@endforeach</select>@error('device_id')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field"><span>Person from the directory</span><select name="directory_user_id"><option value="">(type an account below)</option>@foreach($people as $p)<option value="{{ $p->id }}" @selected(old('directory_user_id') === $p->id)>{{ $p->username }}@if($p->display_name) - {{ $p->display_name }}@endif</option>@endforeach</select>@error('directory_user_id')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field"><span>...or account name</span><input name="account" value="{{ old('account') }}" maxlength="130" placeholder="alice or LAB\alice">@error('account')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field"><span>Minutes *</span><input type="number" name="minutes" min="5" max="1440" value="{{ old('minutes', 60) }}" required>@error('minutes')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field"><span>Ticket (optional)</span><input name="ticket" value="{{ old('ticket') }}" maxlength="120">@error('ticket')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field"><span>Why *</span><input name="reason" value="{{ old('reason') }}" required maxlength="1000">@error('reason')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <div class="mud-wide mud-pass__confirm"><x-ui.confirm-password /></div>
                        <div class="mud-wide"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="shield-check" :size="16" /> <span>Give the rights</span></button></div>
                    </form>
                </div>
            </details>
        @endif
    </header>

    @if($mudRows->isEmpty())
        <div class="mu-lg mud-glass mud-glass--xl mud-empty mud-rise">
            <x-icon name="clock" :size="34" />
            <h3>No requests yet.</h3>
            <p>Use the form below to give someone administrator rights on one computer for a limited time.</p>
        </div>
    @else
        <div class="mud-pass__list">
            @foreach($mudRows as $i => $g)
                @php
                    $tone = $mudTone[$g->status] ?? 'neutral';
                    $total = max(1, (int) $g->minutes * 60);
                    $left = $g->status === 'active' && $g->expires_at ? max(0, now()->diffInSeconds($g->expires_at, false)) : null;
                    $pct = $left === null ? 0 : min(100, (int) round($left / $total * 100));
                @endphp
                <article class="mud-pass__card mu-lg mud-rise" style="--i: {{ min($i, 10) }}" data-grant="{{ $g->id }}" data-tone="{{ $tone }}">
                    <div class="mud-pass__main">
                        <p class="mud-eyebrow"><span translate="no">{{ $g->account }}</span></p>
                        <h3 translate="no">{{ $devices[$g->device_id]->hostname ?? $g->device_id }}</h3>
                        <p class="mud-hint"><span translate="no">{{ $g->reason }}</span>@if($g->ticket) &middot; <span>Ticket</span> <span translate="no">{{ $g->ticket }}</span>@endif</p>
                        <p class="mud-hint"><span>Asked by</span> <span translate="no">{{ $users[$g->requested_by]->name ?? '?' }}</span>@if($g->decided_by) &middot; <span>decided by</span> <span translate="no">{{ $users[$g->decided_by]->name ?? '?' }}</span>@endif</p>
                        @if($g->last_error)<p class="mud-err">{{ $g->last_error }}</p>@endif
                    </div>
                    <div class="mud-pass__stub">
                        <span class="mud-chip" data-tone="{{ $tone }}">{{ $g->status }}</span>
                        <p class="mud-pass__min"><b translate="no">{{ $g->minutes }}</b> <span>min</span></p>
                        <p class="mud-hint" translate="no">{{ $g->expires_at?->format('Y-m-d H:i') ?? '-' }}</p>
                        @if($left !== null)<div class="mud-pass__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}"><i style="width: {{ $pct }}%"></i></div>@endif
                    </div>
                    @if(($g->status === 'requested' && $canApprove) || (in_array($g->status, ['requested', 'approved', 'active']) && $canRequest))
                        <div class="mud-pass__acts">
                            @if($g->status === 'requested' && $canApprove)
                                <form method="POST" action="{{ route('admin.directory.access.decide', $g->id) }}" class="mud-pass__decide">@csrf<x-ui.confirm-password /><button type="submit" name="decision" value="approve" class="mud-btn mud-btn--primary mud-btn--sm">Approve</button><button type="submit" name="decision" value="reject" class="mud-btn mud-btn--sm">Reject</button></form>
                            @endif
                            @if(in_array($g->status, ['requested', 'approved', 'active']) && $canRequest)
                                <form method="POST" action="{{ route('admin.directory.access.revoke', $g->id) }}" onsubmit="return confirm('{{ $g->status === 'requested' ? 'Cancel this request for administrator rights?' : 'Revoke these administrator rights? The computer removes them the next time it checks in.' }}');">@csrf<button type="submit" class="mud-btn mud-btn--sm mud-btn--danger">{{ ['active' => 'Revoke now', 'approved' => 'Revoke'][$g->status] ?? 'Cancel request' }}</button></form>
                            @endif
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @endif
</section>

<style>
    html[data-ui="modern"] .mud-pass__new { position: relative; }
    html[data-ui="modern"] .mud-pass__new[open] .mud-sheet__body { position: absolute; right: 0; z-index: 8; width: min(640px, 88vw); background: rgb(20, 20, 26) !important; box-shadow: 0 28px 70px rgba(0, 0, 0, .65), 0 0 0 1px rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .mud-pass__list { display: grid; gap: 14px; }
    html[data-ui="modern"] .mud-pass__card { display: grid; grid-template-columns: minmax(0, 1fr) 190px; gap: 0 22px; padding: 20px 22px; border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] .mud-pass__main { display: grid; gap: 4px; align-content: start; min-width: 0; }
    html[data-ui="modern"] .mud-pass__main h3 { font-size: 22px; font-weight: 700; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mud-pass__stub { display: grid; gap: 6px; align-content: start; justify-items: start; padding-left: 22px; border-left: 2px dashed rgba(255, 255, 255, .25); }
    html[data-ui="modern"] .mud-pass__min b { font-size: 34px; font-weight: 750; letter-spacing: -.03em; }
    html[data-ui="modern"] .mud-pass__bar { width: 100%; height: 6px; border-radius: 999px; background: rgba(255, 255, 255, .15); overflow: hidden; }
    html[data-ui="modern"] .mud-pass__bar i { display: block; height: 100%; border-radius: inherit; background: var(--lg-ok); transform-origin: left; animation: mud-pass-grow 1s var(--lg-spring) both; }
    @keyframes mud-pass-grow { from { transform: scaleX(0); } }
    html[data-ui="modern"] .mud-pass__acts { grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mud-pass__decide { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 8px; }
    html[data-ui="modern"] :is(.mud-pass__decide, .mud-pass__confirm) label { color: var(--lg-text-2) !important; font-size: 12.5px; font-weight: 600; }
    html[data-ui="modern"] :is(.mud-pass__decide, .mud-pass__confirm) input { min-height: 38px; border-radius: 12px; background: rgba(255, 255, 255, .08); color: var(--lg-text); border: 1px solid var(--lg-sep); padding: 6px 12px; }
    html[data-ui="modern"] .mud-pass__confirm input { width: 100%; min-height: 44px; border-radius: 14px; }
    @media (max-width: 760px) {
        html[data-ui="modern"] .mud-pass__card { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mud-pass__stub { padding: 14px 0 0; margin-top: 12px; border-left: 0; border-top: 2px dashed rgba(255, 255, 255, .25); }
        html[data-ui="modern"] .mud-pass__new[open] .mud-sheet__body { position: static; width: auto; }
    }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mud-pass__bar i { animation: none; } }
</style>

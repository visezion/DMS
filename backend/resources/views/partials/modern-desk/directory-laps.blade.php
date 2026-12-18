{{-- Modern view, Directory > Local admin passwords: the "Keychain". One key card per managed account, a decision tray, enroll as a sheet. --}}
@php
    $mudTone = ['ok' => 'success', 'pending' => 'warning', 'rotating' => 'warning', 'failed' => 'danger'];
    $mudOk = $accounts->getCollection()->where('status', 'ok')->count();
    $mudAttention = $accounts->getCollection()->whereIn('status', ['failed', 'pending', 'rotating'])->count();
@endphp
<section class="mu-only mud mud-laps" data-mud="laps" aria-label="Local administrator passwords">
    <header class="mud-head">
        <div>
            <p class="mud-eyebrow">Keychain</p>
            <h1 class="mud-title">Local administrator passwords</h1>
            <p class="mud-sub">DMS sets a different random password for a local administrator account on each computer, keeps it encrypted, and changes it again after use.</p>
        </div>
        @if($canManage)
            <details class="mud-sheet mud-laps__enroll">
                <summary class="mud-btn mud-btn--primary"><x-icon name="plus" :size="16" /> <span>Manage a local administrator account</span></summary>
                <div class="mud-sheet__body mu-lg mud-glass mud-laps__sheet">
                    <form method="POST" action="{{ route('admin.directory.laps.enroll') }}" class="mud-form">
                        @csrf
                        <label class="mud-field"><span>Computer *</span><select name="device_id" required><option value="">Choose...</option>@foreach($allDevices as $d)<option value="{{ $d->id }}" @selected(old('device_id') === $d->id)>{{ $d->hostname }}</option>@endforeach</select>@error('device_id')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field"><span>Account name *</span><input name="account_name" value="{{ old('account_name') }}" required maxlength="64" placeholder="dmsadmin">@error('account_name')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <label class="mud-field"><span>Change every (hours)</span><input type="number" name="interval_hours" value="{{ old('interval_hours') }}" min="1" max="8760" placeholder="720">@error('interval_hours')<span class="mud-err">{{ $message }}</span>@enderror</label>
                        <p class="mud-hint mud-wide">Use a dedicated account that DMS owns. The account must already exist on the computer, or be created by your imaging process; DMS only changes its password. The built-in Administrator account is not special-cased here: name it explicitly if you want it managed.</p>
                        <div class="mud-wide"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="play" :size="16" /> <span>Start managing</span></button></div>
                    </form>
                </div>
            </details>
        @endif
    </header>

    @if($pending->isNotEmpty() && $canApprove)
        <div class="mud-laps__tray mu-lg mud-glass mud-rise" aria-label="Waiting for your decision">
            <p class="mud-eyebrow">Waiting for your decision</p>
            <ul class="mud-group">
                @foreach($pending as $p)
                    <li>
                        <form method="POST" action="{{ route('admin.directory.laps.decide', $p->id) }}" class="mud-laps__decide">@csrf
                            <span class="mud-row__main"><strong>{{ $p->reason }}</strong></span>
                            <input name="note" placeholder="Note (optional)" aria-label="Note (optional)">
                            <x-ui.confirm-password />
                            <button type="submit" name="decision" value="approve" class="mud-btn mud-btn--primary mud-btn--sm"><x-icon name="check" :size="14" /> <span>Approve</span></button>
                            <button type="submit" name="decision" value="reject" class="mud-btn mud-btn--sm">Reject</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($accounts->count() === 0)
        <div class="mu-lg mud-glass mud-glass--xl mud-empty mud-rise">
            <svg class="mud-laps__ring" viewBox="0 0 80 80" aria-hidden="true" focusable="false"><circle cx="30" cy="40" r="16" /><path d="M46 40 H72 M62 40 V50 M70 40 V47" /></svg>
            <h3>No account is managed yet.</h3>
            <p>Choose a computer and an account name below to start managing its password.</p>
        </div>
    @else
        <p class="mud-laps__sum"><span class="mud-chip" data-tone="success"><b translate="no">{{ $mudOk }}</b> <span>ok</span></span>
            @if($mudAttention > 0)<span class="mud-chip" data-tone="warning"><b translate="no">{{ $mudAttention }}</b> <span>need attention</span></span>@endif</p>
        <div class="mud-laps__grid">
            @foreach($accounts as $i => $a)
                @php $tone = $mudTone[$a->status] ?? 'neutral'; @endphp
                <a class="mud-laps__key mu-lg mud-rise" style="--i: {{ min($i, 12) }}" href="{{ route('admin.directory.laps.show', $a->id) }}" data-tone="{{ $tone }}">
                    <span class="mud-laps__bow"><x-icon name="key-round" :size="22" /></span>
                    <span class="mud-row__main">
                        <strong translate="no">{{ $devices[$a->device_id]->hostname ?? $a->device_id }}</strong>
                        <small translate="no">{{ $a->account_name }}</small>
                    </span>
                    <span class="mud-chip" data-tone="{{ $tone }}">{{ $a->status }}</span>
                    <span class="mud-laps__times">
                        <span><small>Changed</small> <span>{{ $a->rotated_at?->diffForHumans() ?? 'not yet' }}</span></span>
                        <span><small>Next change</small> <span>{{ $a->next_rotation_at?->diffForHumans() ?? '-' }}</span></span>
                    </span>
                    @if($a->last_error)<span class="mud-err">{{ $a->last_error }}</span>@endif
                    <span class="mud-laps__open">Open <x-icon name="arrow-right" :size="15" /></span>
                </a>
            @endforeach
        </div>
        <div class="mud-pager">{{ $accounts->links() }}</div>
    @endif
</section>

<style>
    html[data-ui="modern"] .mud-laps__sheet { margin-top: 12px; min-width: min(560px, 86vw); }
    html[data-ui="modern"] .mud-laps__enroll { position: relative; }
    html[data-ui="modern"] .mud-laps__enroll[open] .mud-sheet__body { position: absolute; right: 0; z-index: 8; }
    html[data-ui="modern"] .mud-laps__sum { display: flex; gap: 8px; margin-bottom: 14px; }
    html[data-ui="modern"] .mud-laps__grid { display: grid; gap: 14px; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); }
    html[data-ui="modern"] .mud-laps__key { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 12px 14px; padding: 18px; border-radius: var(--lg-r-lg); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mud-laps__key:hover { transform: translateY(-4px) rotate(-.4deg); }
    html[data-ui="modern"] .mud-laps__key:active { transform: scale(.97); }
    html[data-ui="modern"] .mud-laps__bow { display: grid; place-items: center; width: 46px; height: 46px; border-radius: 50%; background: linear-gradient(145deg, #f4f4f5, #a1a1aa); color: #0b0b0f; box-shadow: inset 0 1px 0 #fff, 0 6px 14px rgba(0, 0, 0, .35); }
    html[data-ui="modern"] .mud-laps__times { grid-column: 1 / -1; display: grid; grid-template-columns: 1fr 1fr; gap: 8px; padding-top: 12px; border-top: 1px solid var(--lg-sep); font-size: 13px; }
    html[data-ui="modern"] .mud-laps__times small { display: block; color: var(--lg-text-3); font-size: 11.5px; }
    html[data-ui="modern"] .mud-laps__key > .mud-err { grid-column: 1 / -1; }
    html[data-ui="modern"] .mud-laps__open { grid-column: 1 / -1; display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-laps__tray { margin-bottom: 16px; display: grid; gap: 10px; }
    html[data-ui="modern"] .mud-laps__decide { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; width: 100%; }
    html[data-ui="modern"] .mud-laps__decide > input { max-width: 200px; min-height: 38px; border-radius: 12px; padding: 6px 12px; }
    html[data-ui="modern"] .mud-laps__decide label { color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .mud-laps__decide input[type="password"] { background: rgba(255, 255, 255, .08); color: var(--lg-text); border-color: var(--lg-sep); min-height: 38px; border-radius: 12px; }
    html[data-ui="modern"] .mud-laps__ring { width: 120px; fill: none; stroke: rgba(255, 255, 255, .8); stroke-width: 3; stroke-linecap: round; stroke-dasharray: 220; stroke-dashoffset: 220; animation: mud-draw 1.4s var(--lg-spring) .2s forwards; }
    @media (max-width: 760px) { html[data-ui="modern"] .mud-laps__enroll[open] .mud-sheet__body { position: static; } html[data-ui="modern"] .mud-laps__sheet { min-width: 0; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mud-laps__key { transition: none; } html[data-ui="modern"] .mud-laps__ring { animation: none; stroke-dashoffset: 0; } }
</style>

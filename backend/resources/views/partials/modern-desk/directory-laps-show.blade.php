{{-- Modern view, Directory > one local admin password: the "Vault door". Needs $account, $device, $revealed, $canReveal, $canManage. --}}
@php $mudTone = ['ok' => 'success', 'pending' => 'warning', 'rotating' => 'warning', 'failed' => 'danger'][$account->status] ?? 'neutral'; @endphp
<section class="mu-only mud mud-vault" data-mud="laps-show" aria-label="Local admin password">
    <div class="mud-vault__door mu-lg mud-glass--xl mud-rise">
        <div class="mud-vault__dial" aria-hidden="true">
            <svg viewBox="0 0 120 120" focusable="false"><circle cx="60" cy="60" r="54" /><circle cx="60" cy="60" r="38" /><g class="mud-vault__spokes"><path d="M60 22 V98 M22 60 H98 M33 33 L87 87 M87 33 L33 87" /></g><circle cx="60" cy="60" r="9" /></svg>
        </div>
        <div class="mud-vault__id">
            <p class="mud-eyebrow">Local admin password</p>
            <h1 class="mud-title" translate="no">{{ $device->hostname ?? 'Computer' }}</h1>
            <p class="mud-sub"><span translate="no">{{ $account->account_name }}</span></p>
            <div class="mud-actions" style="margin-top:12px">
                <span class="mud-chip" data-tone="{{ $mudTone }}">{{ $account->status }}</span>
                <span class="mud-chip">Changed {{ $account->rotated_at?->diffForHumans() ?? 'not yet' }}</span>
                <span class="mud-chip">Generation <b translate="no">{{ $account->generation }}</b></span>
            </div>
            @if($account->last_error)<p class="mud-err" style="margin-top:8px">{{ $account->last_error }}</p>@endif
        </div>
    </div>

    @if($revealed !== null)
        <div class="mud-vault__reveal mu-lg mud-glass mud-rise" data-revealed role="status">
            <h3>Password for {{ $account->account_name }}</h3>
            <p><code class="mud-vault__code">{{ $revealed }}</code></p>
            <p class="mud-hint">Shown once; this page is not stored. DMS changes the password again{{ $account->reveal_rotation_due_at ? ' at about '.$account->reveal_rotation_due_at->format('H:i') : '' }}, so write it down only if you need it now. This reveal is recorded in the audit log.</p>
        </div>
    @endif

    <div class="mud-vault__cols">
        <div class="mu-lg mud-glass mud-rise" style="--i: 1">
            <h3 class="mud-vault__h"><x-icon name="eye" :size="18" /> <span>Show the password</span></h3>
            @if(! $canReveal)
                <div class="mud-empty"><x-icon name="lock" :size="26" /><h3>You do not have permission to show local administrator passwords.</h3></div>
            @elseif(! $account->sealed)
                <div class="mud-empty"><x-icon name="clock" :size="26" /><h3>No password is stored yet. The computer sets one the next time it checks in.</h3></div>
            @else
                <form method="POST" action="{{ route('admin.directory.laps.reveal', $account->id) }}" class="mud-form" style="margin-top:12px">@csrf
                    <label class="mud-field mud-wide"><span>Why do you need it? (recorded)</span><input name="reason" required maxlength="1000" placeholder="Why do you need it? (recorded)" value="{{ old('reason') }}"></label>
                    <div class="mud-wide mud-vault__confirm"><x-ui.confirm-password /></div>
                    <div class="mud-wide"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="eye" :size="16" /> <span>Show password</span></button></div>
                    <p class="mud-hint mud-wide">The password is changed again shortly after you have seen it.</p>
                </form>
            @endif
        </div>

        @if($canManage)
            <div class="mu-lg mud-glass mud-rise" style="--i: 2">
                <h3 class="mud-vault__h"><x-icon name="refresh-cw" :size="18" /> <span>Change the password</span></h3>
                <form method="POST" action="{{ route('admin.directory.laps.rotate', $account->id) }}" class="mud-form" style="margin-top:12px">@csrf
                    <p class="mud-hint mud-wide">Set a new random password now (applied the next time the computer checks in).</p>
                    <div class="mud-wide"><button type="submit" class="mud-btn">Change password now</button></div>
                </form>
            </div>
        @endif
    </div>
    <p class="mud-vault__back"><a class="mud-btn mud-btn--sm" href="{{ route('admin.directory.laps.index') }}"><x-icon name="arrow-left" :size="14" /> <span>Back to the list</span></a></p>
</section>

<style>
    html[data-ui="modern"] .mud-vault__door { display: flex; align-items: center; gap: 28px; padding: 28px; margin-bottom: 16px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mud-vault__dial { flex: none; width: 128px; height: 128px; }
    html[data-ui="modern"] .mud-vault__dial svg { width: 100%; height: 100%; fill: rgba(255, 255, 255, .06); stroke: rgba(255, 255, 255, .85); stroke-width: 2.5; stroke-linecap: round; }
    html[data-ui="modern"] .mud-vault__spokes { transform-origin: 60px 60px; animation: mud-vault-spin 24s linear infinite; }
    @keyframes mud-vault-spin { to { transform: rotate(360deg); } }
    html[data-ui="modern"] .mud-vault__cols { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); align-items: start; }
    html[data-ui="modern"] .mud-vault__h { display: flex; align-items: center; gap: 9px; font-size: 17px; font-weight: 650; }
    html[data-ui="modern"] .mud-vault__reveal { margin-bottom: 16px; display: grid; gap: 10px; border-color: rgba(251, 191, 36, .55); }
    html[data-ui="modern"] .mud-vault__code { display: block; padding: 14px 16px; border-radius: 14px; background: rgba(0, 0, 0, .4); color: #f5f5f7; font: 600 20px/1.3 ui-monospace, Consolas, monospace; overflow-wrap: anywhere; user-select: all; }
    html[data-ui="modern"] .mud-vault__confirm label { color: var(--lg-text-2) !important; font-size: 12.5px; font-weight: 600; }
    html[data-ui="modern"] .mud-vault__confirm input { width: 100%; min-height: 44px; border-radius: 14px; background: rgba(255, 255, 255, .08); color: var(--lg-text); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mud-vault__back { margin-top: 16px; }
    @media (max-width: 640px) { html[data-ui="modern"] .mud-vault__door { flex-direction: column; align-items: flex-start; padding: 20px; } html[data-ui="modern"] .mud-vault__dial { width: 88px; height: 88px; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mud-vault__spokes { animation: none; } }
</style>

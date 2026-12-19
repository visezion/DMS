{{--
    Modern view, Directory > Sources and sign-in: a "Settings app". Every connected source is an inset grouped list (status, configure,
    preview, sync now, last sync, the preview of what a sync would change, the single sign-on redirect address); the sign-in policy is a
    second group with an iOS switch and two number rows. Reads the view's $instances, $last, $preview, $callbackUrl, $policy, $canManage,
    $isPlatformAdmin, $stateTone. Real data only. Shown only in the modern view.
--}}
<section class="mu-only mud mud-ds" data-mu-desk="directory-sources" aria-label="Sources and sign-in">
    <header class="mud-head">
        <div>
            <p class="mud-eyebrow">Directory</p>
            <h1 class="mud-title">Sources and sign-in</h1>
            <p class="mud-sub">Optional. DMS works without any of this. A directory server fills the Directory automatically; single sign-on lets administrators sign in with your identity provider. Local sign-in with a password and MFA always remains for break-glass accounts.</p>
        </div>
        <a class="mud-btn" href="{{ route('admin.integrations.index') }}"><x-icon name="settings" :size="16" /> Add or change in Settings &gt; Integrations</a>
    </header>

    <h2 class="mud-group-label">Connected sources</h2>
    @forelse($instances as $n => $i)
        @php $ldap = $i->connector === 'ldap'; $tone = $stateTone($i->state); @endphp
        <article class="mud-ds-source mu-lg mud-glass mud-glass--flush mud-rise" style="--i: {{ min($n, 8) }}" data-source="{{ $i->id }}">
            <header class="mud-ds-source__head">
                <span class="mud-ds-icon" aria-hidden="true"><x-icon :name="$ldap ? 'server' : 'key-round'" :size="22" /></span>
                <div class="mud-row__main">
                    <strong translate="no">{{ $i->name }}</strong>
                    <small>{{ $ldap ? 'directory server: read-only sync' : 'single sign-on (OpenID Connect)' }}</small>
                </div>
                <span class="mud-chip" data-tone="{{ $tone }}">{{ \App\Models\ConnectorInstance::stateLabel($i->state) }}</span>
            </header>
            <ul class="mud-group mud-ds-rows">
                @if($i->last_checked_at)<li><div class="mud-row__main"><small>checked {{ $i->last_checked_at->diffForHumans() }}</small></div></li>@endif
                @if($i->last_error)<li><div class="mud-row__main"><small class="mud-ds-err">Last error: {{ $i->last_error }}</small></div></li>@endif
                <li><a class="mud-row__main mud-ds-link" href="{{ route('admin.integrations.edit', $i->id) }}"><strong><x-icon name="settings" :size="15" /> Configure</strong></a><x-icon name="chevron-right" :size="16" /></li>
                @if($ldap)
                    @php $rep = $last[$i->id] ?? null; $pre = $preview[$i->id] ?? null; @endphp
                    @if($rep)
                        <li><div class="mud-row__main"><small>Last sync {{ \Illuminate\Support\Carbon::parse($rep['finished_at'])->diffForHumans() }}:
                            @if($rep['aborted'])<span class="mud-ds-err">stopped - {{ $rep['aborted'] }}</span>
                            @else people +{{ $rep['users']['create'] }} / changed {{ $rep['users']['update'] }} / disabled {{ $rep['users']['disable'] + $rep['users']['deprovision'] }}; groups +{{ $rep['groups']['create'] }}; computers +{{ $rep['computers']['create'] }}.@endif</small></div></li>
                    @endif
                    @if($pre)
                        <li class="mud-ds-pre"><details @if(! $rep || $pre['finished_at'] > ($rep['finished_at'] ?? '')) open @endif><summary>What a sync would change (preview from {{ \Illuminate\Support\Carbon::parse($pre['finished_at'])->diffForHumans() }}, nothing was changed)</summary>
                            @if($pre['aborted'])<p class="mud-ds-err">{{ $pre['aborted'] }}</p>
                            @else<ul>@forelse($pre['changes'] as $line)<li translate="no">{{ $line }}</li>@empty<li>No changes.</li>@endforelse</ul>@endif</details></li>
                    @endif
                    @if($canManage)
                        <li class="mud-ds-sync">
                            <form method="POST" action="{{ route('admin.directory.sources.sync', $i->id) }}">@csrf<input type="hidden" name="mode" value="preview"><button type="submit" class="mud-btn mud-btn--sm"><x-icon name="eye" :size="15" /> Preview</button></form>
                            <form method="POST" action="{{ route('admin.directory.sources.sync', $i->id) }}">@csrf<input type="hidden" name="mode" value="run"><button type="submit" class="mud-btn mud-btn--primary mud-btn--sm"><x-icon name="refresh-cw" :size="15" /> Sync now</button></form>
                        </li>
                    @endif
                @else
                    <li><div class="mud-row__main"><small>Register this redirect address at your identity provider:</small><code data-sso-callback>{{ $callbackUrl }}</code></div></li>
                @endif
            </ul>
        </article>
    @empty
        <div class="mu-lg mud-glass mud-glass--xl mud-empty">
            <x-icon name="plug" :size="34" />
            <h3>No directory server or single sign-on configured.</h3>
            <p>DMS works fully without them. Connect one in Settings to fill the directory automatically.</p>
            <a class="mud-btn mud-btn--primary" href="{{ route('admin.integrations.index') }}">Add or change in Settings &gt; Integrations</a>
        </div>
    @endforelse

    <h2 class="mud-group-label">Sign-in and privileged access policy</h2>
    <form method="POST" action="{{ route('admin.directory.sources.policy') }}" class="mud-ds-policy mu-lg mud-glass mud-glass--flush">
        @csrf
        <ul class="mud-group">
            <li>
                <div class="mud-row__main"><strong>Allow local password sign-in for everyone.</strong><small>When off, only platform administrators with MFA can still sign in locally (break-glass); everyone else uses single sign-on.</small></div>
                <label class="mud-switch"><input type="checkbox" name="local_login" value="1" @checked($policy['local_login']) @disabled(! $isPlatformAdmin) aria-label="Allow local password sign-in for everyone"><i></i></label>
            </li>
            <li>
                <label class="mud-row__main" for="mud-ds-max"><strong>Longest temporary admin period (minutes)</strong></label>
                <input id="mud-ds-max" class="mud-ds-num" type="number" name="max_minutes" min="5" max="1440" value="{{ old('max_minutes', $policy['max_minutes']) }}">
                @error('max_minutes')<span class="mud-err">{{ $message }}</span>@enderror
            </li>
            <li>
                <label class="mud-row__main" for="mud-ds-rot"><strong>Change the password this many minutes after it was shown</strong></label>
                <input id="mud-ds-rot" class="mud-ds-num" type="number" name="rotate_after_reveal_minutes" min="1" max="1440" value="{{ old('rotate_after_reveal_minutes', $policy['rotate_after_reveal_minutes']) }}">
                @error('rotate_after_reveal_minutes')<span class="mud-err">{{ $message }}</span>@enderror
            </li>
        </ul>
        <div class="mud-ds-save"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="check" :size="16" /> Save policy</button></div>
    </form>
</section>

<style>
    html[data-ui="modern"] .mud h2.mud-group-label { margin: 26px 0 10px 6px; }
    html[data-ui="modern"] .mud-ds-source { margin-bottom: 16px; }
    html[data-ui="modern"] .mud-ds-source__head { display: flex; align-items: center; gap: 14px; padding: 18px 20px 12px; }
    html[data-ui="modern"] .mud-ds-icon { flex: none; display: grid; place-items: center; width: 46px; height: 46px; border-radius: 14px; background: rgba(255, 255, 255, .14); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mud-ds-rows { margin: 0 14px 14px; }
    html[data-ui="modern"] .mud-ds-err { color: var(--lg-bad); }
    html[data-ui="modern"] .mud-ds-link strong { display: inline-flex; align-items: center; gap: 8px; }
    html[data-ui="modern"] .mud-ds-rows li:has(> .mud-ds-link) { justify-content: space-between; }
    html[data-ui="modern"] .mud-ds-rows code { font-size: 13px; padding: 4px 8px; border-radius: 8px; background: rgba(0, 0, 0, .3); overflow-wrap: anywhere; user-select: all; }
    html[data-ui="modern"] .mud-ds-pre { display: block !important; }
    html[data-ui="modern"] .mud-ds-pre summary { cursor: pointer; font-size: 13.5px; font-weight: 600; }
    html[data-ui="modern"] .mud-ds-pre ul { margin: 8px 0 0; padding-left: 18px; max-height: 260px; overflow: auto; font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-ds-sync { justify-content: flex-end; flex-wrap: wrap; gap: 8px !important; }
    html[data-ui="modern"] .mud-ds-policy { padding-bottom: 16px; }
    html[data-ui="modern"] .mud-ds-policy .mud-group { margin: 14px; }
    html[data-ui="modern"] .mud-ds-num { width: 110px; min-height: 38px; padding: 6px 12px; border-radius: 12px; text-align: right; font: 600 15px var(--lg-font); }
    html[data-ui="modern"] .mud-ds-save { padding: 0 18px; }
    @media (max-width: 760px) { html[data-ui="modern"] .mud-ds-source__head { flex-wrap: wrap; } html[data-ui="modern"] .mud-ds-num { width: 100%; text-align: left; } }
</style>

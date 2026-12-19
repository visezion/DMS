{{--
    Modern view, Directory > Overview: the "Contacts home". A big greeting title, one wide glass tile for people with a drawing ring of
    active versus inactive, four app-icon tiles for groups, computers, local admin passwords and temporary rights, and the connected
    sources as an inset list. Real numbers from OverviewController only. Shown only in the modern view (.mu-only).
--}}
@php
    $muTotalPeople = max(1, $counts['users'] + $counts['users_inactive']);
    $muRing = round(($counts['users'] / $muTotalPeople) * 100, 1);
    $muTiles = [
        ['groups', 'users-round', 'Groups', $counts['groups'], route('admin.directory.groups.index'), null],
        ['computers', 'monitor', 'Computers', $counts['computers'], route('admin.directory.computers.index'), null],
        ['laps', 'key-round', 'Local admin passwords', $counts['laps'], route('admin.directory.laps.index'), null],
        ['access', 'clock', 'Temporary admin rights', $counts['grants_active'], route('admin.directory.access.index'), $counts['grants_pending'] > 0 ? 'warning' : null],
    ];
@endphp
<section class="mu-only mud mud-home" data-mud="index" aria-label="Directory">
    <div class="mud-head mud-rise">
        <div>
            <p class="mud-eyebrow">Directory</p>
            <h1 class="mud-title">Your directory</h1>
            <p class="mud-sub">Everyone and everything DMS knows about in your organization.</p>
        </div>
        <div class="mud-actions">
            <a class="mud-btn mud-btn--primary" href="{{ route('admin.directory.users.index') }}"><x-icon name="users" :size="16" /> <span>People</span></a>
            <a class="mud-btn" href="{{ route('admin.directory.sources.index') }}"><x-icon name="plug" :size="16" /> <span>Sources and sign-in</span></a>
        </div>
    </div>

    <div class="mud-bento">
        <a class="mu-lg mud-glass mud-glass--xl mud-big mud-rise" style="--i:1" href="{{ route('admin.directory.users.index') }}" data-mud-tile="users">
            <svg class="mud-ring" viewBox="0 0 120 120" aria-hidden="true" focusable="false">
                <circle class="mud-ring__track" cx="60" cy="60" r="50" />
                <circle class="mud-ring__arc" cx="60" cy="60" r="50" pathLength="100" style="--arc: {{ $muRing }}" />
            </svg>
            <span class="mud-big__body">
                <span class="mud-eyebrow">People</span>
                <strong class="mud-big__n" translate="no">{{ $counts['users'] }}</strong>
                <span class="mud-big__hint"><span class="mud-chip" data-tone="{{ $counts['users_inactive'] > 0 ? 'warning' : 'success' }}"><span translate="no">{{ $counts['users_inactive'] }}</span> <span>suspended or disabled</span></span></span>
            </span>
        </a>

        @foreach ($muTiles as $k => [$key, $icon, $label, $n, $url, $tone])
            <a class="mu-lg mud-glass mud-tile mud-rise" style="--i: {{ $k + 2 }}" href="{{ $url }}" data-mud-tile="{{ $key }}">
                <span class="mud-tile__icon"><x-icon :name="$icon" :size="26" /></span>
                <strong class="mud-tile__n" translate="no">{{ $n }}</strong>
                <span class="mud-tile__label">{{ $label }}</span>
                @if ($key === 'groups')<span class="mud-tile__sub"><span translate="no">{{ $counts['ous'] }}</span> <span>units</span></span>@endif
                @if ($key === 'computers')<span class="mud-tile__sub"><span translate="no">{{ $counts['computers_linked'] }}</span> <span>linked to an enrolled device</span></span>@endif
                @if ($key === 'laps')<span class="mud-tile__sub">accounts with a managed password</span>@endif
                @if ($key === 'access')<span class="mud-tile__sub">@if ($tone)<span class="mud-chip" data-tone="warning"><span translate="no">{{ $counts['grants_pending'] }}</span> <span>waiting for approval</span></span>@else<span>active now</span>@endif</span>@endif
            </a>
        @endforeach
    </div>

    <div class="mud-pair">
        <div class="mud-rise" style="--i:6">
            <p class="mud-group-label">Connected sources</p>
            @if ($sources->isEmpty())
                <div class="mu-lg mud-glass"><div class="mud-empty">
                    <h3>No sources connected</h3>
                    <p>None. DMS works fully without them; people can be added by hand or imported from a CSV file.</p>
                    <a class="mud-btn mud-btn--primary mud-btn--sm" href="{{ route('admin.directory.sources.index') }}">Sources and sign-in</a>
                </div></div>
            @else
                <ul class="mud-group mu-lg">
                    @foreach ($sources as $s)
                        <li>
                            <span class="mud-row__main"><strong>{{ $s->name }}</strong><small>{{ $s->connector === 'ldap' ? 'directory server' : 'single sign-on' }}</small></span>
                            <span class="mud-chip" data-tone="{{ in_array($s->state, ['enabled', 'active'], true) ? 'success' : (in_array($s->state, ['error', 'failed'], true) ? 'danger' : 'warning') }}">{{ \App\Models\ConnectorInstance::stateLabel($s->state) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
        <div class="mud-rise" style="--i:7">
            <p class="mud-group-label">My sign-in security</p>
            <a class="mu-lg mud-glass mud-sec" href="{{ route('admin.account.keys') }}">
                <span class="mud-tile__icon"><x-icon name="shield-check" :size="26" /></span>
                <span class="mud-row__main"><strong>My sign-in security: security keys and recovery codes</strong><small>Add a passkey or hardware key for the console.</small></span>
                <x-icon name="arrow-right" :size="18" />
            </a>
        </div>
    </div>
</section>
<style>
    html[data-ui="modern"] .mud-bento { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
    html[data-ui="modern"] .mud-big { grid-column: span 2; grid-row: span 2; display: flex; align-items: center; gap: 28px; min-height: 280px; transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mud-big:hover, html[data-ui="modern"] .mud-tile:hover, html[data-ui="modern"] .mud-sec:hover { transform: translateY(-3px); }
    html[data-ui="modern"] .mud-big:active, html[data-ui="modern"] .mud-tile:active { transform: scale(.97); }
    html[data-ui="modern"] .mud-ring { flex: none; width: clamp(130px, 16vw, 190px); height: auto; transform: rotate(-90deg); }
    html[data-ui="modern"] .mud-ring__track { fill: none; stroke: rgba(255, 255, 255, .14); stroke-width: 9; }
    html[data-ui="modern"] .mud-ring__arc { fill: none; stroke: #f4f4f5; stroke-width: 9; stroke-linecap: round; stroke-dasharray: 100; stroke-dashoffset: 100; animation: mud-ring 1.4s var(--lg-spring) .3s forwards; }
    @keyframes mud-ring { to { stroke-dashoffset: calc(100 - var(--arc)); } }
    html[data-ui="modern"] .mud-big__body { display: grid; gap: 8px; min-width: 0; }
    html[data-ui="modern"] .mud-big__n { font-size: clamp(54px, 7vw, 92px); line-height: .95; font-weight: 750; letter-spacing: -.05em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mud-tile { grid-column: span 1; display: grid; align-content: space-between; gap: 6px; min-height: 134px; transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mud-tile__icon { display: grid; place-items: center; width: 48px; height: 48px; border-radius: 15px; background: var(--lg-control-on); color: var(--lg-on-light); box-shadow: 0 6px 16px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mud-tile__icon .ds-icon { color: var(--lg-on-light) !important; filter: none !important; }
    html[data-ui="modern"] .mud-tile__n { font-size: 34px; line-height: 1; font-weight: 750; letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mud-tile__label { font-size: 14px; font-weight: 600; }
    html[data-ui="modern"] .mud-tile__sub { font-size: 12.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mud-pair { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 14px; margin-top: 8px; }
    html[data-ui="modern"] .mud-sec { display: flex; align-items: center; gap: 14px; padding: 16px; border-radius: var(--lg-r-lg); transition: transform .35s var(--lg-spring); }
    @media (max-width: 1100px) { html[data-ui="modern"] .mud-bento { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 760px) {
        html[data-ui="modern"] .mud-pair { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mud-big { flex-direction: column; align-items: flex-start; gap: 14px; min-height: 0; }
    }
    @media (max-width: 480px) { html[data-ui="modern"] .mud-bento { grid-template-columns: minmax(0, 1fr); } html[data-ui="modern"] .mud-big { grid-column: span 1; grid-row: auto; } }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mud-ring__arc { animation: none; stroke-dashoffset: calc(100 - var(--arc)); }
        html[data-ui="modern"] .mud-big, html[data-ui="modern"] .mud-tile, html[data-ui="modern"] .mud-sec { transition: none; }
    }
</style>

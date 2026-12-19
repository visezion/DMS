{{--
    Modern view, Windows sign-in > Settings: a phone "Settings" app. A status banner, then one inset grouped list per section with iOS
    switches and steppers, and a floating save capsule. Same form, route and field names as the classic page. Reads $s, $serviceEnabled,
    $canManage, $canIntegrations, $ldapInstances, $sambaInstances. Shown only in the modern view (.mu-only).
--}}
@php
    $muLdap = ! empty($s['ldap_connector_id']);
    $muSamba = ! empty($s['samba_connector_id']);
    $muDis = $canManage ? '' : 'disabled';
    $muMap = old('attribute_map', collect($s['attribute_map'])->map(fn ($v, $k) => $k.'='.$v)->implode("\n"));
    $muAvail = old('on_bridge_unavailable', $s['on_bridge_unavailable']);
@endphp

<section class="mu-only mud mud-set" data-mu-desk="logon-settings" aria-label="Windows sign-in settings">
    <header class="mud-head">
        <div>
            <p class="mud-eyebrow">Windows sign-in</p>
            <h1 class="mud-title">Windows sign-in</h1>
            <p class="mud-sub">Sign in to Windows with directory accounts</p>
        </div>
        <div class="mud-set-state">
            <span class="mud-chip" data-tone="{{ $serviceEnabled ? 'success' : 'warning' }}">{{ $serviceEnabled ? 'Enabled' : 'Disabled' }}</span>
            <span class="mud-chip" data-tone="{{ $muLdap ? 'success' : 'warning' }}">{{ $muLdap ? 'OpenLDAP chosen' : 'OpenLDAP not chosen' }}</span>
            <span class="mud-chip" data-tone="{{ $muSamba ? 'success' : 'warning' }}">{{ $muSamba ? 'Samba AD chosen' : 'Samba AD not chosen' }}</span>
        </div>
    </header>

    <form method="POST" action="{{ route('admin.identity.logon.settings.update') }}" class="mud-set-form">
        @csrf

        <div class="mud-set-grid">
            <div class="mud-rise" style="--i:0">
                <p class="mud-group-label">Service</p>
                <ul class="mud-group">
                    <li>
                        <span class="mud-row__main"><strong>Windows sign-in service: enabled</strong><small>The sign-in service is part of DMS and runs on this server. Turn it on when the connections below are ready.</small></span>
                        <label class="mud-switch"><input type="checkbox" name="service_enabled" value="1" @checked($serviceEnabled) {{ $muDis }} aria-label="Windows sign-in service: enabled"><i></i></label>
                    </li>
                    <li>
                        <span class="mud-row__main"><strong>Service port</strong><small>The HTTPS port computers use on this DMS server.</small></span>
                        <input class="mud-set-num" type="number" name="service_port" min="1024" max="65535" value="{{ old('service_port', $s['service_port']) }}" {{ $muDis }} aria-label="Service port">
                    </li>
                </ul>

                <p class="mud-group-label">Directory connections</p>
                <ul class="mud-group">
                    <li class="mud-set-stack">
                        <label class="mud-field"><span>OpenLDAP (where people sign in today)</span>
                            <select name="ldap_connector_id" {{ $muDis }}>
                                <option value="">Not chosen</option>
                                @foreach ($ldapInstances as $i)<option value="{{ $i->id }}" @selected(old('ldap_connector_id', $s['ldap_connector_id']) === $i->id) translate="no">{{ $i->name }} ({{ app(\App\Support\UiTextLocalizer::class)->translatePlain(\App\Models\ConnectorInstance::stateLabel($i->state), app()->getLocale())['text'] }})</option>@endforeach
                            </select></label>
                        <small class="mud-hint">Choose a directory server (LDAP) connection.</small>
                    </li>
                    <li class="mud-set-stack">
                        <label class="mud-field"><span>Samba AD (what Windows signs in to)</span>
                            <select name="samba_connector_id" {{ $muDis }}>
                                <option value="">Not chosen</option>
                                @foreach ($sambaInstances as $i)<option value="{{ $i->id }}" @selected(old('samba_connector_id', $s['samba_connector_id']) === $i->id) translate="no">{{ $i->name }} ({{ app(\App\Support\UiTextLocalizer::class)->translatePlain(\App\Models\ConnectorInstance::stateLabel($i->state), app()->getLocale())['text'] }})</option>@endforeach
                            </select></label>
                        <small class="mud-hint">Choose a Samba AD connection.</small>
                    </li>
                </ul>
                <p class="mud-hint mud-set-note">Passwords of the service accounts are kept in Integrations, never here.</p>
                @if ($canIntegrations)
                    <div class="mud-actions">
                        <a class="mud-btn mud-btn--sm" href="{{ route('admin.integrations.create', 'samba_ad') }}">Add a Samba AD connection</a>
                        <a class="mud-btn mud-btn--sm" href="{{ route('admin.integrations.index') }}">All integrations</a>
                    </div>
                @endif

                <p class="mud-group-label">People and accounts</p>
                <ul class="mud-group">
                    <li class="mud-set-stack">
                        <label class="mud-field"><span>User name attribute</span><input name="username_attribute" required value="{{ old('username_attribute', $s['username_attribute']) }}" {{ $muDis }}></label>
                        <small class="mud-hint">The OpenLDAP attribute people sign in with, usually uid.</small>
                    </li>
                    <li class="mud-set-stack">
                        <label class="mud-field"><span>Attribute map</span><textarea name="attribute_map" rows="5" class="mud-set-mono" {{ $muDis }}>{{ $muMap }}</textarea></label>
                        <small class="mud-hint">One line per attribute: directory attribute = LDAP attribute, for example sAMAccountName=uid.</small>
                    </li>
                    <li>
                        <span class="mud-row__main"><strong>Create the Samba AD account automatically on first sign-in (managed OU only)</strong></span>
                        <label class="mud-switch"><input type="checkbox" name="auto_provisioning" value="1" @checked(old('auto_provisioning', $s['auto_provisioning'])) {{ $muDis }} aria-label="Create the Samba AD account automatically on first sign-in (managed OU only)"><i></i></label>
                    </li>
                </ul>
            </div>

            <div class="mud-rise" style="--i:1">
                <p class="mud-group-label">Limits and fallback</p>
                <ul class="mud-group">
                    <li><span class="mud-row__main"><strong>Attempts per user per minute</strong></span><input class="mud-set-num" type="number" name="rate_limit_user_per_min" min="1" max="600" value="{{ old('rate_limit_user_per_min', $s['rate_limit_user_per_min']) }}" {{ $muDis }} aria-label="Attempts per user per minute"></li>
                    <li><span class="mud-row__main"><strong>Attempts per computer per minute</strong></span><input class="mud-set-num" type="number" name="rate_limit_device_per_min" min="1" max="6000" value="{{ old('rate_limit_device_per_min', $s['rate_limit_device_per_min']) }}" {{ $muDis }} aria-label="Attempts per computer per minute"></li>
                    <li><span class="mud-row__main"><strong>Service timeout (ms)</strong></span><input class="mud-set-num" type="number" name="bridge_timeout_ms" min="500" max="30000" value="{{ old('bridge_timeout_ms', $s['bridge_timeout_ms']) }}" {{ $muDis }} aria-label="Service timeout (ms)"></li>
                </ul>

                <p class="mud-group-label">If the service is unreachable</p>
                <ul class="mud-group mud-set-pick" data-availability-group>
                    @foreach (['deny' => ['Deny (strict online, recommended)', 'Nobody signs in with this tile and the tile says the service is unavailable.'], 'offline_grace' => ['Offline grace (controlled offline)', 'Only people DMS verified on this computer recently can still sign in.'], 'native' => ['Native sign-in (insecure, legacy)', 'Legacy, insecure.']] as $val => [$lab, $desc])
                        <li>
                            <label class="mud-set-opt">
                                <input type="radio" name="on_bridge_unavailable" value="{{ $val }}" data-availability @checked($muAvail === $val) {{ $muDis }}>
                                <span class="mud-row__main"><strong>{{ $lab }}</strong><small>{{ $desc }}</small></span>
                                <x-icon name="check" :size="20" />
                            </label>
                        </li>
                    @endforeach
                    <li><span class="mud-row__main"><strong>Offline grace (hours)</strong><small>Only for Offline grace: how long after a successful DMS sign-in on this computer the same person may sign in without DMS. 1 to 720, default 24.</small></span><input class="mud-set-num" type="number" name="offline_grace_hours" min="1" max="720" value="{{ old('offline_grace_hours', $s['offline_grace_hours']) }}" {{ $muDis }} aria-label="Offline grace (hours)"></li>
                    <li class="mud-set-danger">
                        <span class="mud-row__main"><strong>Insecure: I understand the native fallback.</strong><small>Required to choose Native sign-in. When DMS cannot be reached, Windows then signs people in without any OpenLDAP check, using the older password copy in the domain or cached credentials. A person whose OpenLDAP password was changed or who was disabled can still sign in.</small></span>
                        <label class="mud-switch"><input type="checkbox" name="confirm_insecure_native" value="1" @checked(old('confirm_insecure_native')) {{ $muDis }} aria-label="Insecure: I understand the native fallback."><i></i></label>
                    </li>
                </ul>
                @error('confirm_insecure_native')<p class="mud-err">{{ $message }}</p>@enderror
                @if (($s['on_bridge_unavailable'] ?? '') === 'native')
                    <p class="mud-set-warn">This installation currently uses the insecure native fallback. Choose Deny or Offline grace and send the settings to the computers again.</p>
                @endif
                <p class="mud-hint mud-set-note">Local accounts (.\name or COMPUTERNAME\name, for example the DMS-managed administrator) always sign in through Windows itself, in every mode. Windows can still accept cached domain logons through its own sign-in option unless "Organization sign-in only" hides it; the "Interactive logon: Number of previous logons to cache" Group Policy (CachedLogonsCount) controls that. Send the settings to the computers (Configure) after changing this.</p>

                <p class="mud-group-label">Sign-in screen and records</p>
                <ul class="mud-group">
                    <li class="mud-set-stack"><label class="mud-field"><span>Tile label</span><input name="tile_label" required maxlength="60" value="{{ old('tile_label', $s['tile_label']) }}" {{ $muDis }}></label></li>
                    <li class="mud-set-stack"><label class="mud-field"><span>Help text under the tile (optional)</span><input name="tile_help" maxlength="300" value="{{ old('tile_help', $s['tile_help']) }}" {{ $muDis }}></label></li>
                    <li><span class="mud-row__main"><strong>Keep sign-in records for (days)</strong><small>Records contain user names, so they are deleted after this time.</small></span><input class="mud-set-num" type="number" name="event_retention_days" min="1" max="3650" value="{{ old('event_retention_days', $s['event_retention_days']) }}" {{ $muDis }} aria-label="Keep sign-in records for (days)"></li>
                    <li>
                        <span class="mud-row__main"><strong>Organization sign-in only</strong><small>Hide every other Windows sign-in option (password, PIN) on managed computers, so people can only sign in with the Organization sign-in tile. Local accounts can still sign in by typing .\name. Safe Mode and Remote Desktop are not affected. Send the settings to the computers again (Configure) after changing this.</small></span>
                        <label class="mud-switch"><input type="checkbox" name="university_only" value="1" @checked(old('university_only', $s['university_only'])) {{ $muDis }} aria-label="Organization sign-in only"><i></i></label>
                    </li>
                </ul>
            </div>
        </div>

        @if ($canManage)
            <div class="mud-set-dock mu-lg"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="check" :size="16" /> <span>Save settings</span></button></div>
        @endif
    </form>
</section>

<style>
    html[data-ui="modern"] .mud-set .mud-group-label { margin: 22px 0 8px 6px; }
    html[data-ui="modern"] .mud-set .mud-set-note { margin: 10px 6px 0; }
    html[data-ui="modern"] .mud-set .mud-set-warn { margin: 10px 6px 0; }
    html[data-ui="modern"] .mud-set .mud-err { margin: 8px 6px 0; }
    html[data-ui="modern"] .mud-set-state { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mud-set-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 28px; align-items: start; }
    html[data-ui="modern"] .mud-set .mud-group { background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-edge), var(--lg-shadow); border-color: var(--lg-border); }
    html[data-ui="modern"] .mud-set .mud-group-label:first-child { margin-top: 0; }
    html[data-ui="modern"] .mud-set-num { flex: none; width: 108px; min-height: 38px; padding: 6px 12px; border-radius: 12px; text-align: right; font: 600 15px var(--lg-font); font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mud-set-stack { flex-direction: column; align-items: stretch !important; gap: 6px !important; }
    html[data-ui="modern"] .mud-set-mono { font-family: ui-monospace, Consolas, monospace !important; font-size: 13px !important; }
    html[data-ui="modern"] .mud-set-note { margin: 10px 6px 0; }
    html[data-ui="modern"] .mud-set .mud-actions { margin: 12px 0 0 4px; }
    html[data-ui="modern"] .mud-set-opt { display: flex; align-items: center; gap: 12px; width: 100%; cursor: pointer; position: relative; }
    html[data-ui="modern"] .mud-set-opt input { position: absolute !important; opacity: 0; inset: 0; width: 100% !important; height: 100% !important; min-height: 0 !important; margin: 0; padding: 0 !important; cursor: pointer; }
    html[data-ui="modern"] .mud-set-opt .ds-icon, html[data-ui="modern"] .mud-set-opt svg:last-child { opacity: 0; transform: scale(.5); transition: opacity .2s, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mud-set-opt:has(input:checked) .ds-icon, html[data-ui="modern"] .mud-set-opt:has(input:checked) svg:last-child { opacity: 1; transform: none; }
    html[data-ui="modern"] .mud-set-opt:has(input:focus-visible) { outline: 2px solid #f5f5f7; outline-offset: 4px; border-radius: 8px; }
    html[data-ui="modern"] .mud-set-pick > li:has(.mud-set-opt) { padding: 0; }
    html[data-ui="modern"] .mud-set-pick .mud-set-opt { padding: 12px 16px; }
    html[data-ui="modern"] .mud-set-danger { border-left: 3px solid var(--lg-warn); }
    html[data-ui="modern"] .mud-set-warn { margin: 10px 6px 0; padding: 10px 14px; border-radius: 14px; background: rgba(251, 191, 36, .14); border: 1px solid rgba(251, 191, 36, .45); font-size: 13.5px; }
    html[data-ui="modern"] .mud-set-dock { position: sticky; bottom: 14px; background: rgba(20, 20, 26, .9) !important; z-index: 5; display: flex; justify-content: center; width: fit-content; margin: 22px auto 0; padding: 8px; border-radius: 999px; }
    @media (max-width: 980px) { html[data-ui="modern"] .mud-set-grid { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 760px) { html[data-ui="modern"] .mud-set-num { width: 92px; } }
</style>

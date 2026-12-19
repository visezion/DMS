{{--
    Modern view, Windows sign-in > Service: a mission-control object view. A status console (service lamp, version, last seen, token age,
    live health of the directory servers and domain controllers) beside an action dock of panels: join a computer, keys and token,
    package, send to computers. Every form, route, field name, confirmation and warning of the classic page is kept; the token is never
    shown. Reads the page's own data. Shown only in the modern view (.mu-only).
--}}
@php
    $muLamp = $enabled ? 'success' : 'warning'; // a stale check-in is shown on the Last seen line, not on the state lamp
@endphp

<section class="mu-only mud mud-svc" data-mu-desk="logon-service" aria-label="Windows sign-in service">
    <header class="mud-head">
        <div>
            <p class="mud-eyebrow">Windows sign-in</p>
            <h1 class="mud-title">Windows sign-in service</h1>
            <p class="mud-sub">The built-in service and its health</p>
        </div>
        @if ($canManage)
            <nav class="mud-seg" aria-label="Service sections">
                <a href="#mu-svc-join" class="is-on">Join a computer to the domain</a>
                <a href="#mu-svc-keys">Sealed secret delivery</a>
                <a href="#mu-svc-package">Package for computers</a>
                <a href="#mu-svc-send">Send to computers</a>
            </nav>
        @endif
    </header>

    @if ($svc?->allow_legacy_unsealed)
        <div class="mud-svc-legacy mu-lg mud-glass" role="alert" data-legacy-warning>
            <x-icon name="shield-alert" :size="22" />
            <p><strong>Legacy unsealed delivery is on.</strong> A sign-in service that has not registered a key still receives the directory account passwords in clear text over this server's loopback address. Update the service, wait until it shows a registered key below, then switch this off.@if ($svc->legacy_last_served_at) <span>The unsealed form was last served</span> <span>{{ $svc->legacy_last_served_at->diffForHumans() }}</span>.@endif</p>
        </div>
    @endif

    <div class="mud-svc-layout">
        {{-- Status console --}}
        <aside class="mud-svc-console">
            <div class="mu-lg mud-glass mud-glass--xl mud-rise" style="--i:0">
                <div class="mud-svc-lamp" data-tone="{{ $muLamp }}"><i aria-hidden="true"></i><strong>{{ $enabled ? 'Enabled' : 'Disabled' }}</strong><small>Service</small></div>
                <dl class="mud-svc-facts">
                    <div><dt>Version</dt><dd translate="no">{{ $svc?->version ?: '-' }}</dd></div>
                    <div><dt>Last seen</dt><dd data-tone="{{ $enabled && $stale ? 'warning' : '' }}">{{ $svc?->last_seen_at ? $svc->last_seen_at->diffForHumans() : 'never' }}</dd></div>
                    <div><dt>Token written</dt><dd>{{ $svc?->token_rotated_at ? $svc->token_rotated_at->diffForHumans() : '-' }}</dd></div>
                </dl>
            </div>

            <div class="mu-lg mud-glass mud-rise" style="--i:1">
                <h2 class="mud-svc-h"><x-icon name="activity" :size="17" /> <span>Directory health</span></h2>
                <p class="mud-hint">Reported by the service every minute. Passwords are never part of it.</p>
                @if ($health)
                    <p class="mud-group-label">OpenLDAP</p>
                    <ul class="mud-group">
                        @forelse ($health['ldap'] ?? [] as $h)
                            <li data-health-ldap><span class="mud-row__main"><strong translate="no">{{ $h['host'] }}</strong>@if (isset($h['ms']))<small translate="no">{{ $h['ms'] }} ms</small>@endif</span><span class="mud-chip" data-tone="{{ ! empty($h['ok']) ? 'success' : 'danger' }}">{{ ! empty($h['ok']) ? 'Reachable' : 'Failed' }}</span></li>
                        @empty<li><span class="mud-hint">No report yet.</span></li>@endforelse
                    </ul>
                    <p class="mud-group-label">Samba AD domain controllers</p>
                    <ul class="mud-group">
                        @forelse ($health['dcs'] ?? [] as $h)
                            <li data-health-dc><span class="mud-row__main"><strong translate="no">{{ $h['host'] }}</strong>@if (isset($h['ms']))<small translate="no">{{ $h['ms'] }} ms</small>@endif</span>
                                @if (array_key_exists('replication_ok', $h) && $h['replication_ok'] === false)<span class="mud-chip" data-tone="warning">Replication problem</span>@endif
                                <span class="mud-chip" data-tone="{{ ! empty($h['ok']) ? 'success' : 'danger' }}">{{ ! empty($h['ok']) ? 'Reachable' : 'Failed' }}</span></li>
                        @empty<li><span class="mud-hint">No report yet.</span></li>@endforelse
                    </ul>
                    <p class="mud-hint" style="margin-top:10px">Report from {{ $svc->health_at?->diffForHumans() }}.</p>
                @else
                    <div class="mud-empty"><x-icon name="server" :size="30" /><h3>No health report yet</h3><p>The service reports here once it is running and the settings are saved.</p></div>
                @endif
            </div>
        </aside>

        {{-- Action dock --}}
        <div class="mud-svc-dock">
            <section id="mu-svc-join" class="mu-lg mud-glass mud-glass--xl mud-rise" style="--i:2" data-domain-join-card-mu>
                <h2 class="mud-svc-h"><x-icon name="monitor" :size="18" /> <span>Join a computer to the domain</span></h2>
                <p class="mud-hint">The Organization sign-in tile only works on computers joined to the domain. Join an enrolled computer from here, or run the command on the computer.</p>
                @if ($canManage)
                    <div class="mud-svc-block" data-remote-join>
                        <h3>From DMS, without going to the computer</h3>
                        @if ($joinUnavailable !== null)
                            <p data-remote-join-unavailable><span>Not available:</span> <span>{{ $joinUnavailable }}</span></p>
                        @elseif ($joinDevices === [])
                            <p>Every enrolled computer is already joined to the domain.</p>
                        @else
                            <p class="mud-hint">The domain controller prepares the join for the computer's name and DMS sends it encrypted to that computer only. The agent joins and restarts the computer about a minute later. No domain password reaches the computer. After the restart the computer must find the domain through its DNS servers.</p>
                            <form method="POST" action="{{ route('admin.identity.logon.service.join') }}" class="mud-form" data-remote-join-form
                                onsubmit="return confirm('Join this computer to the domain? It restarts about a minute after it receives the job.');">
                                @csrf
                                <label class="mud-field"><span>Computer</span>
                                    <select id="mu-join-device" name="device_id" required>
                                        <option value="">Choose a computer</option>
                                        @foreach ($joinDevices as $joinDevice)
                                            <option value="{{ $joinDevice['id'] }}" translate="no" @disabled($joinDevice['refusal'] !== null) @selected(old('device_id') === $joinDevice['id'])>{{ $joinDevice['hostname'] }}</option>
                                        @endforeach
                                    </select></label>
                                <label class="mud-field"><span>OU for a new computer account</span>
                                    <select id="mu-join-ou" name="ou">
                                        <option value="">Default (Computers container)</option>
                                        @foreach ($joinOus as $joinOu)
                                            <option value="{{ $joinOu['dn'] }}" translate="no" @selected(old('ou') === $joinOu['dn'])>{{ str_repeat('- ', max(0, $joinOu['depth'] - 1)) }}{{ $joinOu['name'] }}</option>
                                        @endforeach
                                    </select></label>
                                <div class="mud-wide"><button type="submit" class="mud-btn mud-btn--primary"><x-icon name="building-2" :size="16" /> <span>Join to the domain</span></button></div>
                            </form>
                            <p class="mud-hint">A computer that already has an account in the domain keeps it, in its OU. A computer protected by DMS Freeze must be thawed first.</p>
                            @php($muBlocked = collect($joinDevices)->whereNotNull('refusal')->values())
                            @if ($muBlocked->isNotEmpty())
                                <details class="mud-hint" data-remote-join-blocked>
                                    <summary>Computers that cannot be joined from DMS now ({{ $muBlocked->count() }})</summary>
                                    <ul class="mud-svc-list">
                                        @foreach ($muBlocked as $blocked)
                                            <li><strong translate="no">{{ $blocked['hostname'] }}</strong>: <span>{{ $blocked['refusal'] }}</span></li>
                                        @endforeach
                                    </ul>
                                </details>
                            @endif
                        @endif
                    </div>
                @endif
                <div class="mud-svc-block" data-manual-join>
                    <h3>On the computer</h3>
                    @if ($domainJoin)
                        @include('admin.identity.logon.partials.domain-join', ['domainJoin' => $domainJoin, 'joinId' => 'domain-join-command-mu'])
                    @else
                        <p>Choose the Samba AD connection (with its realm) in the Windows sign-in settings, and the command appears here.</p>
                    @endif
                </div>
            </section>

            @if ($canManage)
                <section id="mu-svc-keys" class="mu-lg mud-glass mud-glass--xl mud-rise" style="--i:3" data-sealed-card-mu>
                    <h2 class="mud-svc-h"><x-icon name="shield-check" :size="18" /> <span>Sealed secret delivery</span></h2>
                    <p class="mud-hint">The directory account passwords reach the service encrypted to a key that only the service holds.</p>
                    @if ($svc?->key_id)
                        <p class="mud-svc-fp">Registered key fingerprint (SHA-256): <code data-key-fingerprint-mu translate="no">{{ $keyFingerprint }}</code>
                            <span class="mud-chip" data-tone="{{ $svc->key_confirmed_at ? 'success' : 'warning' }}">{{ $svc->key_confirmed_at ? 'Fingerprint confirmed' : 'Not confirmed yet' }}</span></p>
                        <p class="mud-hint"><span>Registered</span> <span>{{ $svc->key_registered_at?->diffForHumans() }}</span>. @if ($svc->sealed_last_served_at)<span>Sealed settings last delivered</span> <span>{{ $svc->sealed_last_served_at->diffForHumans() }}</span>. @endif @if ($svc->key_rotation_until?->isFuture())<span>A key rotation is waiting for the service until</span> <span>{{ $svc->key_rotation_until->format('H:i') }}</span>.@endif</p>
                        <p class="mud-hint">Compare the fingerprint with the one in the service log on the server (line "Sealed delivery key"), then confirm it.</p>
                    @else
                        <p>The service has not registered a key yet. It does this by itself the first time it starts with this version.</p>
                    @endif

                    <div class="mud-actions mud-svc-acts">
                        @if ($svc?->key_id && ! $svc->key_confirmed_at)
                            <form method="POST" action="{{ route('admin.identity.logon.service.key.confirm') }}">@csrf<button type="submit" class="mud-btn mud-btn--primary mud-btn--sm">Confirm fingerprint</button></form>
                        @endif
                        <form method="POST" action="{{ route('admin.identity.logon.service.rotate') }}">@csrf<input type="hidden" name="what" value="key"><button type="submit" class="mud-btn mud-btn--sm" @disabled(! $enabled)>Rotate the key</button></form>
                        <form method="POST" action="{{ route('admin.identity.logon.service.rotate') }}">@csrf<input type="hidden" name="what" value="both"><button type="submit" class="mud-btn mud-btn--sm" @disabled(! $enabled)>Rotate token and key</button></form>
                        <form method="POST" action="{{ route('admin.identity.logon.service.revoke') }}" onsubmit="return confirm('Stop delivering settings to the sign-in service now?')">@csrf<button type="submit" class="mud-btn mud-btn--sm mud-btn--danger" @disabled(! $svc)>Revoke delivery</button></form>
                    </div>

                    <ul class="mud-group mud-svc-rows">
                        <li>
                            <span class="mud-row__main"><strong>Service token</strong><small>The service on this server reads its local token from a file. The token is never shown.</small><small>Token file: <code translate="no">{{ basename((string) $tokenFile) }}</code></small><small>The running service picks up the new token by itself. The old token keeps working for <span>{{ $grace }}</span> minutes so nothing is interrupted.</small></span>
                            <form method="POST" action="{{ route('admin.identity.logon.service.rotate') }}">@csrf<input type="hidden" name="what" value="token"><button type="submit" class="mud-btn mud-btn--sm" @disabled(! $enabled)>Create a new token</button></form>
                        </li>
                        @if ($svc)
                            <li>
                                <span class="mud-row__main"><strong>Allow legacy unsealed delivery: {{ $svc->allow_legacy_unsealed ? 'On' : 'Off' }}</strong><small>On lets an old service that cannot register a key keep working; it then receives the passwords unsealed. New installs start with it off.</small></span>
                                <form method="POST" action="{{ route('admin.identity.logon.service.legacy') }}" data-legacy-form-mu>@csrf
                                    <input type="hidden" name="allow" value="{{ $svc->allow_legacy_unsealed ? 0 : 1 }}">
                                    <button type="submit" class="mud-btn mud-btn--sm">{{ $svc->allow_legacy_unsealed ? 'Switch off' : 'Switch on' }}</button>
                                </form>
                            </li>
                        @endif
                    </ul>
                </section>

                <section id="mu-svc-package" class="mu-lg mud-glass mud-glass--xl mud-rise" style="--i:4">
                    <h2 class="mud-svc-h"><x-icon name="upload" :size="18" /> <span>Package for computers</span></h2>
                    <p class="mud-hint">The Windows files (sign-in tile and service) that the agent installs. The fingerprint is computed here.</p>
                    @if ($package)<p class="mud-svc-pack" data-active-package-mu>Active: version <strong>{{ $package->version }}</strong>, {{ number_format($package->size_bytes / 1048576, 1) }} MB, SHA-256 <code translate="no">{{ $package->sha256 }}</code></p>@else<div class="mud-empty"><x-icon name="upload" :size="28" /><h3>No package uploaded yet.</h3></div>@endif
                    <form method="POST" action="{{ route('admin.identity.logon.service.packages.store') }}" enctype="multipart/form-data" class="mud-form">@csrf
                        <label class="mud-field"><span>Package file (.zip or .msi)</span><input type="file" name="package" required></label>
                        <label class="mud-field"><span>Version</span><input name="version" required maxlength="64" placeholder="1.0.0"></label>
                        <label class="mud-field"><span>Signature (optional)</span><input name="signature" maxlength="4000"></label>
                        <div class="mud-wide"><button type="submit" class="mud-btn mud-btn--primary">Store package</button></div>
                    </form>
                </section>

                <section id="mu-svc-send" class="mu-lg mud-glass mud-glass--xl mud-rise" style="--i:5">
                    <h2 class="mud-svc-h"><x-icon name="play" :size="18" /> <span>Send to computers</span></h2>
                    <p class="mud-hint">Install, configure, remove or check the sign-in tile on chosen computers. Test on a lab computer first.</p>
                    <form method="POST" action="{{ route('admin.identity.logon.service.deploy') }}" class="mud-form">@csrf
                        <label class="mud-field"><span>Action</span>
                            <select name="action">
                                <option value="configure">Configure (send settings)</option>
                                <option value="install">Install the package</option>
                                <option value="status">Report status now</option>
                                <option value="uninstall">Remove</option>
                            </select></label>
                        <label class="mud-field"><span>Address of this DMS server that computers use</span><input name="public_base_url" value="{{ $publicBase }}"><small class="mud-hint">Used for the service address and the package link.</small></label>
                        <label class="mud-field"><span>Computers</span><select name="device_ids[]" multiple size="8" required>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->hostname }}</option>@endforeach</select></label>
                        <label class="mud-field"><span>Reason (for Remove)</span><input name="reason" maxlength="200"></label>
                        <div class="mud-wide"><button type="submit" class="mud-btn mud-btn--primary">Queue</button></div>
                    </form>
                </section>
            @endif
        </div>
    </div>
</section>

<style>
    html[data-ui="modern"] .mud-svc .mud-group-label { margin: 16px 0 8px 6px; }
    html[data-ui="modern"] .mud-svc-layout { display: grid; grid-template-columns: minmax(280px, 380px) minmax(0, 1fr); gap: 18px; align-items: start; }
    html[data-ui="modern"] .mud-svc-console { display: grid; gap: 16px; position: sticky; top: 12px; }
    html[data-ui="modern"] .mud-svc-dock { display: grid; gap: 16px; min-width: 0; }
    html[data-ui="modern"] .mud-svc-dock > section { scroll-margin-top: 16px; }
    html[data-ui="modern"] .mud-svc-h { display: flex; align-items: center; gap: 10px; margin-bottom: 6px !important; font-size: 17px; font-weight: 650; }
    html[data-ui="modern"] .mud-svc-lamp { display: grid; grid-template-columns: 22px 1fr; column-gap: 12px; align-items: center; }
    html[data-ui="modern"] .mud-svc-lamp i { grid-row: 1 / 3; width: 18px; height: 18px; border-radius: 50%; background: #a1a1aa; }
    html[data-ui="modern"] .mud-svc-lamp[data-tone="success"] i { background: var(--lg-ok); animation: mud-pulse 2.2s ease-in-out infinite; box-shadow: 0 0 0 5px rgba(52, 211, 153, .18); }
    html[data-ui="modern"] .mud-svc-lamp[data-tone="warning"] i { background: var(--lg-warn); box-shadow: 0 0 0 5px rgba(251, 191, 36, .16); }
    html[data-ui="modern"] .mud-svc-lamp strong { font: 750 26px/1.1 var(--lg-font); letter-spacing: -.03em; }
    html[data-ui="modern"] .mud-svc-lamp small { font-size: 12.5px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mud-svc-facts { margin: 16px 0 0; display: grid; gap: 0; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mud-svc-facts > div { display: flex; justify-content: space-between; gap: 12px; padding: 10px 0; border-bottom: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mud-svc-facts > div:last-child { border-bottom: 0; padding-bottom: 0; }
    html[data-ui="modern"] .mud-svc-facts dt { color: var(--lg-text-3); font-size: 13px; }
    html[data-ui="modern"] .mud-svc-facts dd { margin: 0; font-weight: 600; font-size: 14px; text-align: right; }
    html[data-ui="modern"] .mud-svc-facts dd[data-tone="warning"] { color: var(--lg-warn); }
    html[data-ui="modern"] .mud-svc-block { margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--lg-sep); display: grid; gap: 10px; }
    html[data-ui="modern"] .mud-svc-block h3 { font-size: 15px; font-weight: 650; }
    html[data-ui="modern"] .mud-svc-block [data-domain-join] { display: grid; gap: 10px; }
    html[data-ui="modern"] .mud-svc-block [data-domain-join] ol { padding-left: 20px; margin: 0; display: grid; gap: 6px; font-size: 14px; }
    html[data-ui="modern"] .mud-svc-block [data-domain-join] textarea { width: 100%; padding: 10px 12px; border-radius: 14px; font: 12.5px ui-monospace, Consolas, monospace; }
    html[data-ui="modern"] .mud-svc-block [data-domain-join] p, html[data-ui="modern"] .mud-svc-block [data-domain-join] .text-xs { font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mud-svc-list { margin: 6px 0 0; padding-left: 18px; display: grid; gap: 4px; }
    html[data-ui="modern"] .mud-svc-acts { margin: 14px 0; }
    html[data-ui="modern"] .mud-svc-acts form { margin: 0; }
    html[data-ui="modern"] .mud-svc-fp { margin: 12px 0 6px; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 14px; }
    html[data-ui="modern"] .mud-svc-fp code, html[data-ui="modern"] .mud-svc-pack code { overflow-wrap: anywhere; font: 12.5px ui-monospace, Consolas, monospace; padding: 3px 8px; border-radius: 8px; background: rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mud-svc-pack { margin: 12px 0; font-size: 14px; line-height: 1.6; }
    html[data-ui="modern"] .mud-svc-rows { margin-top: 6px; }
    html[data-ui="modern"] .mud-svc-rows form { margin: 0; flex: none; }
    html[data-ui="modern"] .mud-svc-dock .mud-form { margin-top: 14px; }
    html[data-ui="modern"] .mud-svc-legacy { display: flex; gap: 14px; align-items: flex-start; margin-bottom: 16px; border-color: rgba(251, 191, 36, .55); border-radius: var(--lg-r-md); }
    html[data-ui="modern"] .mud-svc-legacy .ds-icon, html[data-ui="modern"] .mud-svc-legacy svg { flex: none; color: var(--lg-warn); }
    html[data-ui="modern"] .mud-svc .mud-seg > a { white-space: nowrap; }
    @media (max-width: 1100px) {
        html[data-ui="modern"] .mud-svc-layout { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mud-svc-console { position: static; }
    }
    @media (max-width: 760px) { html[data-ui="modern"] .mud-svc .mud-head .mud-seg { width: 100%; overflow-x: auto; flex-wrap: nowrap; } }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mud-svc-lamp i { animation: none !important; } }
</style>

{{--
    Modern view, Devices > Branch relays: "The branch map". The server sits on top; every relay hangs from it on a line that flows while the relay
    sends its heartbeat, goes dashed when the heartbeat stops and breaks when it is revoked. Each relay is a glass card with its status, queue,
    cache and link as an inset list, its actions as capsules and its details as a sheet; registering a relay is a guided inset-grouped sheet.
    Included by admin/relays/index.blade.php, so it reads that view's $relays, $can, $openTokens, $staleQueueSeconds, $relayList, $relayOnline,
    $relayPending, $relayQueue, $relayRefused, $fmtBytes, $fmtUptime and $o (all computed there, tenant-scoped by the controller); it reads nothing
    else. Same routes, field names, confirmations and permission checks as the classic page, which stays underneath (data-relays-classic) and is
    hidden in the modern view. Shown only in the modern view (.mu-only).
--}}
@php
    $muRegisterOpen = old('_form') === 'new' && $errors->any();
@endphp
<section class="mu-only mu-rl" data-mu-relays aria-label="{{ \App\Support\Admin\UiText::t('Branch relays') }}">
    <header class="mu-rl-head">
        <div class="mu-rl-head__title">
            <h2>Branch relays</h2>
            <p>A relay on a branch network keeps devices working while the link to the server is down, queues their results and serves cached downloads.</p>
        </div>
        @if ($can['manage'])
            <a class="mu-rl-cta" href="#mu-rl-register" data-mu-rl-open-register><x-icon name="plus" :size="16" /> <span>Register a relay</span></a>
        @endif
        @if ($relayList->isNotEmpty())
            <ul class="mu-rl-chips" data-mu-relays-summary>
                <li><x-icon name="router" :size="15" /> <strong translate="no">{{ $relayList->count() }}</strong> <span>Relays</span></li>
                <li data-on="{{ $relayOnline > 0 ? 1 : 0 }}"><i class="mu-rl-dot" aria-hidden="true"></i> <strong translate="no">{{ $relayOnline }}</strong> <span>Online now</span></li>
                <li><x-icon name="clock" :size="15" /> <strong translate="no">{{ $relayPending }}</strong> <span>Waiting to enroll</span></li>
                <li><x-icon name="list-checks" :size="15" /> <strong translate="no">{{ $relayQueue }}</strong> <span>Queue waiting</span></li>
                <li data-bad="{{ $relayRefused > 0 ? 1 : 0 }}"><x-icon name="circle-x" :size="15" /> <strong translate="no">{{ $relayRefused }}</strong> <span>Refused by server</span></li>
            </ul>
        @endif
    </header>

    <div class="mu-rl-map">
        <div class="mu-rl-hub" aria-hidden="true"><x-icon name="server" :size="22" /> <span>{{ strtoupper((string) (\App\Support\Branding::get()['name'] ?? 'DMS')) }}</span></div>

        @if ($relayList->isEmpty())
            <div class="mu-rl-node mu-rl-node--ghost" data-mu-relays-empty style="--i: 0">
                <span class="mu-rl-node__icon"><x-icon name="router" :size="26" /></span>
                <h3>No relays registered yet.</h3>
                <p>A relay keeps a branch office working when the link to the server is down. Register one below to get its one-time token.</p>
            </div>
        @else
            <div class="mu-rl-nodes">
                @foreach ($relays as $relay)
                    @php
                        $muOnline = $relay->isOnline();
                        $muOldest = $relay->oldest_pending_received_at;
                        $muStale = $muOldest !== null && $muOldest > 0 && (now()->timestamp - $muOldest) > $staleQueueSeconds && (int) $relay->queue_pending > 0;
                        $muTone = match ($relay->status) { 'active' => $muOnline ? 'ok' : 'warn', 'pending' => 'idle', 'disabled' => 'warn', default => 'bad' };
                        $muLabel = match ($relay->status) { 'active' => $muOnline ? 'Online' : 'No heartbeat', 'pending' => 'Waiting for enrollment', 'disabled' => 'Disabled', default => 'Revoked' };
                        $muEditFailed = (string) old('edited_relay') === (string) $relay->id && $errors->any();
                    @endphp
                    <article class="mu-rl-node" data-mu-relay="{{ $relay->relay_id }}" data-tone="{{ $muTone }}" data-state="{{ $relay->status }}" style="--i: {{ $loop->index }}">
                        <div class="mu-rl-node__top">
                            <span class="mu-rl-node__icon"><x-icon name="router" :size="22" /></span>
                            <div class="mu-rl-node__who">
                                <h3 translate="no">{{ $relay->name }}</h3>
                                <p class="mu-rl-id" translate="no">{{ $relay->relay_id }}</p>
                            </div>
                            <span class="mu-rl-badge" data-tone="{{ $muTone }}"><i aria-hidden="true"></i> <span>{{ $muLabel }}</span></span>
                        </div>
                        <p class="mu-rl-meta">@if ($relay->site)<span>Site:</span> <span translate="no">{{ $relay->site }}</span> &middot; @endif<span translate="no">{{ $relay->url }}</span>@if ($relay->version) &middot; <span>Version</span> <span translate="no">{{ $relay->version }}</span>@endif</p>

                        @if ($relay->status === 'active' || $relay->status === 'disabled')
                            <dl class="mu-rl-list">
                                <div><dt>Last seen</dt><dd @if ($relay->last_seen_at) title="{{ \App\Support\Protection\ProtectionFormat::dateTime($relay->last_seen_at) }}" @endif>{{ $relay->last_seen_at ? $relay->last_seen_at->diffForHumans() : 'never' }}</dd></div>
                                <div><dt>Queue waiting</dt><dd>{{ $relay->queue_pending ?? '-' }}@if ($relay->queue_pending_bytes) <small>({{ $fmtBytes($relay->queue_pending_bytes) }})</small>@endif</dd></div>
                                <div><dt>Refused by server</dt><dd @if ((int) $relay->queue_rejected > 0) class="is-bad" @endif>{{ $relay->queue_rejected ?? '-' }}</dd></div>
                                <div><dt>Download cache</dt><dd>{{ $fmtBytes($relay->cache_bytes) }}@if ($relay->cache_max_bytes) <small translate="no">/ {{ $fmtBytes($relay->cache_max_bytes) }}</small>@endif</dd></div>
                                <div><dt>Uptime</dt><dd>{{ $fmtUptime($relay->uptime_seconds) }}</dd></div>
                                <div><dt>Server link</dt><dd>{{ $relay->upstream_online === null ? '-' : ($relay->upstream_online ? 'up' : 'down') }}</dd></div>
                            </dl>
                            @if ((int) $relay->queue_rejected > 0)
                                <p class="mu-rl-alert" data-tone="bad"><x-icon name="circle-x" :size="16" /> <span>The server refused {{ $relay->queue_rejected }} queued item(s) from this relay. Check that the relay's clock is correct and see the audit log (relay.queue.rejected).</span></p>
                            @endif
                            @if ($muStale)
                                <p class="mu-rl-alert" data-tone="warn"><x-icon name="triangle-alert" :size="16" /> <span><span>The oldest waiting item is from</span> <span>{{ \Illuminate\Support\Carbon::createFromTimestamp($muOldest)->diffForHumans() }}</span>. <span>The relay is probably cut off from the server.</span></span></p>
                            @endif
                        @endif

                        @if ($relay->status === 'revoked')
                            <p class="mu-rl-revoked"><span>Revoked</span> <span translate="no">{{ \App\Support\Protection\ProtectionFormat::dateTime($relay->revoked_at) }}</span>@if ($relay->revoked_reason): <span translate="no">{{ $relay->revoked_reason }}</span>@endif</p>
                        @endif

                        @if ($can['manage'])
                            <div class="mu-rl-actions">
                                @if ($relay->status !== 'revoked')
                                    <form method="post" action="{{ route('admin.relays.token', ['relayId' => $relay->id]) }}">@csrf<button class="mu-rl-btn mu-rl-btn--main" type="submit"><x-icon name="key-round" :size="15" /> <span>{{ $relay->status === 'pending' ? 'New enrollment token' : 'Enrol again (new key)' }}</span></button></form>
                                    @if ($openTokens->has($relay->id))
                                        <form method="post" action="{{ route('admin.relays.token.revoke', ['relayId' => $relay->id]) }}">@csrf<button class="mu-rl-btn" type="submit"><span>Revoke open token</span></button></form>
                                    @endif
                                @endif
                                @if ($relay->status === 'active')
                                    <form method="post" action="{{ route('admin.relays.disable', ['relayId' => $relay->id]) }}">@csrf<button class="mu-rl-btn" type="submit"><x-icon name="power" :size="15" /> <span>Disable</span></button></form>
                                @elseif ($relay->status === 'disabled')
                                    <form method="post" action="{{ route('admin.relays.enable', ['relayId' => $relay->id]) }}">@csrf<button class="mu-rl-btn" type="submit"><x-icon name="power" :size="15" /> <span>Enable</span></button></form>
                                @endif
                                @if ($relay->status === 'revoked')
                                    <form method="post" action="{{ route('admin.relays.remove', ['relayId' => $relay->id]) }}" onsubmit="return confirm('Remove this revoked relay from the list? Its id can then be registered again.');">@csrf<button class="mu-rl-btn" type="submit"><x-icon name="trash-2" :size="15" /> <span>Remove</span></button></form>
                                @endif
                            </div>

                            @if ($relay->status !== 'revoked')
                                <details class="mu-rl-sheet mu-rl-sheet--edit" @if ($muEditFailed) open @endif>
                                    <summary><x-icon name="pencil" :size="15" /> <span>Edit relay details</span></summary>
                                    <form method="post" action="{{ route('admin.relays.update', ['relayId' => $relay->id]) }}" class="mu-rl-form">@csrf
                                        <input type="hidden" name="edited_relay" value="{{ $relay->id }}">
                                        <div class="mu-rl-group">
                                            <label><span>Name</span><input name="name" required maxlength="190" value="{{ $relay->name }}"></label>
                                            <label><span>Site</span><input name="site" maxlength="190" value="{{ $relay->site }}"></label>
                                            <label><span>Address devices use (https://...)</span><input name="url" maxlength="500" value="{{ $muEditFailed ? old('url') : $relay->url }}" @if ($muEditFailed && $errors->has('url')) aria-invalid="true" @endif>@if ($muEditFailed && $errors->has('url'))<em role="alert">{{ $errors->first('url') }}</em>@endif</label>
                                        </div>
                                        <div class="mu-rl-group">
                                            <label><span>Client certificate serial (mutual TLS, optional)</span><input name="client_cert_serial" maxlength="128" value="{{ $relay->client_cert_serial }}"></label>
                                            <label><span>Client certificate fingerprint SHA-256 (optional)</span><input name="client_cert_fingerprint" maxlength="128" value="{{ $relay->client_cert_fingerprint }}"></label>
                                            <label><span>Notes</span><textarea name="notes" maxlength="2000" rows="2">{{ $relay->notes }}</textarea></label>
                                        </div>
                                        <button class="mu-rl-btn mu-rl-btn--main" type="submit"><x-icon name="save" :size="15" /> <span>Save</span></button>
                                    </form>
                                </details>

                                <form method="post" action="{{ route('admin.relays.revoke', ['relayId' => $relay->id]) }}" class="mu-rl-revoke" onsubmit="return confirm('Revoke this relay for good? Its delayed deliveries stop being accepted and it cannot be enrolled again.');">@csrf
                                    <input name="reason" placeholder="Reason (optional)" maxlength="250" aria-label="{{ \App\Support\Admin\UiText::t('Reason (optional)') }}"><button class="mu-rl-btn mu-rl-btn--danger" type="submit"><x-icon name="ban" :size="15" /> <span>Revoke</span></button>
                                </form>
                            @endif
                        @endif
                    </article>
                @endforeach
            </div>
        @endif
    </div>

    @if ($can['manage'])
        <details class="mu-rl-sheet mu-rl-sheet--new" id="mu-rl-register" data-mu-new-relay @if ($muRegisterOpen || $relayList->isEmpty()) open @endif>
            <summary><x-icon name="plus" :size="18" /> <span>Register a relay</span></summary>
            <p class="mu-rl-sheet__hint">The relay id must be the one set in the relay's <code>Identity:RelayId</code>. A one-time token is created with the relay.</p>
            <form method="post" action="{{ route('admin.relays.store') }}" class="mu-rl-form">@csrf<input type="hidden" name="_form" value="new">
                <div class="mu-rl-group">
                    <label><span>Relay id</span><input name="relay_id" required maxlength="128" pattern="[A-Za-z0-9][A-Za-z0-9._\-]*" placeholder="branch-north" value="{{ $o('relay_id') }}" title="Letters, digits, dots, dashes and underscores. Start with a letter or digit."></label>
                    <label><span>Name</span><input name="name" required maxlength="190" value="{{ $o('name') }}"></label>
                    <label><span>Site (optional)</span><input name="site" maxlength="190" value="{{ $o('site') }}"></label>
                    <label><span>Address devices use (optional, https://...)</span><input name="url" maxlength="500" value="{{ $o('url') }}" @if (old('_form') === 'new' && $errors->has('url')) aria-invalid="true" @endif>@if (old('_form') === 'new' && $errors->has('url'))<em role="alert">{{ $errors->first('url') }}</em>@endif</label>
                </div>
                <div class="mu-rl-group">
                    <label><span>Client certificate serial (mutual TLS, optional)</span><input name="client_cert_serial" maxlength="128" value="{{ $o('client_cert_serial') }}"></label>
                    <label><span>Client certificate fingerprint SHA-256 (optional)</span><input name="client_cert_fingerprint" maxlength="128" value="{{ $o('client_cert_fingerprint') }}"></label>
                    <label><span>Notes (optional)</span><textarea name="notes" maxlength="2000" rows="2">{{ $o('notes') }}</textarea></label>
                </div>
                <button class="mu-rl-btn mu-rl-btn--main mu-rl-btn--big" type="submit"><x-icon name="plus" :size="16" /> <span>Register and create token</span></button>
            </form>
        </details>
    @endif
</section>

<style>
    html[data-ui="modern"] [data-relays-classic], html[data-ui="modern"] [data-relays-page] > [data-page-header] { display: none !important; }
    html[data-ui="modern"] .mu-only.mu-rl { display: grid !important; gap: 22px; margin-bottom: 16px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .mu-rl :is(h2, h3, p) { margin: 0; }
    html[data-ui="modern"] .mu-rl :focus-visible { outline: 2px solid #fff; outline-offset: 2px; }

    {{-- Head --}}
    html[data-ui="modern"] .mu-rl-head { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 14px 20px; align-items: end; animation: mu-rl-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-rl-head h2 { font-size: clamp(2rem, 3.2vw, 2.9rem); font-weight: 800; line-height: 1.05; letter-spacing: -.035em; color: #fff; }
    html[data-ui="modern"] .mu-rl-head__title p { margin-top: 8px; max-width: 64ch; font-size: 14.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-rl-chips { grid-column: 1 / -1; list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-rl-chips li { display: inline-flex; align-items: center; gap: 6px; padding: 6px 13px; border-radius: 99px; font-size: 13px; color: var(--lg-text-2); background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .28); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] .mu-rl-chips strong { color: #fff; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-rl-chips li[data-bad="1"] { color: var(--lg-bad); border-color: rgba(251, 113, 133, .5); }
    html[data-ui="modern"] .mu-rl-dot { width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-rl-chips li[data-on="1"] .mu-rl-dot { background: var(--lg-ok); box-shadow: 0 0 10px rgba(52, 211, 153, .8); animation: mu-rl-beat 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-rl-cta { display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px; border-radius: 99px; font-size: 14px; font-weight: 600; color: var(--lg-on-light) !important; text-decoration: none; background: var(--lg-control-on); box-shadow: 0 10px 26px rgba(0, 0, 0, .28); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-rl-cta:hover { transform: translateY(-2px) scale(1.03); background: #fff; }
    html[data-ui="modern"] .mu-rl-cta:active { transform: scale(.97); }

    {{-- The map: the server on top, a bus line, the relays hanging from it --}}
    html[data-ui="modern"] .mu-rl-map { position: relative; display: grid; justify-items: center; gap: 0; }
    html[data-ui="modern"] .mu-rl-hub { display: inline-flex; align-items: center; gap: 10px; padding: 12px 26px; border-radius: 99px; font-size: 15px; font-weight: 800; letter-spacing: .14em; color: var(--lg-on-light); background: var(--lg-control-on); box-shadow: 0 0 0 6px rgba(255, 255, 255, .12), 0 14px 34px rgba(0, 0, 0, .35); animation: mu-rl-pop .6s var(--lg-spring) backwards; z-index: 1; }
    html[data-ui="modern"] .mu-rl-nodes { position: relative; width: 100%; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 380px), 1fr)); gap: 18px; padding-top: 34px; align-items: start; }
    html[data-ui="modern"] .mu-rl-nodes::before { content: ""; position: absolute; top: 0; left: 50%; height: 34px; width: 2px; background: linear-gradient(rgba(255, 255, 255, .6), rgba(255, 255, 255, .25)); }
    html[data-ui="modern"] .mu-rl-node { position: relative; isolation: isolate; display: grid; gap: 14px; align-content: start; padding: 20px 22px; border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: mu-rl-rise .6s var(--lg-spring) backwards; animation-delay: calc(.12s + var(--i, 0) * 80ms); transition: transform .4s var(--lg-spring), box-shadow .3s; }
    html[data-ui="modern"] .mu-rl-node::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .mu-rl-node:hover { transform: translateY(-3px); }
    {{-- The link line from each card up to the bus: flowing when online, dashed when silent, broken when revoked --}}
    html[data-ui="modern"] .mu-rl-node:not(.mu-rl-node--ghost)::after { content: ""; position: absolute; left: 50%; top: -18px; height: 18px; width: 2px; background: rgba(255, 255, 255, .45); border-radius: 2px; }
    html[data-ui="modern"] .mu-rl-node[data-tone="ok"]::after { background: linear-gradient(to bottom, rgba(255, 255, 255, .15), var(--lg-ok), rgba(255, 255, 255, .15)); background-size: 100% 300%; animation: mu-rl-flow 1.8s linear infinite; }
    html[data-ui="modern"] .mu-rl-node[data-tone="warn"]::after, html[data-ui="modern"] .mu-rl-node[data-tone="idle"]::after { background: repeating-linear-gradient(to bottom, rgba(255, 255, 255, .5) 0 3px, transparent 3px 6px); }
    html[data-ui="modern"] .mu-rl-node[data-tone="warn"]::after { background: repeating-linear-gradient(to bottom, var(--lg-warn) 0 3px, transparent 3px 6px); }
    html[data-ui="modern"] .mu-rl-node[data-tone="bad"]::after { background: repeating-linear-gradient(to bottom, var(--lg-bad) 0 2px, transparent 2px 9px); }
    html[data-ui="modern"] .mu-rl-node[data-tone="bad"] { opacity: .85; }
    html[data-ui="modern"] .mu-rl-node--ghost { max-width: 560px; margin-top: 18px; justify-items: center; text-align: center; padding: 34px 26px; border-style: dashed; }
    html[data-ui="modern"] .mu-rl-node--ghost p { font-size: 14px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-rl-node--ghost h3 { font-size: 1.25rem; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-rl-node--ghost::before { background: var(--lg-sheen); }
    html[data-ui="modern"] .mu-rl-node__top { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
    html[data-ui="modern"] .mu-rl-node__icon { display: grid; place-items: center; width: 46px; height: 46px; border-radius: 15px; flex: none; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3); }
    html[data-ui="modern"] .mu-rl-node__who { min-width: 0; flex: 1 1 140px; }
    html[data-ui="modern"] .mu-rl-node__who h3 { font-size: 1.2rem; font-weight: 700; letter-spacing: -.02em; color: #fff; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-rl-id { font-family: var(--mu-mono, ui-monospace, monospace); font-size: 12px; color: var(--lg-text-3); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-rl-badge { display: inline-flex; align-items: center; gap: 7px; padding: 4px 12px; border-radius: 99px; font-size: 12.5px; font-weight: 600; background: rgba(255, 255, 255, .1); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .mu-rl-badge i { width: 8px; height: 8px; border-radius: 50%; background: rgba(255, 255, 255, .45); }
    html[data-ui="modern"] .mu-rl-badge[data-tone="ok"] i { background: var(--lg-ok); box-shadow: 0 0 9px rgba(52, 211, 153, .8); animation: mu-rl-beat 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-rl-badge[data-tone="warn"] i { background: var(--lg-warn); }
    html[data-ui="modern"] .mu-rl-badge[data-tone="bad"] i { background: var(--lg-bad); }
    html[data-ui="modern"] .mu-rl-meta { font-size: 13px; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-rl-list { margin: 0; display: grid; border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); background: rgba(255, 255, 255, .05); overflow: hidden; }
    html[data-ui="modern"] .mu-rl-list > div { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; padding: 9px 16px; font-size: 13.5px; }
    html[data-ui="modern"] .mu-rl-list > div + div { border-top: 1px solid var(--lg-sep); margin-left: 16px; padding-left: 0; }
    html[data-ui="modern"] .mu-rl-list dt { color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-rl-list dd { margin: 0; color: #fff; font-weight: 600; text-align: right; font-variant-numeric: tabular-nums; }
    html[data-ui="modern"] .mu-rl-list dd small { font-weight: 400; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-rl-list dd.is-bad { color: var(--lg-bad); }
    html[data-ui="modern"] .mu-rl-alert { display: flex; gap: 8px; align-items: flex-start; padding: 10px 14px; border-radius: var(--lg-r-sm); font-size: 13px; line-height: 1.45; border: 1px solid; }
    html[data-ui="modern"] .mu-rl-alert svg { flex: none; margin-top: 2px; }
    html[data-ui="modern"] .mu-rl-alert[data-tone="bad"] { color: #fecdd3; border-color: rgba(251, 113, 133, .5); background: rgba(251, 113, 133, .12); }
    html[data-ui="modern"] .mu-rl-alert[data-tone="warn"] { color: #fde68a; border-color: rgba(251, 191, 36, .5); background: rgba(251, 191, 36, .1); }
    html[data-ui="modern"] .mu-rl-revoked { font-size: 13px; color: var(--lg-text-2); }

    {{-- Actions and forms --}}
    html[data-ui="modern"] .mu-rl-actions { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mu-rl-actions form { display: contents; }
    html[data-ui="modern"] .mu-rl-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 8px 16px; border-radius: 99px; font: inherit; font-size: 13.5px; font-weight: 600; color: var(--lg-text); cursor: pointer; background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .28); transition: transform .35s var(--lg-spring), background .2s; }
    html[data-ui="modern"] .mu-rl-btn:hover { background: rgba(255, 255, 255, .26); transform: translateY(-1px); }
    html[data-ui="modern"] .mu-rl-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-rl-btn--main { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; }
    html[data-ui="modern"] .mu-rl-btn--main:hover { background: #fff; }
    html[data-ui="modern"] .mu-rl-btn--danger { color: var(--lg-bad); border-color: rgba(251, 113, 133, .45); }
    html[data-ui="modern"] .mu-rl-btn--big { padding: 12px 24px; font-size: 14.5px; justify-self: start; }
    html[data-ui="modern"] .mu-rl-revoke { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    html[data-ui="modern"] .mu-rl-revoke input { flex: 1 1 160px; min-width: 0; height: 38px; padding: 0 14px; border-radius: 99px; font: inherit; font-size: 13.5px; color: var(--lg-text); background: rgba(255, 255, 255, .08); border: 1px solid var(--lg-border); outline: 0; }
    html[data-ui="modern"] .mu-rl-sheet { border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); background: rgba(255, 255, 255, .05); }
    html[data-ui="modern"] .mu-rl-sheet > summary { list-style: none; display: flex; align-items: center; gap: 9px; padding: 11px 16px; cursor: pointer; font-size: 13.5px; font-weight: 600; border-radius: inherit; }
    html[data-ui="modern"] .mu-rl-sheet > summary::-webkit-details-marker { display: none; }
    html[data-ui="modern"] .mu-rl-sheet > summary::after { content: ""; margin-left: auto; width: 8px; height: 8px; border-right: 2px solid var(--lg-text-3); border-bottom: 2px solid var(--lg-text-3); transform: rotate(45deg); transition: transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mu-rl-sheet[open] > summary::after { transform: rotate(-135deg); }
    html[data-ui="modern"] .mu-rl-sheet > summary:hover { background: rgba(255, 255, 255, .06); }
    html[data-ui="modern"] .mu-rl-sheet[open] > :not(summary) { animation: mu-rl-rise .35s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-rl-sheet--new { position: relative; isolation: isolate; border-radius: var(--lg-r-xl); background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); scroll-margin-top: 90px; }
    html[data-ui="modern"] .mu-rl-sheet--new > summary { padding: 18px 24px; font-size: 1.15rem; letter-spacing: -.02em; }
    html[data-ui="modern"] .mu-rl-sheet__hint { padding: 0 24px 4px; font-size: 13.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-rl-sheet__hint code { padding: 1px 7px; border-radius: 8px; background: rgba(255, 255, 255, .12); font-size: 12.5px; }
    html[data-ui="modern"] .mu-rl-form { display: grid; gap: 14px; padding: 8px 16px 18px; }
    html[data-ui="modern"] .mu-rl-sheet--new .mu-rl-form { padding: 12px 24px 24px; }
    html[data-ui="modern"] .mu-rl-group { display: grid; border-radius: var(--lg-r-md); border: 1px solid var(--lg-sep); background: rgba(255, 255, 255, .06); overflow: hidden; }
    html[data-ui="modern"] .mu-rl-group > label { display: grid; grid-template-columns: minmax(0, 14rem) minmax(0, 1fr); gap: 4px 14px; align-items: center; padding: 8px 16px; font-size: 13.5px; }
    html[data-ui="modern"] .mu-rl-group > label + label { border-top: 1px solid var(--lg-sep); margin-left: 16px; padding-left: 0; }
    html[data-ui="modern"] .mu-rl-group > label > span { color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-rl-group :is(input, textarea) { width: 100%; padding: 7px 12px; border-radius: var(--lg-r-sm); font: inherit; color: var(--lg-text); background: rgba(255, 255, 255, .08); border: 1px solid transparent; outline: 0; resize: vertical; transition: background .2s, border-color .2s; }
    html[data-ui="modern"] .mu-rl-group :is(input, textarea)::placeholder { color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-rl-group :is(input, textarea):focus { background: rgba(255, 255, 255, .14); border-color: rgba(255, 255, 255, .6); }
    html[data-ui="modern"] .mu-rl-group [aria-invalid="true"] { border-color: var(--lg-bad); }
    html[data-ui="modern"] .mu-rl-group em { grid-column: 2; font-style: normal; font-size: 12.5px; color: var(--lg-bad); }

    {{-- The status banner and the one-time token, in glass --}}
    html[data-ui="modern"] [data-relays-page] [data-relay-status] { border-radius: var(--lg-r-md) !important; background: rgba(52, 211, 153, .12) !important; border-color: rgba(52, 211, 153, .5) !important; color: #d1fae5 !important; }
    html[data-ui="modern"] [data-relays-page] [role="alert"]:not([data-field-error]) { border-radius: var(--lg-r-md) !important; background: rgba(251, 113, 133, .12) !important; border-color: rgba(251, 113, 133, .5) !important; color: #fecdd3 !important; }
    html[data-ui="modern"] [data-relays-page] [data-relay-token] { position: relative; border-radius: var(--lg-r-lg) !important; background: var(--lg-fill), var(--lg-tint) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid rgba(251, 191, 36, .6) !important; color: var(--lg-text) !important; box-shadow: var(--lg-edge), var(--lg-shadow); animation: mu-rl-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-relays-page] [data-relay-token] #relay-token-value { padding: 12px 16px; border-radius: var(--lg-r-sm); background: rgba(0, 0, 0, .35); color: #fff; user-select: all; }
    html[data-ui="modern"] [data-relays-page] [data-relay-token] code { background: rgba(255, 255, 255, .14); padding: 1px 6px; border-radius: 6px; }

    @keyframes mu-rl-rise { from { opacity: 0; transform: translateY(16px); } }
    @keyframes mu-rl-pop { from { opacity: 0; transform: scale(.6); } }
    @keyframes mu-rl-beat { 50% { box-shadow: 0 0 2px rgba(52, 211, 153, .4); } }
    @keyframes mu-rl-flow { from { background-position: 0 0; } to { background-position: 0 -300%; } }
    @media (max-width: 760px) {
        html[data-ui="modern"] .mu-rl-head { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-rl-group > label { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-rl-group em { grid-column: 1; }
        html[data-ui="modern"] .mu-rl-node { padding: 16px; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-rl, html[data-ui="modern"] .mu-rl *, html[data-ui="modern"] [data-relay-token] { animation: none !important; transition: none !important; }
    }
</style>

<script>
    (function () {
        var open = document.querySelector('[data-mu-rl-open-register]'), sheet = document.querySelector('[data-mu-new-relay]');
        if (open && sheet) { open.addEventListener('click', function () { sheet.open = true; }); }
    })();
</script>

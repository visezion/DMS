<x-admin-layout title="Branch relays" heading="Branch relays">
    @include('admin.protection.partials.theme')
    @php
        $token = session('relay_token');
        $o = fn (string $k) => old('_form') === 'new' ? old($k) : '';
        $fmtBytes = function ($b) { if ($b === null) { return '-'; } $u = ['B', 'KB', 'MB', 'GB', 'TB']; $i = 0; $b = (float) $b; while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; } return round($b, $i ? 1 : 0).' '.$u[$i]; };
        $fmtUptime = function ($s) { if ($s === null) { return '-'; } $s = (int) $s; return $s >= 86400 ? intdiv($s, 86400).' d '.intdiv($s % 86400, 3600).' h' : ($s >= 3600 ? intdiv($s, 3600).' h '.intdiv($s % 3600, 60).' min' : intdiv($s, 60).' min'); };
    @endphp
    <div class="protection-shell space-y-5" data-relays-page>
        <x-ui.page-header title="Branch relays" description="Keep branch offices working offline" help="A relay on a branch network keeps devices working while the link to the server is down, queues their results and serves cached downloads. Register a relay here, give it the one-time token, and watch its status." icon="router" eyebrow="Devices" />

        @if (session('status'))
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" data-relay-status>{{ session('status') }}</section>
        @endif
        @if ($errors->any())
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="alert">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</section>
        @endif
        @if (is_array($token))
            <section class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950" data-relay-token>
                <p class="font-semibold"><span>One-time enrollment token for relay</span>: <span translate="no">{{ $token['relay_id'] }}</span></p>
                <p id="relay-token-value" class="mt-1 break-all font-mono text-base">{{ $token['token'] }}</p>
                <button type="button" class="pr-btn pr-btn-secondary pr-btn-sm mt-2" data-copy-target="relay-token-value" ><span data-copy-text>Copy</span><span hidden data-copied-text>Copied</span></button>
                <script>
                    document.querySelectorAll('[data-copy-target]').forEach(function (btn) {
                        btn.addEventListener('click', function () {
                            var src = document.getElementById(btn.getAttribute('data-copy-target'));
                            if (!src || !navigator.clipboard) { return; }
                            navigator.clipboard.writeText(src.textContent.trim()).then(function () {
                                var label = btn.querySelector('[data-copy-text]'); var old = label.textContent;
                                label.textContent = btn.querySelector('[data-copied-text]').textContent;
                                setTimeout(function () { label.textContent = old; }, 2000);
                            });
                        });
                    });
                </script>
                <p class="mt-1"><span>Put it in the relay's</span> <code>Identity:EnrolmentToken</code> <span>setting. It works once. Expiry:</span> <span translate="no">{{ $token['expires_at'] }}</span>. <span>It is not stored and cannot be shown again.</span></p>
            </section>
        @endif

        @php
            $relayList = collect($relays);
            $relayOnline = $relayList->filter(fn ($r) => $r->status === 'active' && $r->isOnline())->count();
            $relayPending = $relayList->where('status', 'pending')->count();
            $relayQueue = (int) $relayList->sum(fn ($r) => (int) $r->queue_pending);
            $relayRefused = (int) $relayList->sum(fn ($r) => (int) $r->queue_rejected);
        @endphp
        {{-- Modern view only: the branch map (partials/modern-desk/relays); it hides the classic summary, list and register form below (data-relays-classic). --}}
        @include('partials.modern-desk.relays')

        @if ($relayList->isNotEmpty())
            <section class="ds-stats" aria-label="Relay summary" data-relays-summary data-relays-classic>
                <x-ui.stat label="Relays" :value="$relayList->count()" icon="router" hint="Registered" />
                <x-ui.stat label="Online now" :value="$relayOnline" icon="circle-check" hint="Heartbeat received" :tone="$relayOnline < $relayList->where('status', 'active')->count() ? 'warning' : null" />
                <x-ui.stat label="Waiting to enroll" :value="$relayPending" icon="clock" hint="Pending enrollment" />
                <x-ui.stat label="Queue waiting" :value="$relayQueue" icon="list-checks" hint="Items held at branches" />
                <x-ui.stat label="Refused by server" :value="$relayRefused" icon="circle-x" hint="Needs a look" :tone="$relayRefused > 0 ? 'danger' : null" />
            </section>
        @endif

        @forelse ($relays as $relay)
            @php
                $online = $relay->isOnline();
                $oldest = $relay->oldest_pending_received_at;
                $staleQueue = $oldest !== null && $oldest > 0 && (now()->timestamp - $oldest) > $staleQueueSeconds && (int) $relay->queue_pending > 0;
                $tone = match ($relay->status) { 'active' => $online ? 'emerald' : 'amber', 'pending' => 'slate', 'disabled' => 'amber', default => 'rose' };
                $label = match ($relay->status) { 'active' => $online ? 'Online' : 'No heartbeat', 'pending' => 'Waiting for enrollment', 'disabled' => 'Disabled', default => 'Revoked' };
            @endphp
            <section class="ds-card" style="padding:1.25rem" data-relays-classic data-relay-row data-relay-id="{{ $relay->relay_id }}" data-relay-state="{{ $relay->status }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="text-lg font-semibold text-slate-900"><span translate="no">{{ $relay->name }}</span> <span class="font-mono text-sm font-normal text-slate-500" translate="no">{{ $relay->relay_id }}</span></h3>
                        <p class="text-sm text-slate-600">@if ($relay->site)<span>Site:</span> <span translate="no">{{ $relay->site }}</span> &middot; @endif<span translate="no">{{ $relay->url }}</span>@if ($relay->version) &middot; <span>Version</span> <span translate="no">{{ $relay->version }}</span>@endif</p>
                    </div>
                    <x-protection.badge :tone="$tone">{{ $label }}</x-protection.badge>
                </div>

                @if ($relay->status === 'active' || $relay->status === 'disabled')
                    <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3 lg:grid-cols-6">
                        <div><dt class="text-xs text-slate-500">Last seen</dt><dd data-relay-last-seen @if ($relay->last_seen_at) title="{{ \App\Support\Protection\ProtectionFormat::dateTime($relay->last_seen_at) }}" @endif>{{ $relay->last_seen_at ? $relay->last_seen_at->diffForHumans() : 'never' }}</dd></div>
                        <div><dt class="text-xs text-slate-500">Queue waiting</dt><dd data-relay-queue>{{ $relay->queue_pending ?? '-' }}@if ($relay->queue_pending_bytes) <span class="text-xs text-slate-500">({{ $fmtBytes($relay->queue_pending_bytes) }})</span>@endif</dd></div>
                        <div><dt class="text-xs text-slate-500">Refused by server</dt><dd class="{{ (int) $relay->queue_rejected > 0 ? 'font-semibold text-rose-700' : '' }}" data-relay-rejected>{{ $relay->queue_rejected ?? '-' }}</dd></div>
                        <div><dt class="text-xs text-slate-500">Download cache</dt><dd>{{ $fmtBytes($relay->cache_bytes) }}@if ($relay->cache_max_bytes) <span class="text-xs text-slate-500">/ {{ $fmtBytes($relay->cache_max_bytes) }}</span>@endif</dd></div>
                        <div><dt class="text-xs text-slate-500">Uptime</dt><dd>{{ $fmtUptime($relay->uptime_seconds) }}</dd></div>
                        <div><dt class="text-xs text-slate-500">Server link</dt><dd>{{ $relay->upstream_online === null ? '-' : ($relay->upstream_online ? 'up' : 'down') }}</dd></div>
                    </dl>
                    @if ((int) $relay->queue_rejected > 0)
                        <p class="mt-2 rounded-lg bg-rose-50 p-2 text-sm text-rose-900" data-relay-alert>The server refused {{ $relay->queue_rejected }} queued item(s) from this relay. Check that the relay's clock is correct and see the audit log (relay.queue.rejected).</p>
                    @endif
                    @if ($staleQueue)
                        <p class="mt-2 rounded-lg bg-amber-50 p-2 text-sm text-amber-900" data-relay-alert><span>The oldest waiting item is from</span> <span>{{ \Illuminate\Support\Carbon::createFromTimestamp($oldest)->diffForHumans() }}</span>. <span>The relay is probably cut off from the server.</span></p>
                    @endif
                @endif

                @if ($can['manage'])
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        @if ($relay->status !== 'revoked')
                            <form method="post" action="{{ route('admin.relays.token', ['relayId' => $relay->id]) }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">{{ $relay->status === 'pending' ? 'New enrollment token' : 'Enrol again (new key)' }}</button></form>
                            @if ($openTokens->has($relay->id))
                                <form method="post" action="{{ route('admin.relays.token.revoke', ['relayId' => $relay->id]) }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Revoke open token</button></form>
                            @endif
                        @endif
                        @if ($relay->status === 'active')
                            <form method="post" action="{{ route('admin.relays.disable', ['relayId' => $relay->id]) }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Disable</button></form>
                        @elseif ($relay->status === 'disabled')
                            <form method="post" action="{{ route('admin.relays.enable', ['relayId' => $relay->id]) }}">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Enable</button></form>
                        @endif
                        @if ($relay->status !== 'revoked')
                            <form method="post" action="{{ route('admin.relays.revoke', ['relayId' => $relay->id]) }}" class="flex items-center gap-2" onsubmit="return confirm('Revoke this relay for good? Its delayed deliveries stop being accepted and it cannot be enrolled again.');">@csrf
                                <input name="reason" placeholder="Reason (optional)" maxlength="250" class="rounded border-slate-300 text-sm"><button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Revoke</button></form>
                        @endif
                    </div>
                    @if ($relay->status !== 'revoked')
                        @php
                            // The error bag is shared by the page: only the relay whose edit form was sent shows its errors and the typed values.
                            $editFailed = (string) old('edited_relay') === (string) $relay->id && $errors->any();
                        @endphp
                        <details class="mt-3 text-sm" @if ($editFailed) open @endif><summary class="cursor-pointer text-slate-700">Edit relay details</summary>
                            <form method="post" action="{{ route('admin.relays.update', ['relayId' => $relay->id]) }}" class="mt-2 grid gap-2 sm:grid-cols-2">@csrf
                                <input type="hidden" name="edited_relay" value="{{ $relay->id }}">
                                <label class="text-xs">Name<input name="name" required maxlength="190" value="{{ $relay->name }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                                <label class="text-xs">Site<input name="site" maxlength="190" value="{{ $relay->site }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                                <label class="text-xs">Address devices use (https://...)<input name="url" maxlength="500" value="{{ $editFailed ? old('url') : $relay->url }}" class="mt-1 w-full rounded border-slate-300 text-sm @if ($editFailed && $errors->has('url')) is-invalid @endif">@if ($editFailed && $errors->has('url'))<span class="mt-1 block text-rose-700" role="alert" data-field-error>{{ $errors->first('url') }}</span>@endif</label>
                                <label class="text-xs">Client certificate serial (mutual TLS, optional)<input name="client_cert_serial" maxlength="128" value="{{ $relay->client_cert_serial }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                                <label class="text-xs">Client certificate fingerprint SHA-256 (optional)<input name="client_cert_fingerprint" maxlength="128" value="{{ $relay->client_cert_fingerprint }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                                <label class="text-xs sm:col-span-2">Notes<textarea name="notes" maxlength="2000" rows="2" class="mt-1 w-full rounded border-slate-300 text-sm">{{ $relay->notes }}</textarea></label>
                                <div class="sm:col-span-2"><button class="pr-btn pr-btn-primary pr-btn-sm" type="submit">Save</button></div>
                            </form>
                        </details>
                    @endif
                @endif
                @if ($relay->status === 'revoked')
                    <p class="mt-2 text-sm text-slate-600"><span>Revoked</span> <span translate="no">{{ \App\Support\Protection\ProtectionFormat::dateTime($relay->revoked_at) }}</span>@if ($relay->revoked_reason): <span translate="no">{{ $relay->revoked_reason }}</span>@endif</p>
                    @if ($can['manage'])
                        <form method="post" action="{{ route('admin.relays.remove', ['relayId' => $relay->id]) }}" class="mt-2" onsubmit="return confirm('Remove this revoked relay from the list? Its id can then be registered again.');">@csrf<button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit" data-relay-remove>Remove</button></form>
                    @endif
                @endif
            </section>
        @empty
            <x-ui.card data-relays-empty data-relays-classic><x-ui.empty icon="router" title="No relays registered yet." text="A relay keeps a branch office working when the link to the server is down. Register one below to get its one-time token." /></x-ui.card>
        @endforelse

        @if ($can['manage'])
            <section class="ds-card" style="padding:1.25rem" data-new-relay data-relays-classic>
                <h3 class="ds-card__title"><x-icon name="plus" :size="16" /><span>Register a relay</span></h3>
                <p class="text-sm text-slate-600">The relay id must be the one set in the relay's <code>Identity:RelayId</code>. A one-time token is created with the relay.</p>
                <form method="post" action="{{ route('admin.relays.store') }}" class="mt-3 grid gap-2 sm:grid-cols-2">@csrf<input type="hidden" name="_form" value="new">
                    <label class="text-xs">Relay id<input name="relay_id" required maxlength="128" pattern="[A-Za-z0-9][A-Za-z0-9._\-]*" placeholder="branch-north" value="{{ $o('relay_id') }}" title="Letters, digits, dots, dashes and underscores. Start with a letter or digit." class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                    <label class="text-xs">Name<input name="name" required maxlength="190" value="{{ $o('name') }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                    <label class="text-xs">Site (optional)<input name="site" maxlength="190" value="{{ $o('site') }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                    <label class="text-xs">Address devices use (optional, https://...)<input name="url" maxlength="500" value="{{ $o('url') }}" class="mt-1 w-full rounded border-slate-300 text-sm @if (old('_form') === 'new' && $errors->has('url')) is-invalid @endif">@if (old('_form') === 'new' && $errors->has('url'))<span class="mt-1 block text-rose-700" role="alert" data-field-error>{{ $errors->first('url') }}</span>@endif</label>
                    <label class="text-xs">Client certificate serial (mutual TLS, optional)<input name="client_cert_serial" maxlength="128" value="{{ $o('client_cert_serial') }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                    <label class="text-xs">Client certificate fingerprint SHA-256 (optional)<input name="client_cert_fingerprint" maxlength="128" value="{{ $o('client_cert_fingerprint') }}" class="mt-1 w-full rounded border-slate-300 text-sm"></label>
                    <label class="text-xs sm:col-span-2">Notes (optional)<textarea name="notes" maxlength="2000" rows="2" class="mt-1 w-full rounded border-slate-300 text-sm">{{ $o('notes') }}</textarea></label>
                    <div class="sm:col-span-2"><button class="pr-btn pr-btn-primary pr-btn-sm" type="submit">Register and create token</button></div>
                </form>
            </section>
        @endif
    </div>
</x-admin-layout>

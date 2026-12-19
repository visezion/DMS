<x-admin-layout title="My security keys" heading="My security keys">
    <div data-kc-classic><x-ui.page-header title="Security keys and passkeys" description="Hardware keys and passkeys" help="Use a hardware key or a passkey as your second step when signing in to the console. You can register several (keep a spare). The authenticator app and recovery codes keep working." icon="fingerprint" /></div>
    @if($errors->has('keys'))<x-ui.alert tone="danger">{{ $errors->first('keys') }}</x-ui.alert>@endif

    <div class="space-y-6" data-kc-stack>
        {{-- Modern view: the keyring replaces the page header and the hero. --}}
        @include('partials.modern-desk.keys-ring')
        <div data-kc-classic><x-ui.hero :tone="$keys->count() > 0 ? 'success' : 'warning'" icon="fingerprint" title="Security keys and passkeys" :text="$keys->count() > 0 ? 'A key or passkey protects your sign-in.' : 'Add a key or passkey to protect your sign-in.'">
            <x-slot:aside>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.stat label="Registered keys" :value="$keys->count()" icon="key-round" :tone="$keys->count() > 0 ? null : 'warning'" />
                    <x-ui.stat label="Unused recovery codes" :value="$recoveryLeft" icon="life-buoy" :tone="$recoveryLeft > 0 ? null : 'warning'" />
                </div>
            </x-slot:aside>
        </x-ui.hero></div>

        @if($newCodes)
            <x-ui.alert tone="warning" data-recovery-codes>
                <h3 class="font-semibold">Your recovery codes</h3>
                <p class="text-xs mt-1">Each works once if you lose your key or phone. Store them somewhere safe; they are not shown again.</p>
                <ul class="mt-2 font-mono text-sm grid grid-cols-2 gap-1">@foreach($newCodes as $c)<li>{{ $c }}</li>@endforeach</ul>
            </x-ui.alert>
        @endif

        <x-ui.card title="Registered keys" icon="key-round" :flush="$keys->count() > 0" data-kc-keys>
            @forelse($keys as $k)
                <form method="POST" action="{{ route('admin.account.keys.delete', $k->id) }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-4 py-3 text-sm last:border-b-0" data-key-row onsubmit="return confirm('Remove this key?')">@csrf<span class="mu-only kc-key" aria-hidden="true"><i></i></span>
                    <span class="min-w-0"><span class="font-medium">{{ $k->name }}</span> <span class="block text-xs text-slate-500">added {{ $k->created_at->format('Y-m-d') }}@if($k->last_used_at), last used {{ $k->last_used_at->diffForHumans() }}@endif</span></span>
                    <span class="flex flex-wrap items-center gap-2"><input type="password" name="current_password" required placeholder="Your password" class="ds-input w-44" autocomplete="current-password"><x-ui.button type="submit" variant="danger" size="sm" icon="trash-2">Remove</x-ui.button></span></form>
            @empty
                <x-ui.empty icon="fingerprint" title="No keys yet." text="Add a key below. Keep a spare in a safe place." />
            @endforelse
        </x-ui.card>

        <x-ui.card title="Add a key" icon="plus" data-kc-add>
            <div class="grid gap-3 md:grid-cols-3" id="key-register">
                <input id="key-name" maxlength="120" placeholder="Name, for example Office YubiKey" class="ds-input">
                <input id="key-password" type="password" placeholder="Your password" autocomplete="current-password" class="ds-input">
                <x-ui.button id="key-add" variant="primary" icon="plus">Add key</x-ui.button>
                <p id="key-msg" class="text-xs md:col-span-3 hidden" role="status" aria-live="polite"></p>
            </div>
        </x-ui.card>

        <x-ui.card title="Recovery codes" icon="life-buoy" data-kc-recovery>
            <form method="POST" action="{{ route('admin.account.recovery') }}" class="flex flex-wrap items-end gap-3">@csrf
                <div class="min-w-0 flex-1"><p class="text-sm text-slate-600">{{ $recoveryLeft }} unused. Making new ones cancels the old ones.</p></div>
                <input type="password" name="current_password" required placeholder="Your password" class="ds-input w-52" autocomplete="current-password">
                <x-ui.button type="submit" icon="refresh-cw">Make new recovery codes</x-ui.button>
            </form>
        </x-ui.card>
    </div>

    <meta name="csrf-token-fallback" content="{{ csrf_token() }}">
    <script>
        (function () {
            const b64uToBuf = (s) => { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '='; const bin = atob(s); const a = new Uint8Array(bin.length); for (let i = 0; i < bin.length; i++) a[i] = bin.charCodeAt(i); return a.buffer; };
            const bufToB64u = (b) => { const a = new Uint8Array(b); let s = ''; for (const x of a) s += String.fromCharCode(x); return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); };
            const btn = document.getElementById('key-add'); const msg = document.getElementById('key-msg');
            const csrf = document.querySelector('meta[name="csrf-token-fallback"]').content;
            const say = (t, ok) => { msg.textContent = t; msg.className = 'text-xs md:col-span-3 ' + (ok ? 'text-green-800' : 'text-rose-700'); };
            if (!window.PublicKeyCredential) { btn.disabled = true; say('This browser does not support security keys.', false); return; }
            const post = (url, body) => fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body || {}) }).then(async (r) => { const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.message || 'That did not work.'); return j; });
            // WebAuthn is bound to a domain name over HTTPS; browsers refuse an IP address ("This is an invalid domain.").
            const hostIsIp = /^[0-9.]+$/.test(location.hostname) || location.hostname.indexOf(':') !== -1;
            const needsDomain = !window.isSecureContext || hostIsIp;
            const domainMessage = 'Security keys need this console to be opened with a domain name over HTTPS, for example https://dms.example.org. They cannot work on an IP address or on plain HTTP. Ask your administrator to open the console through its domain name.';
            if (needsDomain) { say(domainMessage, false); }
            btn.addEventListener('click', async () => {
                if (needsDomain) { say(domainMessage, false); return; }
                if (document.getElementById('key-name').value.trim() === '' || document.getElementById('key-password').value === '') {
                    say('Type a name for the key and your password first.', false); return;
                }
                try {
                    say('Waiting for your security key: touch it or confirm on your device when it asks.', true);
                    const opts = await post("{{ route('admin.account.keys.options') }}");
                    opts.challenge = b64uToBuf(opts.challenge); opts.user.id = b64uToBuf(opts.user.id);
                    opts.excludeCredentials = (opts.excludeCredentials || []).map((c) => ({ ...c, id: b64uToBuf(c.id) }));
                    const cred = await navigator.credentials.create({ publicKey: opts });
                    const res = await post("{{ route('admin.account.keys.register') }}", {
                        name: document.getElementById('key-name').value, current_password: document.getElementById('key-password').value,
                        clientDataJSON: bufToB64u(cred.response.clientDataJSON), attestationObject: bufToB64u(cred.response.attestationObject),
                        transports: cred.response.getTransports ? cred.response.getTransports() : [],
                    });
                    if (res.recovery_codes) { alert('Your recovery codes (shown once):\n\n' + res.recovery_codes.join('\n')); }
                    say('Key added.', true); window.location.reload();
                } catch (e) {
                    if (e && e.name === 'SecurityError') { say(domainMessage, false); }
                    else if (e && e.name === 'NotAllowedError') { say('The request was canceled or timed out. Try again and touch your key when it asks.', false); }
                    else { say(e && e.message ? e.message : 'The key was not added.', false); }
                }
            });
        })();
    </script>
</x-admin-layout>

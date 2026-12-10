<x-admin-layout title="My security keys" heading="My security keys">
    @php $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm'; @endphp
    <x-ui.page-header title="Security keys and passkeys" description="Hardware keys and passkeys" help="Use a hardware key or a passkey as your second step when signing in to the console. You can register several (keep a spare). The authenticator app and recovery codes keep working." icon="fingerprint" />
    @if($errors->has('keys'))<x-ui.alert tone="danger">{{ $errors->first('keys') }}</x-ui.alert>@endif

    @if($newCodes)
        <div class="rounded-2xl border border-amber-300 bg-amber-50 p-4 mb-4" data-recovery-codes>
            <h3 class="font-semibold">Your recovery codes</h3>
            <p class="text-xs text-amber-900 mt-1">Each works once if you lose your key or phone. Store them somewhere safe; they are not shown again.</p>
            <ul class="mt-2 font-mono text-sm grid grid-cols-2 gap-1">@foreach($newCodes as $c)<li>{{ $c }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
        <h3 class="font-semibold mb-2">Registered keys</h3>
        @forelse($keys as $k)
            <form method="POST" action="{{ route('admin.account.keys.delete', $k->id) }}" class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 py-2 text-sm" onsubmit="return confirm('Remove this key?')">@csrf
                <span>{{ $k->name }} <span class="text-xs text-slate-500">added {{ $k->created_at->format('Y-m-d') }}@if($k->last_used_at), last used {{ $k->last_used_at->diffForHumans() }}@endif</span></span>
                <span class="flex gap-2"><input type="password" name="current_password" required placeholder="Your password" class="rounded border border-slate-300 px-2 py-1 text-xs" autocomplete="current-password"><button class="text-xs text-red-700">Remove</button></span></form>
        @empty<p class="text-sm text-slate-600">No keys yet.</p>@endforelse
    </div>

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4 grid gap-2 md:grid-cols-3" id="key-register">
        <h3 class="font-semibold md:col-span-3">Add a key</h3>
        <input id="key-name" maxlength="120" placeholder="Name, for example Office YubiKey" class="{{ $inputClass }}">
        <input id="key-password" type="password" placeholder="Your password" autocomplete="current-password" class="{{ $inputClass }}">
        <button id="key-add" type="button" class="rounded bg-skyline text-white px-4 py-2 text-sm">Add key</button>
        <p id="key-msg" class="text-xs md:col-span-3 hidden" role="status" aria-live="polite"></p>
    </div>

    <form method="POST" action="{{ route('admin.account.recovery') }}" class="rounded-2xl bg-white border border-slate-200 p-4 flex flex-wrap items-end gap-3">@csrf
        <div><h3 class="font-semibold">Recovery codes</h3><p class="text-xs text-slate-600">{{ $recoveryLeft }} unused. Making new ones cancels the old ones.</p></div>
        <input type="password" name="current_password" required placeholder="Your password" class="rounded border border-slate-300 px-3 py-2 text-sm" autocomplete="current-password">
        <button class="rounded bg-slate-100 text-slate-800 px-3 py-2 text-xs">Make new recovery codes</button>
    </form>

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
                    else if (e && e.name === 'NotAllowedError') { say('The request was cancelled or timed out. Try again and touch your key when it asks.', false); }
                    else { say(e && e.message ? e.message : 'The key was not added.', false); }
                }
            });
        })();
    </script>
</x-admin-layout>

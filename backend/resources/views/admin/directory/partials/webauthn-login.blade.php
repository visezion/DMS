<div class="mt-4 border-t border-slate-200 pt-4" data-passkey-login>
    <button type="button" id="passkey-login-btn" class="w-full rounded-lg border border-slate-300 bg-white py-2.5 text-sm font-semibold text-slate-800 hover:bg-slate-50">Use a security key or passkey</button>
    <p id="passkey-login-msg" class="mt-2 text-xs text-rose-700 hidden"></p>
</div>
<script>
    (function () {
        const b64uToBuf = (s) => { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '='; const bin = atob(s); const a = new Uint8Array(bin.length); for (let i = 0; i < bin.length; i++) a[i] = bin.charCodeAt(i); return a.buffer; };
        const bufToB64u = (b) => { const a = new Uint8Array(b); let s = ''; for (const x of a) s += String.fromCharCode(x); return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); };
        const btn = document.getElementById('passkey-login-btn');
        const msg = document.getElementById('passkey-login-msg');
        const csrf = document.querySelector('input[name="_token"]')?.value || '';
        const say = (t) => { msg.textContent = t; msg.classList.remove('hidden'); };
        if (!btn) return;
        if (!window.PublicKeyCredential) { btn.disabled = true; say('This browser does not support security keys.'); return; }
        btn.addEventListener('click', async () => {
            msg.classList.add('hidden');
            try {
                const post = (url, body) => fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body || {}) }).then(async (r) => { const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.message || 'Sign-in failed.'); return j; });
                const opts = await post("{{ route('admin.login.webauthn.options') }}");
                opts.challenge = b64uToBuf(opts.challenge);
                opts.allowCredentials = (opts.allowCredentials || []).map((c) => ({ ...c, id: b64uToBuf(c.id) }));
                const cred = await navigator.credentials.get({ publicKey: opts });
                const res = await post("{{ route('admin.login.webauthn.verify') }}", {
                    id: bufToB64u(cred.rawId),
                    clientDataJSON: bufToB64u(cred.response.clientDataJSON),
                    authenticatorData: bufToB64u(cred.response.authenticatorData),
                    signature: bufToB64u(cred.response.signature),
                });
                window.location = res.redirect || "{{ route('admin.dashboard') }}";
            } catch (e) { say(e && e.message ? e.message : 'The key was not accepted.'); }
        });
    })();
</script>

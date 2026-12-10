{{--
    Resumable uploader. Sends the file in chunks (the size the server announces, at most 64 MB), continues after a network error
    or a page reload (choose the same file again), and waits until the server has checked the file.
    Params: $kind (image|boot_wim|boot_sdi|driver_pack), $accept (".wim"), $label.
--}}
<div class="space-y-2" data-imaging-uploader data-kind="{{ $kind }}"
     data-start-url="{{ route('admin.imaging.uploads.start') }}" data-base-url="{{ url('admin/imaging/uploads') }}">
    <x-ui.field :label="$label" :for="'up-'.$kind">
        <input id="up-{{ $kind }}" type="file" class="ds-input" accept="{{ $accept }}" data-up-input>
    </x-ui.field>
    <div class="flex flex-wrap gap-2">
        <x-ui.button type="button" variant="primary" icon="upload" data-up-start>Upload</x-ui.button>
        <x-ui.button type="button" variant="ghost" data-up-pause style="display:none">Pause</x-ui.button>
        <x-ui.button type="button" variant="ghost" data-up-resume style="display:none">Continue</x-ui.button>
        <x-ui.button type="button" variant="danger" data-up-cancel style="display:none">Cancel upload</x-ui.button>
        <x-ui.button type="button" variant="ghost" data-up-forget style="display:none">Dismiss this notice</x-ui.button>
    </div>
    <div class="h-2 w-full overflow-hidden rounded bg-slate-200" hidden data-up-bar-wrap><div class="h-2 bg-sky-600" style="width:0%" data-up-bar></div></div>
    <p class="text-sm text-slate-600" role="status" aria-live="polite" data-up-status></p>
</div>
@once
<script>
(function () {
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    function fmt(bytes) {
        var units = ['bytes', 'KB', 'MB', 'GB', 'TB'], i = 0;
        while (bytes >= 1024 && i < units.length - 1) { bytes /= 1024; i++; }
        return (i ? bytes.toFixed(1) : bytes) + ' ' + units[i];
    }

    // Identifies "the same file" for resuming: SHA-256 of name, size and the first MiB where the browser allows it
    // (HTTPS), otherwise four FNV-1a passes over the same bytes. Only used to find an unfinished upload of this user.
    function fingerprint(file) {
        var head = file.slice(0, 1024 * 1024);
        return head.arrayBuffer().then(function (buf) {
            var prefix = new TextEncoder().encode(file.name + '|' + file.size + '|');
            var all = new Uint8Array(prefix.length + buf.byteLength);
            all.set(prefix, 0); all.set(new Uint8Array(buf), prefix.length);
            if (window.crypto && crypto.subtle && window.isSecureContext) {
                return crypto.subtle.digest('SHA-256', all).then(function (d) {
                    return Array.prototype.map.call(new Uint8Array(d), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
                });
            }
            var out = '';
            for (var pass = 0; pass < 8; pass++) {
                var h = (0x811c9dc5 ^ (pass * 0x9e3779b1)) >>> 0;
                for (var i = 0; i < all.length; i++) { h ^= all[i]; h = Math.imul(h, 0x01000193) >>> 0; }
                out += ('0000000' + h.toString(16)).slice(-8);
            }
            return out;
        });
    }

    function init(root) {
        var input = root.querySelector('[data-up-input]');
        var status = root.querySelector('[data-up-status]');
        var barWrap = root.querySelector('[data-up-bar-wrap]');
        var bar = root.querySelector('[data-up-bar]');
        var btn = {
            start: root.querySelector('[data-up-start]'), pause: root.querySelector('[data-up-pause]'),
            resume: root.querySelector('[data-up-resume]'), cancel: root.querySelector('[data-up-cancel]')
        };
        var forget = root.querySelector('[data-up-forget]');
        var state = { file: null, id: null, offset: 0, chunk: 0, paused: false, busy: false, started: 0, sentSinceStart: 0 };

        function show(which) {
            Object.keys(btn).forEach(function (k) { btn[k].style.display = which.indexOf(k) === -1 ? "none" : ""; });
        }
        function say(text) { status.textContent = text; }
        function progress() {
            var pct = state.file ? Math.floor(state.offset * 100 / state.file.size) : 0;
            barWrap.hidden = false; bar.style.width = pct + '%';
            var secs = (Date.now() - state.started) / 1000;
            var rate = secs > 2 ? state.sentSinceStart / secs : 0;
            var eta = rate > 0 ? Math.round((state.file.size - state.offset) / rate / 60) : null;
            say(fmt(state.offset) + ' of ' + fmt(state.file.size) + ' (' + pct + '%)' + (rate > 0 ? ', ' + fmt(rate) + '/s' : '') + (eta !== null ? ', about ' + eta + ' min left' : ''));
        }
        function api(method, url, body, headers) {
            var h = Object.assign({ 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }, headers || {});
            return fetch(url, { method: method, headers: h, body: body, credentials: 'same-origin' }).then(function (r) {
                return r.json().catch(function () { return {}; }).then(function (j) { return { status: r.status, body: j }; });
            });
        }
        function sendNext(retries) {
            if (state.paused) { state.busy = false; say('Paused at ' + fmt(state.offset) + '. Press Continue.'); show(['resume', 'cancel']); return; }
            if (state.offset >= state.file.size) { return waitForCheck(); }
            var end = Math.min(state.offset + state.chunk, state.file.size);
            var blob = state.file.slice(state.offset, end);
            api('PUT', root.dataset.baseUrl + '/' + state.id, blob, {
                'Content-Type': 'application/octet-stream',
                'Content-Range': 'bytes ' + state.offset + '-' + (end - 1) + '/' + state.file.size
            }).then(function (res) {
                if (res.status === 200) {
                    state.sentSinceStart += end - state.offset;
                    state.offset = res.body.received_bytes; progress(); return sendNext(0);
                }
                if (res.status === 409 && typeof res.body.offset === 'number') { state.offset = res.body.offset; progress(); return sendNext(retries); }
                throw new Error(res.body.message || ('The server answered ' + res.status + '.'));
            }).catch(function (e) {
                if (retries < 8 && !/must|match|only|complete|unknown/i.test(String(e.message))) {
                    var wait = Math.min(60, Math.pow(2, retries)) * 1000;
                    say('Connection problem (' + e.message + '). Trying again in ' + (wait / 1000) + ' s...');
                    return setTimeout(function () { sendNext(retries + 1); }, wait);
                }
                state.busy = false; say('Stopped: ' + e.message + ' Press Continue to try again.'); show(['resume', 'cancel']);
            });
        }
        function waitForCheck() {
            show([]); say('Upload complete. DMS is checking the file (hash and contents; a large image takes a minute or two)...');
            var poll = function () {
                api('GET', root.dataset.baseUrl + '/' + state.id).then(function (res) {
                    if (res.body.status === 'ready') { say('Checked. Reloading...'); try { localStorage.removeItem('dms-imaging-upload-' + root.dataset.kind); } catch (e) {} location.reload(); return; }
                    if (res.body.status === 'failed') { say('The file failed its checks: ' + (res.body.error || 'unknown reason') + '.'); show(['start']); return; }
                    setTimeout(poll, 3000);
                }).catch(function () { setTimeout(poll, 5000); });
            };
            poll();
        }
        function begin() {
            state.file = input.files && input.files[0];
            if (!state.file) { say('Choose a file first.'); return; }
            if (state.busy) { return; }
            state.busy = true; state.paused = false; show(['pause', 'cancel']); say('Preparing...'); forget.style.display = 'none';
            fingerprint(state.file).then(function (fp) {
                return api('POST', root.dataset.startUrl, JSON.stringify({ kind: root.dataset.kind, file_name: state.file.name, size_bytes: state.file.size, fingerprint: fp }), { 'Content-Type': 'application/json' });
            }).then(function (res) {
                if (res.status !== 201) { throw new Error(res.body.message || ('The server answered ' + res.status + '.')); }
                state.id = res.body.id; state.offset = res.body.received_bytes; state.chunk = res.body.chunk_bytes;
                state.started = Date.now(); state.sentSinceStart = 0;
                try { localStorage.setItem('dms-imaging-upload-' + root.dataset.kind, JSON.stringify({ name: state.file.name, size: state.file.size })); } catch (e) {}
                if (state.offset > 0) { say('Continuing an earlier upload at ' + fmt(state.offset) + '.'); }
                progress(); sendNext(0);
            }).catch(function (e) { state.busy = false; say(e.message); show(['start']); });
        }

        btn.start.addEventListener('click', begin);
        btn.pause.addEventListener('click', function () { state.paused = true; btn.pause.style.display = "none"; });
        btn.resume.addEventListener('click', function () { if (state.busy) { return; } state.busy = true; state.paused = false; show(['pause', 'cancel']); state.started = Date.now(); state.sentSinceStart = 0; sendNext(0); });
        btn.cancel.addEventListener('click', function () {
            if (!state.id || !confirm('Cancel this upload and delete what was sent?')) { return; }
            state.paused = true;
            api('DELETE', root.dataset.baseUrl + '/' + state.id).then(function () { try { localStorage.removeItem('dms-imaging-upload-' + root.dataset.kind); } catch (e) {} location.reload(); });
        });

        try {
            var saved = JSON.parse(localStorage.getItem('dms-imaging-upload-' + root.dataset.kind) || 'null');
            if (saved && saved.name) {
                say('An upload of {name} ({size}) did not finish. Choose the same file and press Upload to continue where it stopped.'.replace('{name}', function () { return saved.name; }).replace('{size}', function () { return fmt(saved.size); }));
                // The note lives in this browser until the upload finishes or is cancelled; an abandoned one can be dismissed.
                forget.style.display = '';
            }
        } catch (e) {}
        forget.addEventListener('click', function () {
            try { localStorage.removeItem('dms-imaging-upload-' + root.dataset.kind); } catch (e) {}
            say(''); forget.style.display = 'none';
        });
    }

    // After the whole page is parsed: a page can hold several uploaders and this script follows only the first one.
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-imaging-uploader]').forEach(init);
    });
})();
</script>
@endonce

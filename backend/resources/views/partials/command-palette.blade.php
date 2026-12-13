{{--
    Quick search (command palette): Ctrl+K / Cmd+K or the search box in the top bar.
    Input: $paletteEntries, built on the server for this user by App\Support\Navigation\CommandPalette (pages of the sidebar,
    every Settings-hub entry and a few key actions; only what the user may open). Vanilla JS, no library, no network.
    Accessibility: ARIA combobox + listbox, the active option is announced through aria-activedescendant, Esc closes and
    returns focus, Tab stays inside. On phones the panel is a full-screen sheet.
--}}
<script type="application/json" id="cmdk-data">{!! json_encode($paletteEntries, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
<div id="cmdk" class="cmdk" hidden data-search-url="{{ route('admin.search') }}">
    <div class="cmdk__backdrop" data-cmdk-close></div>
    <div class="cmdk__panel" role="dialog" aria-modal="true" aria-label="Quick search">
        <div class="cmdk__bar">
            <x-icon name="search" :size="18" />
            <input id="cmdk-input" class="cmdk__input" type="text" role="combobox" aria-expanded="true" aria-controls="cmdk-list" aria-autocomplete="list" aria-haspopup="listbox" aria-label="Search pages, settings, PCs and tickets" placeholder="Search pages, settings, PCs and tickets" autocomplete="off" autocapitalize="off" spellcheck="false" />
            <button type="button" class="cmdk__close" data-cmdk-close aria-label="Close search"><x-icon name="x" :size="18" /></button>
        </div>
        <ul id="cmdk-list" class="cmdk__list" role="listbox" aria-label="Results"></ul>
        <p id="cmdk-empty" class="cmdk__empty" hidden>Nothing matches. Try another word, or open <a href="{{ route('admin.settings.all') }}">All settings</a>.</p>
        <p class="cmdk__foot"><span><kbd>&uarr;</kbd> <kbd>&darr;</kbd> to navigate</span> <span><kbd>Enter</kbd> to open</span> <span><kbd>Esc</kbd> to close</span></p>
        <p id="cmdk-status" class="sr-only" role="status" aria-live="polite"></p>
        <p hidden><span id="cmdk-word-results">results</span> <span id="cmdk-word-none">No results</span> <span id="cmdk-word-device">PC</span> <span id="cmdk-word-ticket">Ticket</span></p>
    </div>
</div>
<script>
(function () {
    var root = document.getElementById('cmdk');
    var dataEl = document.getElementById('cmdk-data');
    if (!root || !dataEl) { return; }
    var entries = [];
    try { entries = JSON.parse(dataEl.textContent || '[]'); } catch (e) { entries = []; }
    var input = document.getElementById('cmdk-input');
    var list = document.getElementById('cmdk-list');
    var empty = document.getElementById('cmdk-empty');
    var status = document.getElementById('cmdk-status');
    // The words of the result counter come from the page, so they are in the page language.
    function word(id, fallback) { var el = document.getElementById(id); return el && el.textContent.trim() ? el.textContent.trim() : fallback; }
    var opener = null;
    var shown = [];
    var active = -1;
    // PCs and tickets come from the server while typing (it checks who may see them); they follow the page entries.
    var searchUrl = root.getAttribute('data-search-url');
    var remote = [];
    var remoteFor = '';
    var timer = null;
    var pending = null;
    var MAX = 40;

    entries.forEach(function (e) {
        e._l = (e.label || '').toLowerCase();
        e._h = ((e.label || '') + ' ' + (e.group || '') + ' ' + (e.keywords || '')).toLowerCase();
    });

    function subsequence(needle, hay) {
        var i = 0, last = -2, bonus = 0;
        for (var j = 0; j < hay.length && i < needle.length; j++) {
            if (hay.charAt(j) === needle.charAt(i)) { bonus += (j === last + 1) ? 3 : 0; last = j; i++; }
        }
        return i === needle.length ? 8 + bonus : 0;
    }

    function score(e, tokens) {
        var total = 0;
        for (var k = 0; k < tokens.length; k++) {
            var t = tokens[k], s = 0, i = e._l.indexOf(t);
            if (i === 0) { s = 100; }
            else if (i > 0) { s = /[\s\/(-]/.test(e._l.charAt(i - 1)) ? 80 : 60; }
            else if (e._h.indexOf(t) >= 0) { s = 35; }
            else if (t.length >= 3) { s = subsequence(t, e._l); }
            if (!s) { return 0; }
            total += s;
        }
        return total - Math.min(e._l.length, 40) / 40;
    }

    function search(q) {
        var tokens = q.toLowerCase().split(/\s+/).filter(Boolean);
        if (!tokens.length) { return entries.slice(0, MAX); }
        var scored = [];
        entries.forEach(function (e, n) { var s = score(e, tokens); if (s > 0) { scored.push([s, n, e]); } });
        scored.sort(function (a, b) { return b[0] - a[0] || a[1] - b[1]; });
        return scored.slice(0, MAX).map(function (x) { return x[2]; });
    }

    function fetchRemote() {
        var q = input.value.trim();
        if (!searchUrl || q.length < 2) { remote = []; remoteFor = ''; return; }
        if (q === remoteFor) { return; }
        if (pending && pending.abort) { pending.abort(); }
        pending = window.AbortController ? new AbortController() : null;
        fetch(searchUrl + '?q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, signal: pending ? pending.signal : undefined })
            .then(function (r) { return r.ok ? r.json() : { results: [] }; })
            .then(function (data) {
                if (input.value.trim() !== q) { return; }
                remoteFor = q;
                remote = (data.results || []).map(function (r) {
                    var kind = word(r.type === 'device' ? 'cmdk-word-device' : 'cmdk-word-ticket', r.type === 'device' ? 'PC' : 'Ticket');
                    return { label: r.label, group: kind, hint: r.hint || '', url: r.url, remote: true };
                });
                render(true);
            })
            .catch(function () {});
    }

    function render(fromRemote) {
        var local = search(input.value);
        if (!fromRemote) {
            // Keep the earlier server results that still match while the new ones load, so they don't flicker away on every key.
            if (input.value.trim() !== remoteFor) {
                var typed = input.value.trim().toLowerCase();
                remote = typed.length < 2 ? [] : remote.filter(function (r) { return (r.label + ' ' + r.hint).toLowerCase().indexOf(typed) !== -1; });
            }
            clearTimeout(timer);
            timer = setTimeout(fetchRemote, 180);
        }
        shown = local.concat(remote);
        list.textContent = '';
        shown.forEach(function (e, n) {
            var li = document.createElement('li');
            li.id = 'cmdk-opt-' + n;
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', 'false');
            li.className = 'cmdk__item';
            var a = document.createElement('a');
            a.href = e.url;
            a.tabIndex = -1;
            var main = document.createElement('span');
            main.className = 'cmdk__label';
            main.textContent = e.label;
            var meta = document.createElement('span');
            meta.className = 'cmdk__meta';
            meta.textContent = e.group + (e.hint ? ' - ' + e.hint : '');
            a.appendChild(main);
            a.appendChild(meta);
            li.appendChild(a);
            li.addEventListener('mousemove', function () { setActive(n, false); });
            list.appendChild(li);
        });
        empty.hidden = shown.length > 0;
        setActive(shown.length ? (fromRemote === true && active >= 0 && active < shown.length ? active : 0) : -1, false);
        status.textContent = shown.length ? shown.length + ' ' + word('cmdk-word-results', 'results') : word('cmdk-word-none', 'No results');
    }

    function setActive(n, scroll) {
        var prev = list.querySelector('[aria-selected="true"]');
        if (prev) { prev.setAttribute('aria-selected', 'false'); prev.classList.remove('is-active'); }
        active = n;
        if (n < 0 || !shown.length) { input.removeAttribute('aria-activedescendant'); return; }
        var el = document.getElementById('cmdk-opt-' + n);
        if (!el) { return; }
        el.setAttribute('aria-selected', 'true');
        el.classList.add('is-active');
        input.setAttribute('aria-activedescendant', el.id);
        if (scroll !== false && el.scrollIntoView) { el.scrollIntoView({ block: 'nearest' }); }
    }

    function open(from) {
        opener = from || document.activeElement;
        root.hidden = false;
        document.documentElement.classList.add('cmdk-open');
        input.value = '';
        remote = [];
        remoteFor = '';
        render();
        input.focus();
    }

    function close() {
        if (root.hidden) { return; }
        root.hidden = true;
        document.documentElement.classList.remove('cmdk-open');
        if (opener && opener.focus) { try { opener.focus(); } catch (e) {} }
    }

    function go(n) {
        var e = shown[n];
        if (e) { window.location.href = e.url; }
    }

    input.addEventListener('input', function () { render(); });
    input.addEventListener('keydown', function (ev) {
        if (ev.key === 'ArrowDown') { ev.preventDefault(); if (shown.length) { setActive((active + 1) % shown.length); } }
        else if (ev.key === 'ArrowUp') { ev.preventDefault(); if (shown.length) { setActive((active - 1 + shown.length) % shown.length); } }
        else if (ev.key === 'Home' && ev.ctrlKey) { ev.preventDefault(); setActive(0); }
        else if (ev.key === 'End' && ev.ctrlKey) { ev.preventDefault(); setActive(shown.length - 1); }
        else if (ev.key === 'Enter') { ev.preventDefault(); if (active >= 0) { go(active); } }
        else if (ev.key === 'Tab') { ev.preventDefault(); }
    });
    root.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { ev.preventDefault(); close(); } });
    root.addEventListener('click', function (ev) {
        if (ev.target.closest && ev.target.closest('[data-cmdk-close]')) { close(); }
    });
    document.addEventListener('keydown', function (ev) {
        if ((ev.ctrlKey || ev.metaKey) && !ev.shiftKey && !ev.altKey && (ev.key === 'k' || ev.key === 'K')) {
            ev.preventDefault();
            if (root.hidden) { open(document.activeElement); } else { close(); }
        }
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-cmdk-open]'), function (btn) {
        btn.addEventListener('click', function () { open(btn); });
        var hint = btn.querySelector('[data-cmdk-hint]');
        if (hint && /Mac|iPhone|iPad/.test(navigator.platform || '')) { hint.textContent = 'Cmd K'; }
    });
})();
</script>

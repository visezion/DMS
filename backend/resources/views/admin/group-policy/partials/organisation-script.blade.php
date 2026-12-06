{{-- Organisation page: open and close tree branches (remembered in this browser), find an OU, filter and tick PCs, fill the example. --}}
<script>
(function () {
    var root = document.querySelector('[data-gpo-containers]');
    if (!root) { return; }
    var KEY = 'dms.ou.closed';
    var closed = {};
    try { closed = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { closed = {}; }
    function save() { try { localStorage.setItem(KEY, JSON.stringify(closed)); } catch (e) {} }
    function dnOf(node) { var a = node.querySelector(':scope > .ou-row [data-ou-link]'); return a ? a.getAttribute('data-ou-link').toLowerCase() : ''; }
    function setOpen(node, open, remember) {
        if (!node.hasAttribute('data-ou-open')) { return; }
        node.setAttribute('data-ou-open', open ? '1' : '0');
        var btn = node.querySelector(':scope > .ou-row [data-ou-toggle]');
        if (btn) { btn.setAttribute('aria-expanded', open ? 'true' : 'false'); }
        if (remember) { if (open) { delete closed[dnOf(node)]; } else { closed[dnOf(node)] = 1; } }
    }
    var nodes = Array.prototype.slice.call(root.querySelectorAll('[data-ou-node]'));
    nodes.forEach(function (node) {
        // Branches closed earlier stay closed, except the ones leading to the selected OU.
        if (closed[dnOf(node)] && !node.querySelector('.ou-row.is-selected')) { setOpen(node, false, false); }
        var btn = node.querySelector(':scope > .ou-row [data-ou-toggle]');
        if (btn) { btn.addEventListener('click', function () { setOpen(node, node.getAttribute('data-ou-open') !== '1', true); save(); }); }
    });
    root.querySelectorAll('[data-ou-expand]').forEach(function (btn) {
        btn.addEventListener('click', function () { var open = btn.getAttribute('data-ou-expand') === '1'; nodes.forEach(function (n) { setOpen(n, open, true); }); save(); });
    });

    var search = root.querySelector('[data-ou-search]');
    var none = root.querySelector('[data-ou-none]');
    if (search) {
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            var shown = 0;
            nodes.forEach(function (n) { n.hidden = q !== ''; });
            nodes.forEach(function (n) {
                if (q === '' || (n.getAttribute('data-ou-name') || '').indexOf(q) === -1) { return; }
                shown++;
                // Show the match, the OUs above it (opened) and everything inside it.
                n.querySelectorAll('[data-ou-node]').forEach(function (c) { c.hidden = false; });
                for (var p = n; p && p.matches && p.matches('[data-ou-node]'); p = p.parentElement.closest('[data-ou-node]')) { p.hidden = false; if (p !== n) { setOpen(p, true, false); } }
            });
            if (none) { none.hidden = q === '' || shown > 0; }
        });
    }

    root.querySelectorAll('[data-ou-pick]').forEach(function (form) {
        var filter = form.querySelector('[data-ou-pick-filter]');
        var items = Array.prototype.slice.call(form.querySelectorAll('[data-ou-pick-item]'));
        if (filter) {
            filter.addEventListener('input', function () {
                var q = filter.value.trim().toLowerCase();
                items.forEach(function (li) { li.hidden = q !== '' && li.getAttribute('data-ou-pick-item').indexOf(q) === -1; });
            });
        }
        var all = form.querySelector('[data-ou-pick-all]');
        if (all) { all.addEventListener('click', function () { items.forEach(function (li) { if (!li.hidden) { li.querySelector('input').checked = true; } }); }); }
    });

    var example = document.getElementById('ou-example');
    root.querySelectorAll('[data-ou-example]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var area = btn.closest('form').querySelector('[data-ou-outline]');
            if (area && example) { area.value = example.textContent.replace(/^\n+|\s+$/g, ''); area.focus(); }
        });
    });
})();
</script>

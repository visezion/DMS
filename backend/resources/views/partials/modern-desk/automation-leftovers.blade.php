{{--
    Modern view, Automation leftovers: the AI helpers, the legacy tools, the workflow editor and one workflow.
      part "ai"      Automation > AI helpers: an assistant console. A status lens, a segmented skill picker, one composer at a time (the classic forms,
                     same routes and fields) and the answer as a reply bubble.
      part "legacy"  Automation > Endpoint intelligence and legacy tools: tiles for what is current, an archive shelf for what is legacy.
      part "form"    New workflow: a "Shortcuts" editor. The trigger card and the step cards in a column are drawn live from the definition
                     (the JSON box stays the one real field); each card can move up, move down or go, and a step can be added.
      part "show"    One workflow: a recipe card (head, the same flow, its run history as a lane). The publish, run, dry-run, pre-approve, edit and
                     archive forms are the classic ones.
    Included by admin/automation/ai.blade.php, legacy.blade.php, workflow-form.blade.php and workflow-show.blade.php. Modern view only (.mu-only).
--}}
@php
    $alPart = $part ?? 'ai';
    $alTone = static fn (?string $status): string => match (strtolower((string) $status)) {
        'succeeded', 'completed', 'success', 'published' => 'ok',
        'failed', 'timed_out', 'rejected', 'cancelled', 'canceled' => 'bad',
        'awaiting_approval', 'running', 'pending', 'waiting', 'draft' => 'warn',
        default => '',
    };
@endphp
@if ($alPart === 'ai')
    <section class="mu-only al-root al-ai-head" data-mu-desk="automation-ai" aria-label="AI helpers">
        <div class="al-head">
            <div>
                <p class="al-eyebrow"><x-icon name="sparkles" :size="14" /> <span>Automation</span></p>
                <h2>AI helpers</h2>
                <p>Optional AI that only suggests</p>
            </div>
            <a class="al-capsule" href="{{ route('admin.integrations.index') }}"><x-icon name="plug" :size="15" /><span>AI model settings</span></a>
        </div>
    </section>
    <nav class="mu-only al-pick" aria-label="AI helpers" data-al-pick>
        <button type="button" data-pick="summarise-device"><x-icon name="laptop" :size="16" /><span>Summarize a device</span></button>
        <button type="button" data-pick="explain-patch-run"><x-icon name="package" :size="16" /><span>Explain a patch run</span></button>
        <button type="button" data-pick="explain-run"><x-icon name="history" :size="16" /><span>Explain a workflow run</span></button>
        <button type="button" data-pick="ticket-reply"><x-icon name="ticket" :size="16" /><span>Draft a ticket reply</span></button>
        @if ($can['edit'])<button type="button" data-pick="suggest-workflow"><x-icon name="bot" :size="16" /><span>Suggest a workflow</span></button>@endif
    </nav>
    <script>
        (function () {
            function init() {
            var nav = document.querySelector('[data-al-pick]');
            var box = document.querySelector('[data-al-forms]');
            if (!nav || !box) { return; }
            var forms = box.querySelectorAll('[data-ai-form]');
            var first = nav.querySelector('button');
            function open(key) {
                forms.forEach(function (f) { f.classList.toggle('is-open', f.getAttribute('data-ai-form') === key); });
                nav.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-pick') === key ? 'true' : 'false'); });
            }
            nav.addEventListener('click', function (e) { var b = e.target.closest('button[data-pick]'); if (b) { open(b.getAttribute('data-pick')); } });
            var start = first ? first.getAttribute('data-pick') : null;
            var errorKeys = { device_id: 'summarise-device', patch_run_id: 'explain-patch-run', run_id: 'explain-run', ticket_id: 'ticket-reply', goal: 'suggest-workflow' };
            var bad = document.querySelector('[data-errors]');
            if (bad) { var area = box.querySelector('textarea[name="goal"]'); if (area && area.value) { start = 'suggest-workflow'; } }
            box.setAttribute('data-al-js', '1');
            if (start) { open(start); }
            }
            if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
        })();
    </script>
@elseif ($alPart === 'legacy')
    @php
        $alCan = static fn (string $p): bool => (bool) (auth()->user()?->hasPermission($p));
        $alCurrent = array_values(array_filter([
            $alCan('health.read') ? ['icon' => 'heart-pulse', 'label' => 'Fleet health', 'url' => route('admin.intelligence.health')] : null,
            $alCan('risk.read') ? ['icon' => 'shield-alert', 'label' => 'Risk dashboard', 'url' => route('admin.intelligence.risk')] : null,
            $alCan('incidents.read') ? ['icon' => 'siren', 'label' => 'Incidents', 'url' => route('admin.intelligence.incidents')] : null,
            $alCan('assistant.use') ? ['icon' => 'sparkles', 'label' => 'Assistant', 'url' => route('admin.intelligence.assistant'), 'note' => 'Answers from the same AI model setting as the AI helpers'] : null,
        ]));
        $alLegacy = array_values(array_filter([
            $alCan('remediation.read') ? ['label' => 'Remediation', 'url' => route('admin.intelligence.remediation'), 'chip' => 'legacy'] : null,
            $alCan('remediation.read') ? ['label' => 'Action history', 'url' => route('admin.intelligence.actions'), 'chip' => 'legacy'] : null,
            $alCan('remediation.approve') ? ['label' => 'Approvals (remediation)', 'url' => route('admin.intelligence.approvals'), 'chip' => 'legacy', 'note' => 'Workflow approvals are decided on the run page instead.'] : null,
            $alCan('autonomy.manage') ? ['label' => 'Autonomy', 'url' => route('admin.intelligence.autonomy'), 'chip' => 'legacy, experimental'] : null,
            $alCan('autonomous.read') ? ['label' => 'Autonomous decisions', 'url' => route('admin.intelligence.autonomous.decisions'), 'chip' => 'legacy, experimental'] : null,
            $alCan('autonomous.read') ? ['label' => 'Autonomous policies', 'url' => route('admin.intelligence.autonomous.policies'), 'chip' => 'legacy, experimental'] : null,
            $alCan('autonomous.read') ? ['label' => 'Risk mappings', 'url' => route('admin.intelligence.autonomous.mappings'), 'chip' => 'legacy, experimental'] : null,
            $alCan('autonomous.read') ? ['label' => 'Action catalog', 'url' => route('admin.intelligence.autonomous.catalog'), 'chip' => 'legacy'] : null,
            $alCan('autonomous.read') ? ['label' => 'Simulation', 'url' => route('admin.intelligence.autonomous.simulate'), 'chip' => 'legacy'] : null,
        ]));
    @endphp
    <section class="mu-only al-root" data-mu-desk="automation-legacy" aria-label="Endpoint intelligence and legacy tools">
        <div class="al-head">
            <div>
                <p class="al-eyebrow"><x-icon name="activity" :size="14" /> <span>Automation</span></p>
                <h2>Endpoint intelligence and legacy tools</h2>
                <p>Older AI and remediation pages</p>
            </div>
            <a class="al-capsule" href="{{ route('admin.automation.index') }}"><x-icon name="arrow-left" :size="15" /><span>Back to Automation</span></a>
        </div>
        @if ($alCurrent !== [])
            <p class="al-cap">Endpoint intelligence (current)</p>
            <div class="al-tiles">
                @foreach ($alCurrent as $tile)
                    <a class="al-tile al-glass" href="{{ $tile['url'] }}" style="--i: {{ $loop->index }}">
                        <span class="al-tile__icon"><x-icon :name="$tile['icon']" :size="24" /></span>
                        <strong>{{ $tile['label'] }}</strong>
                        @if (! empty($tile['note']))<small>{{ $tile['note'] }}</small>@endif
                    </a>
                @endforeach
            </div>
        @endif
        @if ($alLegacy !== [])
            <p class="al-cap">Legacy (kept working, no new features)</p>
            <div class="al-shelf al-glass">
                <p class="al-shelf__note"><x-icon name="history" :size="16" /> <span>These overlap with workflows. Their data and routes are unchanged. Prefer a workflow for anything new.</span></p>
                <ul>
                    @foreach ($alLegacy as $row)
                        <li style="--i: {{ $loop->index }}">
                            <a href="{{ $row['url'] }}">
                                <span><strong>{{ $row['label'] }}</strong>@if (! empty($row['note']))<small>{{ $row['note'] }}</small>@endif</span>
                                <span class="al-chip" data-tone="warn"><i></i><span>{{ $row['chip'] }}</span></span>
                                <x-icon name="chevron-right" :size="16" />
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>
@elseif ($alPart === 'flow')
    @php
        $alRegistry = collect($actions ?? []);
        $alIcons = ['bell', 'ticket', 'refresh-cw', 'package', 'shield-check', 'monitor', 'history', 'flag', 'zap', 'user-check', 'play', 'clock', 'sliders-horizontal', 'arrow-up', 'x', 'plus', 'chevron-down'];
        $alL = \App\Support\AutomationLabels::class;
    @endphp
    <section class="mu-only al-flow" data-al-flow data-source="{{ $alSource }}" @if ($alEdit) data-al-edit @endif aria-label="Flow" data-mu-desk="automation-flow">
        <p class="al-cap"><span>Flow</span></p>
        <div class="al-flow__out" data-al-out aria-live="polite"></div>
        @if ($alEdit)
            <div class="al-flow__add al-glass">
                <select data-al-add-select aria-label="Add a step">@foreach ($alRegistry as $key => $action)<option value="{{ $key }}">{{ $action->label() }}</option>@endforeach</select>
                <button type="button" class="al-capsule" data-primary data-al-add><x-icon name="plus" :size="15" /><span>Add a step</span></button>
            </div>
            <p class="al-flow__hint"><span>Changes here are written into the definition box. Save to keep them.</span></p>
        @endif
        <div hidden>
            <span data-al-t="manual">{{ $alL::trigger('manual') }}</span>
            <span data-al-t="schedule">{{ $alL::trigger('schedule') }}</span>
            <span data-al-t="event">{{ $alL::trigger('event') }}</span>
            <span data-al-t="trigger">Trigger</span>
            <span data-al-t="devices">Devices</span>
            <span data-al-t="invalid">The definition is not valid JSON yet. Fix it in the editor and the flow comes back.</span>
            <span data-al-t="nosteps">No steps yet.</span>
            <span data-al-t="up">Move up</span>
            <span data-al-t="down">Move down</span>
            <span data-al-t="remove">Remove step</span>
            <span data-al-t="onerror">On error</span>
            @foreach ($alRegistry as $key => $action)<span data-al-action="{{ $key }}" data-risk="{{ $action->risk() }}">{{ $action->label() }}</span>@endforeach
            @foreach ($alIcons as $icon)<template data-al-icon="{{ $icon }}"><x-icon :name="$icon" :size="18" /></template>@endforeach
        </div>
    </section>
    <script>
        (function () {
            function init() {
            document.querySelectorAll('[data-al-flow]').forEach(function (root) {
                var src = document.querySelector(root.getAttribute('data-source'));
                var out = root.querySelector('[data-al-out]');
                if (!src || !out) { return; }
                var edit = root.hasAttribute('data-al-edit');
                function T(k) { var e = root.querySelector('[data-al-t="' + k + '"]'); return e ? e.textContent.trim() : k; }
                var meta = {};
                root.querySelectorAll('[data-al-action]').forEach(function (e) { meta[e.getAttribute('data-al-action')] = { label: e.textContent.trim(), risk: e.getAttribute('data-risk') }; });
                function icon(n) { var t = root.querySelector('template[data-al-icon="' + n + '"]'); return t ? t.innerHTML : ''; }
                function iconFor(a) {
                    if (a.indexOf('approval') === 0) { return 'user-check'; }
                    if (a === 'notify') { return 'bell'; }
                    if (a.indexOf('ticket') === 0) { return 'ticket'; }
                    if (a.indexOf('patch') === 0) { return 'refresh-cw'; }
                    if (a.indexOf('package') === 0) { return 'package'; }
                    if (a.indexOf('protection') === 0) { return 'shield-check'; }
                    if (a.indexOf('device') === 0 || a.indexOf('find') === 0) { return 'monitor'; }
                    if (a === 'wait') { return 'history'; }
                    if (a === 'end') { return 'flag'; }
                    if (a === 'condition') { return 'sliders-horizontal'; }
                    return 'zap';
                }
                function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
                function read() {
                    var raw = src.tagName === 'TEXTAREA' ? src.value : src.textContent;
                    try { var o = JSON.parse(raw); return o && typeof o === 'object' && !Array.isArray(o) ? o : null; } catch (e) { return null; }
                }
                function write(o) { src.value = JSON.stringify(o, null, 4); src.dispatchEvent(new Event('input', { bubbles: true })); }
                function brief(params) {
                    if (!params || typeof params !== 'object') { return ''; }
                    var parts = [];
                    Object.keys(params).forEach(function (k) {
                        var v = params[k];
                        if (parts.length < 2 && (typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean')) {
                            var s = String(v); parts.push(k + ': ' + (s.length > 52 ? s.slice(0, 51) + '…' : s));
                        }
                    });
                    return parts.join('  ·  ');
                }
                function btn(label, ico, fn, cls) {
                    var b = el('button', 'al-mini' + (cls ? ' ' + cls : '')); b.type = 'button'; b.setAttribute('aria-label', label); b.title = label; b.innerHTML = icon(ico); b.addEventListener('click', fn); return b;
                }
                function render() {
                    var def = read();
                    out.textContent = '';
                    if (!def) { out.appendChild(el('p', 'al-flow__bad al-glass', T('invalid'))); return; }
                    var trig = def.trigger && typeof def.trigger === 'object' ? def.trigger : {};
                    var type = trig.type || 'manual';
                    var tc = el('div', 'al-trigger al-glass');
                    var ti = el('span', 'al-trigger__icon'); ti.innerHTML = icon(type === 'schedule' ? 'clock' : (type === 'event' ? 'zap' : 'play')); tc.appendChild(ti);
                    var tb = el('div', 'al-trigger__body');
                    tb.appendChild(el('small', null, T('trigger')));
                    var tl = root.querySelector('[data-al-t="' + type + '"]'); tb.appendChild(el('strong', null, tl ? tl.textContent.trim() : String(type)));
                    var detail = type === 'schedule' ? trig.cron : (type === 'event' ? trig.event : '');
                    if (detail) { tb.appendChild(el('code', null, String(detail))); }
                    var lim = def.limits && def.limits.max_devices;
                    if (lim) { var chip = el('span', 'al-chip'); chip.appendChild(el('span', null, T('devices'))); chip.appendChild(document.createTextNode(' ')); chip.appendChild(el('b', null, String(lim))); tb.appendChild(chip); }
                    tc.appendChild(tb); out.appendChild(tc);
                    var steps = Array.isArray(def.steps) ? def.steps : [];
                    if (!steps.length) { out.appendChild(el('p', 'al-flow__none', T('nosteps'))); return; }
                    var ol = el('ol', 'al-steps');
                    steps.forEach(function (s, i) {
                        if (!s || typeof s !== 'object') { return; }
                        var action = String(s.action || '');
                        var m = meta[action] || { label: action, risk: '' };
                        var li = el('li', null); li.style.setProperty('--i', i); if (m.risk === 'change') { li.setAttribute('data-risk', 'change'); }
                        li.appendChild(el('b', 'al-steps__n', String(i + 1)));
                        var card = el('div', 'al-step al-glass');
                        var ic = el('span', 'al-step__icon'); ic.innerHTML = icon(iconFor(action)); card.appendChild(ic);
                        var body = el('div', 'al-step__body');
                        body.appendChild(el('strong', null, m.label || action));
                        var sub = el('small', null); sub.appendChild(el('code', null, String(s.id || ''))); sub.appendChild(document.createTextNode(' '));
                        if (m.risk && m.risk !== 'read') { var rc = el('span', 'al-chip' + (m.risk === 'change' ? ' is-warn' : ''), m.risk); sub.appendChild(rc); }
                        if (s.on_error) { var oe = el('span', 'al-chip', T('onerror') + ': ' + s.on_error); sub.appendChild(oe); }
                        body.appendChild(sub);
                        var b = brief(s.params); if (b) { body.appendChild(el('p', null, b)); }
                        card.appendChild(body);
                        if (edit) {
                            var tools = el('div', 'al-step__tools');
                            var up = btn(T('up'), 'arrow-up', function () { move(i, -1); }); up.disabled = i === 0;
                            var dn = btn(T('down'), 'arrow-up', function () { move(i, 1); }, 'is-down'); dn.disabled = i === steps.length - 1;
                            tools.appendChild(up); tools.appendChild(dn); tools.appendChild(btn(T('remove'), 'x', function () { drop(i); }));
                            card.appendChild(tools);
                        }
                        li.appendChild(card); ol.appendChild(li);
                    });
                    out.appendChild(ol);
                }
                function mutate(fn) { var def = read(); if (!def) { return; } if (!Array.isArray(def.steps)) { def.steps = []; } fn(def.steps); write(def); }
                function move(i, d) { mutate(function (st) { var j = i + d; if (j < 0 || j >= st.length) { return; } var t = st[i]; st[i] = st[j]; st[j] = t; }); }
                function drop(i) { mutate(function (st) { st.splice(i, 1); }); }
                var add = root.querySelector('[data-al-add]');
                if (add) {
                    add.addEventListener('click', function () {
                        var sel = root.querySelector('[data-al-add-select]'); if (!sel || !sel.value) { return; }
                        mutate(function (st) {
                            var base = sel.value.replace(/[^a-z0-9]+/gi, '-').toLowerCase(); var id = base; var n = 2;
                            var used = st.map(function (s) { return s && s.id; });
                            while (used.indexOf(id) !== -1) { id = base + '-' + n; n++; }
                            st.push({ id: id, action: sel.value, params: {} });
                        });
                    });
                }
                var timer = null;
                src.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(render, 160); });
                document.querySelectorAll('[data-example-apply]').forEach(function (b) { b.addEventListener('click', function () { setTimeout(render, 20); }); });
                render();
            });
            }
            if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
        })();
    </script>
@elseif ($alPart === 'form')
    <section class="mu-only al-root" data-mu-desk="automation-editor" aria-label="New workflow">
        <div class="al-head">
            <div>
                <p class="al-eyebrow"><x-icon name="bot" :size="14" /> <span>Automation</span></p>
                <h2>New workflow</h2>
                <p>Trigger, conditions and steps</p>
            </div>
            <a class="al-capsule" href="{{ route('admin.automation.index') }}"><x-icon name="arrow-left" :size="15" /><span>Back to workflows</span></a>
        </div>
    </section>
@else
    @php $alTrig = \App\Support\AutomationLabels::trigger($workflow->trigger_type); @endphp
    <section class="mu-only al-root" data-mu-desk="automation-workflow" aria-label="Workflow">
        <div class="al-head">
            <div>
                <p class="al-eyebrow"><x-icon name="bot" :size="14" /> <span>Workflow</span></p>
                <h2 translate="no">{{ $workflow->name }}</h2>
                <div class="al-chips">
                    <span class="al-chip" data-tone="{{ $alTone($workflow->status) }}"><i></i><span>{{ $L::status($workflow->status) }}</span></span>
                    <span class="al-chip"><span>version</span> <b translate="no">{{ $workflow->version }}</b></span>
                    <span class="al-chip"><span>{{ $alTrig }}</span>@if ($workflow->trigger_event)<span>:</span> <span>{{ $L::event($workflow->trigger_event) }}</span>@endif</span>
                </div>
            </div>
            <a class="al-capsule" href="{{ route('admin.automation.index') }}"><x-icon name="arrow-left" :size="15" /><span>All workflows</span></a>
        </div>
    </section>
@endif

@once
<style>
    html[data-ui="modern"] [data-al-classic] { display: none !important; }
    html[data-ui="modern"] .mu-only.al-root { display: grid !important; gap: 14px; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .al-root :is(h2, h3, p, ol, ul) { margin: 0; }
    html[data-ui="modern"] .al-glass { position: relative; isolation: isolate; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); box-shadow: var(--lg-edge), var(--lg-shadow); }
    html[data-ui="modern"] .al-glass::before { content: ""; position: absolute; inset: 0; z-index: -1; border-radius: inherit; background: var(--lg-sheen); pointer-events: none; }
    html[data-ui="modern"] .al-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 14px; animation: al-rise .55s var(--lg-spring) backwards; }
    html[data-ui="modern"] .al-head h2 { font-size: clamp(1.9rem, 1.3rem + 1.8vw, 2.6rem); font-weight: 700; letter-spacing: -.04em; line-height: 1.04; overflow-wrap: anywhere; }
    html[data-ui="modern"] .al-head p:not(.al-eyebrow) { margin-top: 6px; color: var(--lg-text-2); font-size: 15px; }
    html[data-ui="modern"] .al-eyebrow { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 6px; font-size: 12px; font-weight: 600; color: var(--lg-text-3); }
    html[data-ui="modern"] .al-cap { font-size: 12px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); padding: 0 6px; }
    html[data-ui="modern"] .al-capsule { display: inline-flex; align-items: center; gap: 7px; min-height: 36px; padding: 0 15px; border-radius: 999px; border: 1px solid var(--lg-border); background: var(--lg-control); color: var(--lg-text); font: 600 13px/1 var(--lg-font); text-decoration: none; cursor: pointer; transition: transform .25s var(--lg-spring), background .2s ease; }
    html[data-ui="modern"] .al-capsule:hover { background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .al-capsule:active { transform: scale(.97); }
    html[data-ui="modern"] .al-capsule[data-primary] { background: #f5f5f7; color: var(--lg-on-light); border-color: #fff; }
    html[data-ui="modern"] .al-capsule:focus-visible, html[data-ui="modern"] .al-pick button:focus-visible, html[data-ui="modern"] .al-mini:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] .al-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: var(--lg-control); font-size: 12px; font-weight: 600; color: var(--lg-text-2); white-space: nowrap; }
    html[data-ui="modern"] .al-chip b { color: var(--lg-text); }
    html[data-ui="modern"] .al-chip i { width: 7px; height: 7px; border-radius: 50%; background: var(--lg-text-3); }
    html[data-ui="modern"] .al-chip[data-tone="ok"] i { background: var(--lg-ok); }
    html[data-ui="modern"] .al-chip[data-tone="warn"] i, html[data-ui="modern"] .al-chip.is-warn::before { background: var(--lg-warn); }
    html[data-ui="modern"] .al-chip[data-tone="bad"] i { background: var(--lg-bad); }
    html[data-ui="modern"] .al-chip.is-warn::before { content: ""; width: 7px; height: 7px; border-radius: 50%; }
    html[data-ui="modern"] .al-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }

    {{-- AI helpers: assistant console --}}
    html[data-ui="modern"] .al-wrap { display: flex !important; flex-direction: column; gap: 14px; }
    html[data-ui="modern"] .al-wrap > .al-ai-head { order: 0; }
    html[data-ui="modern"] .al-wrap > [data-errors] { order: 1; }
    html[data-ui="modern"] .al-wrap > [data-ai-status] { order: 2; }
    html[data-ui="modern"] .al-wrap > .al-pick { order: 3; }
    html[data-ui="modern"] .al-wrap > [data-al-forms] { order: 4; }
    html[data-ui="modern"] .al-wrap > [data-ai-result] { order: 5; }
    html[data-ui="modern"] [data-ai-status] { position: relative; isolation: isolate; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 4px 16px; align-items: start; padding: 18px 22px; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); box-shadow: var(--lg-edge), var(--lg-shadow); animation: al-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-ai-status] > :not(.al-orb) { grid-column: 2; }
    html[data-ui="modern"] [data-ai-status] .al-orb { grid-column: 1; grid-row: 1 / span 4; }
    html[data-ui="modern"] .mu-only.al-orb { display: grid !important; place-items: center; width: 52px; height: 52px; border-radius: 50%; background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge); }
    html[data-ui="modern"] .al-orb[data-mode="ai"] { border-color: var(--lg-ok); animation: al-pulse 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .al-pick { display: flex !important; flex-wrap: wrap; gap: 4px; width: max-content; max-width: 100%; padding: 4px; border-radius: 22px; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: al-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] .al-pick button { display: inline-flex; align-items: center; gap: 7px; padding: 8px 16px; border-radius: 999px; border: 0; background: transparent; color: var(--lg-text-2); font: 600 13.5px var(--lg-font); cursor: pointer; transition: background .3s var(--lg-spring), color .2s ease, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .al-pick button:hover { color: var(--lg-text); }
    html[data-ui="modern"] .al-pick button:active { transform: scale(.96); }
    html[data-ui="modern"] .al-pick button[aria-pressed="true"] { background: #f5f5f7; color: var(--lg-on-light); box-shadow: 0 4px 14px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] [data-al-forms] { display: block !important; }
    html[data-ui="modern"] [data-al-forms][data-al-js] > form:not(.is-open) { display: none; }
    html[data-ui="modern"] [data-al-forms] > form { grid-column: auto; }
    html[data-ui="modern"] [data-al-forms] > form.is-open { animation: al-rise .4s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-al-forms] .ds-card { border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] [data-al-forms] .ds-card__body { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 12px; }
    html[data-ui="modern"] [data-al-forms] .ds-card__body > .ds-select { flex: 1 1 280px; width: auto; min-height: 46px; border-radius: 999px; }
    html[data-ui="modern"] [data-al-forms] .ds-card__body > .ds-textarea { flex: 1 1 100%; border-radius: var(--lg-r-md); min-height: 96px; }
    html[data-ui="modern"] [data-al-forms] .ds-card__body > .ds-help { flex: 1 1 100%; }
    html[data-ui="modern"] [data-al-forms] .ds-card__body > .ds-btn { margin-top: 0; min-height: 46px; padding-inline: 26px; }
    html[data-ui="modern"] [data-ai-result] { border-radius: var(--lg-r-xl); border-top-left-radius: 8px; animation: al-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] [data-ai-result] [data-ai-answer] { font-size: 15.5px; line-height: 1.6; max-width: 76ch; color: var(--lg-text); }
    html[data-ui="modern"] [data-ai-result] p.text-xs { color: var(--lg-text-3) !important; letter-spacing: .06em; }

    {{-- Legacy: tiles and an archive shelf --}}
    html[data-ui="modern"] .al-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px; }
    html[data-ui="modern"] .al-tile { display: grid; gap: 8px; align-content: start; padding: 20px; color: inherit; text-decoration: none; transition: transform .35s var(--lg-spring); animation: al-rise .5s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 60ms); }
    html[data-ui="modern"] .al-tile:hover { transform: translateY(-4px); }
    html[data-ui="modern"] .al-tile:active { transform: scale(.97); }
    html[data-ui="modern"] .al-tile:focus-visible { outline: 2px solid #fff; outline-offset: 3px; }
    html[data-ui="modern"] .al-tile__icon { display: grid; place-items: center; width: 48px; height: 48px; border-radius: 16px; background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .al-tile strong { font-size: 17px; font-weight: 650; letter-spacing: -.02em; }
    html[data-ui="modern"] .al-tile small { color: var(--lg-text-2); font-size: 13px; line-height: 1.4; }
    html[data-ui="modern"] .al-shelf { border-style: dashed; border-color: rgba(255, 255, 255, .32); padding: 6px 0; animation: al-rise .5s var(--lg-spring) .1s backwards; }
    html[data-ui="modern"] .al-shelf__note { display: flex; gap: 8px; align-items: flex-start; padding: 12px 20px 10px; color: var(--lg-text-2); font-size: 13.5px; }
    html[data-ui="modern"] .al-shelf ul { list-style: none; padding: 0; }
    html[data-ui="modern"] .al-shelf li { animation: al-rise .4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 30ms + 150ms); }
    html[data-ui="modern"] .al-shelf li + li a { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .al-shelf a { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; gap: 12px; align-items: center; padding: 12px 20px; color: inherit; text-decoration: none; transition: background .2s ease; }
    html[data-ui="modern"] .al-shelf a:hover { background: rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .al-shelf a:focus-visible { outline: 2px solid #fff; outline-offset: -3px; }
    html[data-ui="modern"] .al-shelf strong { display: block; font-size: 15px; font-weight: 600; }
    html[data-ui="modern"] .al-shelf small { display: block; margin-top: 2px; color: var(--lg-text-2); font-size: 12.5px; }

    {{-- Shortcuts-style flow --}}
    html[data-ui="modern"] .mu-only.al-flow { display: grid !important; gap: 10px; align-content: start; color: var(--lg-text); font-family: var(--lg-font); }
    html[data-ui="modern"] .al-flow :is(p, ol) { margin: 0; }
    html[data-ui="modern"] .al-flow, html[data-ui="modern"] .al-flow__out > *, html[data-ui="modern"] .al-flow__add { min-width: 0; max-width: 100%; box-sizing: border-box; }
    html[data-ui="modern"] .al-flow__out { display: grid; gap: 10px; }
    html[data-ui="modern"] .al-trigger { display: flex; align-items: center; gap: 14px; padding: 16px 18px; border-radius: var(--lg-r-xl); animation: al-rise .45s var(--lg-spring) backwards; }
    html[data-ui="modern"] .al-trigger__icon, html[data-ui="modern"] .al-step__icon { display: grid; place-items: center; flex: none; width: 42px; height: 42px; border-radius: 14px; background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] .al-trigger__icon { background: #f5f5f7; color: var(--lg-on-light); border-color: #fff; }
    html[data-ui="modern"] .al-trigger__body { display: grid; gap: 3px; min-width: 0; justify-items: start; }
    html[data-ui="modern"] .al-trigger__body small { font-size: 11.5px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .al-trigger__body strong { font-size: 16px; font-weight: 650; letter-spacing: -.015em; }
    html[data-ui="modern"] .al-flow code { font: 12.5px ui-monospace, "SF Mono", "Cascadia Mono", Consolas, monospace; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .al-steps { list-style: none; padding: 0; display: grid; gap: 10px; }
    html[data-ui="modern"] .al-steps > li { position: relative; display: grid; grid-template-columns: 30px minmax(0, 1fr); gap: 10px; align-items: start; animation: al-rise .45s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 45ms + 60ms); }
    html[data-ui="modern"] .al-steps > li::before { content: ""; position: absolute; left: 14px; top: -12px; height: 18px; width: 2px; background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .al-steps > li::after { content: ""; position: absolute; left: 14px; top: 36px; bottom: -12px; width: 2px; background: rgba(255, 255, 255, .26); }
    html[data-ui="modern"] .al-steps > li:last-child::after { display: none; }
    html[data-ui="modern"] .al-steps__n { display: grid; place-items: center; width: 30px; height: 30px; margin-top: 12px; border-radius: 50%; background: rgba(40, 40, 46, .9); border: 2px solid var(--lg-border); font-size: 12px; font-weight: 700; }
    html[data-ui="modern"] .al-steps > li[data-risk="change"] .al-steps__n { border-color: var(--lg-warn); }
    html[data-ui="modern"] .al-step { display: flex; align-items: flex-start; gap: 12px; padding: 12px 14px; min-width: 0; }
    html[data-ui="modern"] .al-step__body { flex: 1 1 auto; display: grid; gap: 3px; min-width: 0; }
    html[data-ui="modern"] .al-step__body strong { font-size: 15px; font-weight: 650; letter-spacing: -.01em; }
    html[data-ui="modern"] .al-step__body small { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
    html[data-ui="modern"] .al-step__body p { font-size: 12.5px; color: var(--lg-text-2); overflow-wrap: anywhere; }
    html[data-ui="modern"] .al-step__tools { display: flex; flex: none; gap: 2px; }
    html[data-ui="modern"] .al-mini { display: grid; place-items: center; width: 30px; height: 30px; border: 0; border-radius: 50%; background: transparent; color: var(--lg-text-2); cursor: pointer; transition: background .2s ease, transform .25s var(--lg-spring), opacity .2s ease; }
    html[data-ui="modern"] .al-mini:hover:not(:disabled) { background: var(--lg-control); color: var(--lg-text); }
    html[data-ui="modern"] .al-mini:active:not(:disabled) { transform: scale(.9); }
    html[data-ui="modern"] .al-mini:disabled { opacity: .3; cursor: default; }
    html[data-ui="modern"] .al-mini.is-down svg { transform: rotate(180deg); }
    html[data-ui="modern"] .al-mini svg { width: 16px; height: 16px; }
    html[data-ui="modern"] .al-flow__add { display: flex; flex-wrap: wrap; gap: 8px; padding: 10px; border-radius: 999px; align-items: center; }
    html[data-ui="modern"] .al-flow__add select { flex: 1 1 160px; min-width: 0; min-height: 36px; border-radius: 999px; }
    html[data-ui="modern"] .al-flow__hint, html[data-ui="modern"] .al-flow__none { padding: 0 8px; color: var(--lg-text-3); font-size: 12.5px; }
    html[data-ui="modern"] .al-flow__bad { padding: 16px 18px; color: var(--lg-text-2); font-size: 14px; border-color: var(--lg-warn); }

    {{-- New workflow page --}}
    html[data-ui="modern"] .al-editor { grid-template-columns: minmax(0, 1fr) minmax(300px, 420px) !important; align-items: start; gap: 18px !important; }
    html[data-ui="modern"] .al-editor > form { grid-column: 1; grid-row: 1 / span 2; }
    html[data-ui="modern"] .al-editor > .al-flow { grid-column: 2; grid-row: 1; }
    html[data-ui="modern"] .al-editor > [data-action-reference] { grid-column: 2; grid-row: 2; position: static; }
    html[data-ui="modern"] .al-editor form [data-example-picker] .ds-select { border-radius: 999px; }
    html[data-ui="modern"] .al-editor form [data-workflow-definition] { min-height: 22rem; }

    {{-- One workflow: recipe card --}}
    html[data-ui="modern"] .al-split { display: grid !important; grid-template-columns: minmax(0, 1fr) minmax(280px, 360px); gap: 18px; align-items: start; }
    html[data-ui="modern"] .al-main { display: grid !important; gap: 14px; min-width: 0; }
    html[data-ui="modern"] .al-side { display: grid !important; gap: 10px; position: sticky; top: 12px; min-width: 0; }
    html[data-ui="modern"] [data-workflow-state].ds-hero { border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] [data-workflow-state] [data-target-preview] { border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .2) !important; border-color: var(--lg-sep) !important; }
    html[data-ui="modern"] [data-workflow-state] form { gap: 8px; }
    html[data-ui="modern"] [data-workflow-state] .ds-select { border-radius: 999px; }
    html[data-ui="modern"] [data-workflow-danger] { border-radius: var(--lg-r-xl); border-color: rgba(251, 113, 133, .45) !important; }
    html[data-ui="modern"] .al-runs { list-style: none; padding: 6px 0; overflow: hidden; }
    html[data-ui="modern"] .al-runs li { position: relative; animation: al-rise .4s var(--lg-spring) backwards; animation-delay: calc(var(--i, 0) * 28ms); }
    html[data-ui="modern"] .al-runs li::before { content: ""; position: absolute; left: 24px; top: 0; bottom: 0; width: 2px; background: rgba(255, 255, 255, .14); }
    html[data-ui="modern"] .al-runs li:first-child::before { top: 50%; }
    html[data-ui="modern"] .al-runs li:last-child::before { bottom: 50%; }
    html[data-ui="modern"] .al-runs li:only-child::before { display: none; }
    html[data-ui="modern"] .al-runs li > i { position: absolute; z-index: 1; left: 18px; top: 50%; width: 14px; height: 14px; margin-top: -7px; border-radius: 50%; background: rgba(255, 255, 255, .5); box-shadow: 0 0 0 4px rgba(0, 0, 0, .25); }
    html[data-ui="modern"] .al-runs li[data-tone="ok"] > i { background: var(--lg-ok); }
    html[data-ui="modern"] .al-runs li[data-tone="warn"] > i { background: var(--lg-warn); }
    html[data-ui="modern"] .al-runs li[data-tone="bad"] > i { background: var(--lg-bad); }
    html[data-ui="modern"] .al-runs li[data-dry] > i { background: transparent; border: 2px dashed rgba(255, 255, 255, .7); }
    html[data-ui="modern"] .al-runs a { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 2px 10px; align-items: center; padding: 11px 16px 11px 50px; color: inherit; text-decoration: none; transition: background .2s ease; }
    html[data-ui="modern"] .al-runs a:hover { background: rgba(255, 255, 255, .09); }
    html[data-ui="modern"] .al-runs a:focus-visible { outline: 2px solid #fff; outline-offset: -3px; }
    html[data-ui="modern"] .al-runs strong { font-size: 14px; font-weight: 650; }
    html[data-ui="modern"] .al-runs small { grid-column: 1; color: var(--lg-text-2); font-size: 12.5px; }
    html[data-ui="modern"] .al-runs .al-chip { grid-column: 2; grid-row: 1 / span 2; }
    html[data-ui="modern"] .al-empty { display: grid; justify-items: center; gap: 6px; padding: 26px 18px; text-align: center; color: var(--lg-text-2); font-size: 14px; }
    html[data-ui="modern"] .al-empty h3 { font-size: 17px; color: var(--lg-text); }

    @keyframes al-rise { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: none; } }
    @keyframes al-pulse { 0%, 100% { box-shadow: var(--lg-edge), 0 0 0 0 rgba(52, 211, 153, .35); } 50% { box-shadow: var(--lg-edge), 0 0 0 9px rgba(52, 211, 153, 0); } }
    @media (max-width: 1000px) {
        html[data-ui="modern"] .al-editor { grid-template-columns: minmax(0, 1fr) !important; }
        html[data-ui="modern"] .al-editor > form, html[data-ui="modern"] .al-editor > .al-flow, html[data-ui="modern"] .al-editor > [data-action-reference] { grid-column: 1; grid-row: auto; }
        html[data-ui="modern"] .al-editor > .al-flow { order: -1; }
        html[data-ui="modern"] .al-split { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .al-side { position: static; }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .al-pick { border-radius: 24px; width: 100%; }
        html[data-ui="modern"] .al-pick button { flex: 1 1 calc(50% - 4px); justify-content: center; }
        html[data-ui="modern"] .al-flow__add { border-radius: 24px; }
        html[data-ui="modern"] .al-flow__add select { flex: 1 1 100%; width: 100%; text-overflow: ellipsis; }
        html[data-ui="modern"] .al-flow__add .al-capsule { flex: 1 1 100%; justify-content: center; }
        html[data-ui="modern"] [data-ai-status] { padding: 14px; }
        html[data-ui="modern"] .al-step { flex-wrap: wrap; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.al-head, .al-tile, .al-shelf, .al-shelf li, .al-trigger, .al-steps > li, .al-runs li, .al-pick, [data-ai-status], [data-ai-result], .al-orb, [data-al-forms] > form.is-open) { animation: none !important; }
        html[data-ui="modern"] :is(.al-capsule, .al-tile, .al-mini, .al-pick button) { transition: none; }
    }
</style>
@endonce

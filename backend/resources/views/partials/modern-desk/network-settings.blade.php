{{--
    Modern view, Network > Settings: a settings app. A title, then a split view: a menu on the left (SNMP credentials, vendor names, integrations, each
    with its count and a lit dot while it is set up) and one settings pane on the right. The panes are the classic sheets (same routes, same field names,
    secrets are never shown again); the credential form is an inset grouped list (label left, field right). Without scripts all panes stay visible.
    Included by admin/network/settings.blade.php; reads $credentials, $ouiCount, $integrations, $shown. Modern view only (.mu-only).
--}}
@php
    $ntsItems = [
        ['key' => 'snmp', 'icon' => 'key-round', 'label' => 'SNMP credentials', 'count' => $credentials->count(), 'on' => $credentials->isNotEmpty()],
        ['key' => 'oui', 'icon' => 'database', 'label' => 'Vendor names (MAC address list)', 'count' => $ouiCount, 'on' => $ouiCount > 0],
        ['key' => 'integrations', 'icon' => 'plug', 'label' => 'Integrations', 'count' => $integrations->count(), 'on' => $integrations->where('enabled', true)->isNotEmpty()],
    ];
    $ntsStart = ($shown ?? false) ? 'integrations' : ($errors->has('oui_file') ? 'oui' : 'snmp');
@endphp
<section class="mu-only nt-root nts-head" data-mu-desk="network-settings" aria-label="Network settings">
    <div class="nt-head">
        <div>
            <p class="nt-eyebrow"><x-icon name="settings" :size="14" /> <span>Network</span></p>
            <h2>Network settings</h2>
            <p>SNMP, vendors and integrations</p>
        </div>
    </div>
</section>
<nav class="mu-only nts-menu nt-glass" aria-label="Network settings" data-nts-menu data-start="{{ $ntsStart }}">
    @foreach ($ntsItems as $item)
        <button type="button" data-nts-pick="{{ $item['key'] }}" style="--i: {{ $loop->index }}">
            <span class="nts-menu__icon"><x-icon :name="$item['icon']" :size="18" /></span>
            <span class="nts-menu__label">{{ $item['label'] }}</span>
            <i class="nts-menu__dot" @if ($item['on']) data-on @endif aria-hidden="true"></i>
            <b translate="no">{{ number_format($item['count']) }}</b>
        </button>
    @endforeach
</nav>
<script>
    (function () {
        function init() {
            var menu = document.querySelector('[data-nts-menu]');
            var panes = document.querySelectorAll('[data-nts-pane]');
            if (!menu || !panes.length) { return; }
            function open(key) {
                panes.forEach(function (p) { p.classList.toggle('is-open', p.getAttribute('data-nts-pane') === key); });
                menu.querySelectorAll('button').forEach(function (b) { var on = b.getAttribute('data-nts-pick') === key; b.setAttribute('aria-pressed', on ? 'true' : 'false'); });
            }
            menu.addEventListener('click', function (e) { var b = e.target.closest('button[data-nts-pick]'); if (b) { open(b.getAttribute('data-nts-pick')); } });
            document.documentElement.setAttribute('data-nts-js', '1');
            open(menu.getAttribute('data-start') || 'snmp');
        }
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
    })();
</script>
<style>
    html[data-ui="modern"] .nts-split { display: grid !important; grid-template-columns: 250px minmax(0, 1fr); gap: 16px 22px; align-items: start; }
    html[data-ui="modern"] .nts-split > .nts-head { grid-column: 1 / -1; }
    html[data-ui="modern"] .nts-panes { display: grid !important; gap: 14px; min-width: 0; }
    html[data-ui="modern"] .mu-only.nts-menu { display: grid !important; gap: 2px; padding: 8px; position: sticky; top: 12px; border-radius: var(--lg-r-xl); font-family: var(--lg-font); animation: nt-rise .5s var(--lg-spring) backwards; }
    html[data-ui="modern"] .nts-menu button { display: grid; grid-template-columns: 34px minmax(0, 1fr) auto auto; gap: 10px; align-items: center; width: 100%; padding: 10px 12px; border: 0; border-radius: 16px; background: transparent; color: var(--lg-text-2); font: 600 14px/1.25 var(--lg-font); text-align: left; cursor: pointer; transition: background .25s var(--lg-spring), color .2s ease, transform .25s var(--lg-spring); }
    html[data-ui="modern"] .nts-menu button:hover { color: var(--lg-text); background: rgba(255, 255, 255, .08); }
    html[data-ui="modern"] .nts-menu button:active { transform: scale(.97); }
    html[data-ui="modern"] .nts-menu button:focus-visible { outline: 2px solid #fff; outline-offset: -2px; }
    html[data-ui="modern"] .nts-menu button[aria-pressed="true"] { background: #f5f5f7; color: var(--lg-on-light); box-shadow: 0 4px 16px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .nts-menu__icon { display: grid; place-items: center; width: 34px; height: 34px; border-radius: 11px; background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-text); }
    html[data-ui="modern"] .nts-menu button[aria-pressed="true"] .nts-menu__icon { background: rgba(0, 0, 0, .08); border-color: rgba(0, 0, 0, .1); color: var(--lg-on-light); }
    html[data-ui="modern"] .nts-menu__dot { width: 8px; height: 8px; border-radius: 50%; background: var(--lg-warn); }
    html[data-ui="modern"] .nts-menu__dot[data-on] { background: var(--lg-ok); }
    html[data-ui="modern"] .nts-menu b { font-size: 12px; font-weight: 700; font-variant-numeric: tabular-nums; opacity: .75; }

    html[data-ui="modern"][data-nts-js] .nts-panes > [data-nts-pane]:not(.is-open) { display: none; }
    html[data-ui="modern"] [data-nts-pane].is-open { animation: nt-rise .4s var(--lg-spring) backwards; }
    html[data-ui="modern"] .nts-pane { padding: 22px 24px !important; display: grid; gap: 10px; }
    html[data-ui="modern"] .nts-pane > h3 { font-size: 22px !important; letter-spacing: -.03em !important; }
    html[data-ui="modern"] .nts-pane > p { max-width: 74ch; line-height: 1.5; color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .nts-pane > * { margin-top: 0 !important; }
    html[data-ui="modern"] .nts-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 14px; padding: 11px 16px; border-radius: 14px; background: rgba(0, 0, 0, .2); font-size: 14px; }
    html[data-ui="modern"] .nts-row .ds-btn { min-height: 32px; }

    html[data-ui="modern"] .nts-pane [data-credential-form] { display: block; padding: 0; border-radius: var(--lg-r-lg); background: rgba(0, 0, 0, .2); overflow: hidden; }
    html[data-ui="modern"] .nts-pane [data-credential-form] > .ds-field { display: grid; grid-template-columns: minmax(130px, 38%) minmax(0, 1fr); gap: 2px 16px; align-items: center; padding: 8px 18px; margin: 0; }
    html[data-ui="modern"] .nts-pane [data-credential-form] > .ds-field + .ds-field, html[data-ui="modern"] .nts-pane [data-credential-form] > div + div { box-shadow: inset 0 1px 0 var(--lg-sep); }
    html[data-ui="modern"] .nts-pane [data-credential-form] .ds-label { margin: 0; font-size: 14px; font-weight: 600; color: var(--lg-text); }
    html[data-ui="modern"] .nts-pane [data-credential-form] :is(.ds-input, .ds-select) { background: transparent !important; border-color: transparent !important; box-shadow: none !important; text-align: right; padding-right: 4px; }
    html[data-ui="modern"] .nts-pane [data-credential-form] .ds-select { text-align-last: right; }
    html[data-ui="modern"] .nts-pane [data-credential-form] :is(.ds-input, .ds-select):focus { background: rgba(255, 255, 255, .08) !important; border-color: var(--lg-border) !important; }
    html[data-ui="modern"] .nts-pane [data-credential-form] [data-field-error] { grid-column: 2; }
    html[data-ui="modern"] .nts-pane [data-credential-form] > div:last-child { padding: 14px 18px; background: rgba(255, 255, 255, .04); }
    html[data-ui="modern"] .nts-pane table { width: 100%; }
    @media (max-width: 860px) {
        html[data-ui="modern"] .nts-split { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-only.nts-menu { position: static; grid-auto-flow: column; grid-auto-columns: 1fr; overflow-x: auto; }
        html[data-ui="modern"] .nts-menu button { grid-template-columns: auto minmax(0, 1fr); white-space: nowrap; }
        html[data-ui="modern"] .nts-menu button .nts-menu__dot, html[data-ui="modern"] .nts-menu button b { display: none; }
    }
    @media (max-width: 560px) {
        html[data-ui="modern"] .nts-pane [data-credential-form] > .ds-field { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .nts-pane [data-credential-form] :is(.ds-input, .ds-select) { text-align: left; text-align-last: left; padding-left: 4px; }
        html[data-ui="modern"] .nts-pane [data-credential-form] [data-field-error] { grid-column: 1; }
        html[data-ui="modern"] .nts-pane { padding: 16px !important; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] :is(.nts-menu, [data-nts-pane].is-open) { animation: none !important; }
        html[data-ui="modern"] .nts-menu button { transition: none; }
    }
</style>

{{--
    Modern view: a slide-in sheet for a classic form card (the card marked data-ops-compose). Buttons with data-ops-compose-open open it,
    data-ops-compose-close (the scrim, the Close button, Escape) shut it. The form inside is untouched. Pass $opsSheetOpen = true to start open
    (after a refused save). Used by the Patch runs page (Jobs has its own copy of the same pattern).
--}}
<button type="button" class="ops-scrim" data-ops-compose-close aria-label="{{ \App\Support\Admin\UiText::t('Close') }}" tabindex="-1"></button>
<script>
    (function () {
        var sheet = document.querySelector('[data-ops-compose]');
        function setOpen(on) {
            document.documentElement.toggleAttribute('data-ops-sheet', on);
            if (sheet) { sheet.setAttribute('aria-hidden', on ? 'false' : 'true'); if ('inert' in sheet) sheet.inert = !on; }
            if (on && sheet) { sheet.scrollTop = 0; var f = sheet.querySelector('select, input:not([type=hidden]), textarea'); if (f) setTimeout(function () { f.focus({ preventScroll: true }); }, 250); }
        }
        document.addEventListener('click', function (e) {
            if (e.target.closest('[data-ops-compose-open]')) { setOpen(true); }
            else if (e.target.closest('[data-ops-compose-close]')) { setOpen(false); }
        });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
        setOpen({{ ! empty($opsSheetOpen) ? 'true' : 'false' }});
    })();
</script>
<style>
    html[data-ui="modern"] .ops-scrim { position: fixed; inset: 0; z-index: 65; border: 0; padding: 0; background: rgba(0, 0, 0, .45); opacity: 0; pointer-events: none; transition: opacity .35s var(--lg-spring); -webkit-backdrop-filter: blur(3px); backdrop-filter: blur(3px); }
    html[data-ui="modern"][data-ops-sheet] .ops-scrim { opacity: 1; pointer-events: auto; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell section.ds-card[data-ops-compose] { position: fixed !important; z-index: 70; top: 108px; right: 24px; bottom: 24px; width: min(560px, calc(100vw - 48px)); margin: 0 !important; overflow-y: auto; overscroll-behavior: contain; border-radius: var(--lg-r-xl) !important; background: var(--lg-sheen), var(--lg-fill), rgba(14, 14, 18, .9) !important; -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border) !important; box-shadow: var(--lg-edge), 0 30px 80px rgba(0, 0, 0, .55) !important; transform: translateX(calc(100% + 40px)); visibility: hidden; transition: transform .5s var(--lg-spring), visibility 0s linear .5s; }
    html[data-ui="modern"][data-theme][data-ops-sheet] body.admin-layout-shell section.ds-card[data-ops-compose] { transform: none; visibility: visible; transition: transform .5s var(--lg-spring), visibility 0s; }
    html[data-ui="modern"] .ops-sheet-head { display: flex !important; align-items: center; justify-content: space-between; gap: 10px; position: sticky; top: 0; z-index: 2; margin: -4px -4px 8px; padding: 6px 4px; font-size: 1.1rem; }
    html[data-ui="modern"][data-theme] body.admin-layout-shell [data-ops-compose] > .ds-card__header { display: none; }
</style>

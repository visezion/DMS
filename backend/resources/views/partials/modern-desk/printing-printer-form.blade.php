{{--
    Modern view, Printing > Add or edit a printer: "The setup sheet". The form becomes a sheet with a printer nameplate on top (the name you type appears on the
    printer front, the lamp shows turned on / off), a three-way capsule that picks the kind (it drives the real Kind select, so the page script, the field
    names and the validation stay exactly the same), the groups of fields as glass sheets, a receipt column on the right that always shows what the PC will
    receive (the classic preview box, kept as it is), and a dock with Save at the bottom. Included as the first child of the printer form.
    Needs $printer, $editing and $kind from admin/printing/printers/form.blade.php.
--}}
@include('partials.modern-desk.printing-kit')
<div class="mu-only pk-plate mu-lg" data-pk-plate>
    <div class="pk-plate__top">
        <span class="pk-printer" aria-hidden="true"><i></i><b></b></span>
        <div class="pk-plate__id">
            <p class="pk-plate__cap">{{ $editing ? 'Edit printer' : 'Add a printer' }}</p>
            <p class="pk-plate__name"><span data-pk-plate-name translate="no">{{ old('name', $printer->name ?? '') }}</span><span data-pk-plate-empty class="pk-plate__empty" @if (old('name', $printer->name ?? '') !== '') hidden @endif>Name</span></p>
        </div>
        <span class="pk-chip" data-pk-plate-lamp><span class="pk-led {{ (bool) old('enabled', $printer->enabled ?? true) ? 'pk-led--ok' : '' }}" aria-hidden="true"></span><span data-pk-lamp-on @if (! (bool) old('enabled', $printer->enabled ?? true)) hidden @endif>Turned on</span><span data-pk-lamp-off @if ((bool) old('enabled', $printer->enabled ?? true)) hidden @endif>Turned off</span></span>
    </div>
    <div class="pk-kinds" role="radiogroup" aria-label="Kind">
        @foreach (['ipp' => 'IPP printer', 'smb' => 'Shared printer', 'tcpip' => 'Direct TCP/IP printer'] as $pkKey => $pkLabel)
            <button type="button" role="radio" class="pk-kind" data-pk-kind="{{ $pkKey }}" aria-checked="{{ $kind === $pkKey ? 'true' : 'false' }}">{{ $pkLabel }}</button>
        @endforeach
    </div>
</div>
<script>
    function pkInit() {
        var form = document.querySelector('[data-printer-form]');
        if (!form) { return; }
        var sel = form.querySelector('select[data-kind]');
        var btns = form.querySelectorAll('[data-pk-kind]');
        var name = form.querySelector('input[name="name"]');
        var nameEl = form.querySelector('[data-pk-plate-name]');
        var emptyEl = form.querySelector('[data-pk-plate-empty]');
        var enabled = form.querySelector('input[type="checkbox"][name="enabled"]');
        var led = form.querySelector('[data-pk-plate-lamp] .pk-led');
        var on = form.querySelector('[data-pk-lamp-on]');
        var off = form.querySelector('[data-pk-lamp-off]');
        function kinds() { btns.forEach(function (b) { b.setAttribute('aria-checked', b.getAttribute('data-pk-kind') === sel.value ? 'true' : 'false'); }); }
        function plate() {
            var v = name ? name.value.trim() : '';
            if (nameEl) { nameEl.textContent = v; }
            if (emptyEl) { emptyEl.hidden = v !== ''; }
            var e = enabled ? enabled.checked : true;
            if (led) { led.classList.toggle('pk-led--ok', e); }
            if (on) { on.hidden = !e; }
            if (off) { off.hidden = e; }
        }
        btns.forEach(function (b) {
            b.addEventListener('click', function () { sel.value = b.getAttribute('data-pk-kind'); sel.dispatchEvent(new Event('change', { bubbles: true })); kinds(); });
        });
        if (sel) { sel.addEventListener('change', kinds); }
        form.addEventListener('input', plate);
        form.addEventListener('change', plate);
        kinds(); plate();
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', pkInit); } else { pkInit(); }
</script>
<style>
html[data-ui="modern"] [data-printer-form] { grid-template-columns: minmax(0, 1fr) minmax(250px, 330px); gap: 14px 18px; align-items: start; font-family: var(--lg-font); }
html[data-ui="modern"] [data-printer-form] > * { grid-column: 1 !important; min-width: 0; }
html[data-ui="modern"] [data-printer-form] > [data-printer-preview] { grid-column: 2 !important; grid-row: 1 / span 7; position: sticky; top: 14px; align-self: start; }
html[data-ui="modern"] [data-printer-form] [data-pk-kind-field] { display: none; }
/* the page section around the form is not a second card: the sheets inside are the cards */
html[data-ui="modern"] [data-printing-page] section.ds-card:has(> [data-printer-form]) { background: none; border: 0; box-shadow: none; padding: 0 !important; -webkit-backdrop-filter: none; backdrop-filter: none; overflow: visible; }
html[data-ui="modern"] [data-printing-page] section.ds-card:has(> [data-printer-form])::before { display: none; }

html[data-ui="modern"] .pk-plate { padding: 18px 20px; border-radius: var(--lg-r-xl); display: grid; gap: 16px; }
html[data-ui="modern"] .pk-plate__top { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
html[data-ui="modern"] .pk-printer { position: relative; flex: none; width: 64px; height: 50px; border-radius: 12px 12px 8px 8px; background: linear-gradient(#f4f4f5, #a1a1aa); box-shadow: 0 8px 20px rgba(0, 0, 0, .35), inset 0 1px 0 rgba(255, 255, 255, .8); }
html[data-ui="modern"] .pk-printer i { position: absolute; left: 10px; right: 10px; top: -14px; height: 18px; border-radius: 4px 4px 0 0; background: rgba(255, 255, 255, .85); box-shadow: 0 2px 6px rgba(0, 0, 0, .25); }
html[data-ui="modern"] .pk-printer b { position: absolute; left: 8px; right: 8px; bottom: 9px; height: 8px; border-radius: 4px; background: rgba(14, 14, 18, .85); }
html[data-ui="modern"] .pk-plate__id { flex: 1; min-width: 0; }
html[data-ui="modern"] .pk-plate__cap { margin: 0; font: 600 11.5px/1.2 var(--lg-font); letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); }
html[data-ui="modern"] .pk-plate__name { margin: 3px 0 0; font: 700 clamp(22px, 3vw, 30px)/1.15 var(--lg-font); letter-spacing: -.03em; overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-plate__empty { color: var(--lg-text-3); font-weight: 600; font-size: .72em; letter-spacing: -.01em; }
html[data-ui="modern"] .pk-kinds { display: flex; flex-wrap: wrap; gap: 2px; padding: 3px; border-radius: 999px; background: rgba(0, 0, 0, .28); border: 1px solid rgba(255, 255, 255, .1); width: fit-content; max-width: 100%; }
html[data-ui="modern"] .pk-kind { all: unset; box-sizing: border-box; cursor: pointer; padding: 8px 16px; border-radius: 999px; font: 600 13px/1.2 var(--lg-font); color: var(--lg-text-2); transition: background .3s var(--lg-spring), color .2s, transform .25s var(--lg-spring); }
html[data-ui="modern"] .pk-kind:hover { color: var(--lg-text); }
html[data-ui="modern"] .pk-kind:active { transform: scale(.97); }
html[data-ui="modern"] .pk-kind:focus-visible { outline: 2px solid #f4f4f5; outline-offset: 2px; }
html[data-ui="modern"] .pk-kind[aria-checked="true"] { background: #f5f5f7; color: #0b0b0f; box-shadow: 0 2px 8px rgba(0, 0, 0, .3); }

/* the groups of fields are glass sheets */
html[data-ui="modern"] [data-printer-form] > fieldset[data-kind-section] { border: 1px solid var(--lg-border); border-radius: var(--lg-r-xl); padding: 16px 18px 18px; background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); box-shadow: var(--lg-shadow); gap: 12px 14px; }
html[data-ui="modern"] [data-printer-form] > fieldset legend { padding: 0 8px; font: 600 11.5px/1.2 var(--lg-font); letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); }
html[data-ui="modern"] [data-printer-form] label { font: 600 12px/1.3 var(--lg-font); color: var(--lg-text-2); }
html[data-ui="modern"] [data-printer-form] label > :is(input:not([type="checkbox"]):not([type="hidden"]), select) { margin-top: 6px; }
html[data-ui="modern"] [data-printer-form] label .text-slate-500, html[data-ui="modern"] [data-printer-form] p.text-slate-600 { font: 400 12px/1.45 var(--lg-font); color: var(--lg-text-3) !important; }
html[data-ui="modern"] [data-printer-form] :is(.text-amber-800) { color: var(--lg-warn) !important; }
html[data-ui="modern"] [data-printer-form] a { color: var(--lg-text); }
html[data-ui="modern"] [data-printer-form] > label:has(input[name="enabled"][type="checkbox"]) { display: flex; align-items: center; gap: 12px; padding: 14px 18px; border-radius: var(--lg-r-lg); background: rgba(255, 255, 255, .06); font: 600 14px/1.35 var(--lg-font); color: var(--lg-text); }
html[data-ui="modern"] [data-printer-form] :is(input:not([type="checkbox"]):not([type="hidden"]), select) { display: block; width: 100%; box-sizing: border-box; min-height: 40px; padding: 8px 14px; border-radius: 14px; border: 1px solid var(--lg-border); background-color: rgba(0, 0, 0, .22); color: var(--lg-text); font: 500 14px/1.3 var(--lg-font); }
html[data-ui="modern"] [data-printer-form] > fieldset[data-kind-section] { grid-template-columns: repeat(2, minmax(0, 1fr)); }
html[data-ui="modern"] [data-printer-form] > fieldset[data-kind-section] > :is(p, label.sm\:col-span-2) { grid-column: 1 / -1; }
html[data-ui="modern"] [data-printer-form] [data-driver-fields] { padding: 0 2px; gap: 12px 14px; }

/* the receipt */
html[data-ui="modern"] [data-printer-form] [data-printer-preview] { border: 1px solid var(--lg-border) !important; background: var(--lg-fill), var(--lg-tint) !important; color: var(--lg-text) !important; border-radius: var(--lg-r-xl); padding: 18px 20px; backdrop-filter: var(--lg-blur); -webkit-backdrop-filter: var(--lg-blur); box-shadow: var(--lg-shadow); }
html[data-ui="modern"] [data-printer-form] [data-printer-preview] > p:first-child { margin: 0; font: 600 11.5px/1.2 var(--lg-font); letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); }
html[data-ui="modern"] [data-printer-form] [data-preview-text] { margin: 12px 0 0 !important; padding-top: 12px; border-top: 1px dashed rgba(255, 255, 255, .3); font: 500 14px/1.5 var(--lg-font); overflow-wrap: anywhere; }
html[data-ui="modern"] [data-printer-form] [data-printer-preview] p.text-xs { color: var(--lg-text-2); }

/* the dock */
html[data-ui="modern"] [data-printer-form] > div:last-child { position: sticky; bottom: 12px; z-index: 5; width: fit-content; max-width: 100%; padding: 10px 12px; border-radius: 999px; background: rgba(20, 20, 26, .9); border: 1px solid var(--lg-border); backdrop-filter: var(--lg-blur); -webkit-backdrop-filter: var(--lg-blur); box-shadow: var(--lg-shadow); }

/* who gets this printer, delete */
html[data-ui="modern"] [data-printer-assignments] li.rounded-lg { border: 0; background: rgba(255, 255, 255, .06); border-radius: 14px; }
html[data-ui="modern"] [data-printing-page] [data-delete-profiles] { background: rgba(255, 255, 255, .06) !important; border-color: var(--lg-border) !important; color: var(--lg-text) !important; border-radius: var(--lg-r-md); }
html[data-ui="modern"] [data-printing-page] [data-printer-assignments] :is(.text-slate-600, .text-slate-500) { color: var(--lg-text-2) !important; }

@media (max-width: 980px) {
    html[data-ui="modern"] [data-printer-form] { grid-template-columns: minmax(0, 1fr); }
    html[data-ui="modern"] [data-printer-form] > [data-printer-preview] { grid-column: 1 !important; grid-row: auto; position: static; order: -1; }
    html[data-ui="modern"] .pk-plate { order: -2; }
}
@media (max-width: 520px) {
    html[data-ui="modern"] .pk-kinds { display: grid; width: 100%; border-radius: var(--lg-r-lg); }
    html[data-ui="modern"] .pk-kind { text-align: center; }
    html[data-ui="modern"] [data-printer-form] > div:last-child { border-radius: var(--lg-r-lg); width: auto; }
}
</style>

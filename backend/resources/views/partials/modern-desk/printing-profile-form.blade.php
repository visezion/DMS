{{--
    Modern view, Printing > New print profile and the print profile page: "The recipe card". A profile is a recipe for what a PC prints with, so the page opens with the
    card of that recipe (its name and priority as you type them, the lamp for turned on / off, live counters for the printers ticked and the PCs it reaches) and a
    capsule strip of the steps that scrolls to each part of the page. The parts keep their classic markup, forms, field names, routes, permissions and password
    checks; they are drawn as glass sheets, each printer is a card that lights up when it is ticked, and the Save capsule floats at the bottom of the form.
    Needs $profile, $editing, $canEdit, $rows and (when editing) $reach and $assignments.
--}}
@include('partials.modern-desk.printing-kit')
@php
    $pkName = old('name', $profile->name ?? '');
    $pkOn = (bool) old('enabled', $profile->enabled ?? true);
    $pkPrio = old('priority', $profile->priority ?? 50);
    $pkSteps = [['#field-name', 'Name the profile'], ['#field-printers', 'Choose the printers and how they print'], ['#pk-default', 'Default printer (optional)'], ['#field-papercut_mode', 'PaperCut client (optional)']];
    if ($editing) { $pkSteps[] = ['#pk-who', 'Who gets this profile']; $pkSteps[] = ['#pk-report', 'What the PCs report']; }
    if ($canEdit) { $pkSteps[] = ['#pk-tools', 'Tools']; }
@endphp
<div class="mu-only pk-recipe mu-lg" data-pk-recipe>
    <div class="pk-recipe__top">
        <div class="pk-recipe__id">
            <p class="pk-recipe__cap">{{ $editing ? 'Print profile' : 'New print profile' }}</p>
            <p class="pk-recipe__name"><span data-pk-r-name translate="no">{{ $pkName }}</span><span data-pk-r-empty class="pk-recipe__empty" @if ($pkName !== '') hidden @endif>Name</span></p>
        </div>
        <span class="pk-chip"><span class="pk-led {{ $pkOn ? 'pk-led--ok' : '' }}" data-pk-r-led aria-hidden="true"></span><span data-pk-r-on @if (! $pkOn) hidden @endif>Turned on</span><span data-pk-r-off @if ($pkOn) hidden @endif>Turned off</span></span>
    </div>
    <dl class="pk-recipe__facts">
        <div><dt>Priority</dt><dd data-pk-r-prio>{{ $pkPrio }}</dd></div>
        <div><dt>Printers</dt><dd data-pk-r-count>{{ $rows->count() }}</dd></div>
        @if ($editing)<div><dt>PCs</dt><dd>{{ $reach }}</dd></div>@endif
    </dl>
    <nav class="pk-steps-nav" aria-label="Steps">
        @foreach ($pkSteps as $pkStep)<a href="{{ $pkStep[0] }}" class="pk-btn pk-btn--sm">{{ $pkStep[1] }}</a>@endforeach
    </nav>
</div>
<script>
    function pkInit() {
        var form = document.querySelector('[data-profile-form]');
        var card = document.querySelector('[data-pk-recipe]');
        if (!form || !card) { return; }
        var name = form.querySelector('input[name="name"]');
        var prio = form.querySelector('input[name="priority"]');
        var enabled = form.querySelector('input[type="checkbox"][name="enabled"]');
        function q(s) { return card.querySelector(s); }
        function sync() {
            var v = name ? name.value.trim() : '';
            q('[data-pk-r-name]').textContent = v;
            q('[data-pk-r-empty]').hidden = v !== '';
            if (prio) { q('[data-pk-r-prio]').textContent = prio.value; }
            var e = enabled ? enabled.checked : true;
            q('[data-pk-r-led]').classList.toggle('pk-led--ok', e);
            q('[data-pk-r-on]').hidden = !e;
            q('[data-pk-r-off]').hidden = e;
            q('[data-pk-r-count]').textContent = String(form.querySelectorAll('[data-include]:checked').length);
        }
        form.addEventListener('input', sync);
        form.addEventListener('change', sync);
        sync();
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', pkInit); } else { pkInit(); }
</script>
<style>
html[data-ui="modern"] .pk-recipe { padding: 20px 22px; border-radius: var(--lg-r-xl); display: grid; gap: 14px; font-family: var(--lg-font); }
html[data-ui="modern"] .pk-recipe__top { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
html[data-ui="modern"] .pk-recipe__id { flex: 1; min-width: 0; }
html[data-ui="modern"] .pk-recipe__cap { margin: 0; font: 600 11.5px/1.2 var(--lg-font); letter-spacing: .08em; text-transform: uppercase; color: var(--lg-text-2); }
html[data-ui="modern"] .pk-recipe__name { margin: 3px 0 0; font: 700 clamp(24px, 3.4vw, 36px)/1.1 var(--lg-font); letter-spacing: -.035em; overflow-wrap: anywhere; }
html[data-ui="modern"] .pk-recipe__empty { color: var(--lg-text-3); font-weight: 600; font-size: .6em; }
html[data-ui="modern"] .pk-recipe__facts { display: flex; gap: 10px; flex-wrap: wrap; margin: 0; }
html[data-ui="modern"] .pk-recipe__facts > div { min-width: 96px; padding: 10px 16px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .07); }
html[data-ui="modern"] .pk-recipe__facts dt { font: 600 11px/1.2 var(--lg-font); letter-spacing: .07em; text-transform: uppercase; color: var(--lg-text-3); }
html[data-ui="modern"] .pk-recipe__facts dd { margin: 4px 0 0; font: 700 24px/1 var(--lg-font); letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
html[data-ui="modern"] .pk-steps-nav { display: flex; gap: 6px; flex-wrap: wrap; }
html[data-ui="modern"] .pk-steps-nav a { counter-increment: pkn; }
html[data-ui="modern"] .pk-steps-nav a::before { content: counter(pkn); display: grid; place-items: center; width: 18px; height: 18px; border-radius: 50%; background: rgba(255, 255, 255, .16); font: 700 11px/1 var(--lg-font); }
html[data-ui="modern"] .pk-steps-nav { counter-reset: pkn; }
html[data-ui="modern"] [data-printing-page] :is(#field-printers, #pk-default, #field-papercut_mode, #pk-who, #pk-report, #pk-tools) { scroll-margin-top: 80px; }

/* the parts of the profile are glass sheets; the colored boxes of the classic page become neutral */
html[data-ui="modern"] [data-printing-page] [data-profile-form] > fieldset > section.rounded-2xl { background: var(--lg-fill), var(--lg-tint) !important; border-color: var(--lg-border) !important; border-radius: var(--lg-r-xl); backdrop-filter: var(--lg-blur); -webkit-backdrop-filter: var(--lg-blur); box-shadow: var(--lg-shadow); color: var(--lg-text); }
html[data-ui="modern"] [data-printing-page] [data-profile-form] section.rounded-2xl[class*="border-rose"] { border-color: var(--lg-bad) !important; }
html[data-ui="modern"] [data-printing-page] [data-profile-form] [data-printer-card] { border: 1px solid var(--lg-border); border-radius: var(--lg-r-lg); background: rgba(255, 255, 255, .04); padding: 14px 16px; transition: background .3s var(--lg-spring), border-color .2s; }
html[data-ui="modern"] [data-printing-page] [data-profile-form] [data-printer-card]:has([data-include]:checked) { background: rgba(255, 255, 255, .1); border-color: var(--lg-edge); }
html[data-ui="modern"] [data-printing-page] [data-profile-form] [data-printer-card] details { border-radius: var(--lg-r-md); border-color: var(--lg-border) !important; }
html[data-ui="modern"] [data-printing-page] :is([data-profile-conflict], [data-profile-no-printers]) { background: rgba(255, 255, 255, .07) !important; border-color: var(--lg-warn) !important; color: var(--lg-text) !important; }
html[data-ui="modern"] [data-printing-page] [data-profile-assignments] li.rounded-lg { border: 0; background: rgba(255, 255, 255, .06); border-radius: 14px; }
html[data-ui="modern"] [data-printing-page] :is([data-profile-form], [data-profile-assignments], [data-profile-status], [data-profile-tools], [data-quick-add]) :is(.text-slate-600, .text-slate-500, .text-slate-700, .text-slate-900) { color: var(--lg-text-2) !important; }
html[data-ui="modern"] [data-printing-page] :is([data-profile-form], [data-profile-assignments], [data-quick-add]) :is(.text-amber-800, .text-amber-950) { color: var(--lg-warn) !important; }
html[data-ui="modern"] [data-printing-page] [data-profile-form] > fieldset { min-width: 0; border: 0; padding: 0; margin: 0; }
html[data-ui="modern"] [data-printing-page] [data-profile-form] > div:last-child, html[data-ui="modern"] [data-printing-page] [data-profile-form] > fieldset > div:last-child:has(button[type="submit"]) { position: sticky; bottom: 12px; z-index: 5; width: fit-content; max-width: 100%; padding: 10px 12px; border-radius: 999px; background: rgba(20, 20, 26, .9); border: 1px solid var(--lg-border); backdrop-filter: var(--lg-blur); -webkit-backdrop-filter: var(--lg-blur); box-shadow: var(--lg-shadow); }
@media (max-width: 520px) {
    html[data-ui="modern"] .pk-recipe { padding: 16px; }
    html[data-ui="modern"] .pk-recipe__facts > div { flex: 1; min-width: 80px; }
}
</style>

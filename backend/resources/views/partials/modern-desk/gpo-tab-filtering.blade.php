{{--
    Modern view, GPO page, Filtering: "The audience". Two summary tiles say who the GPO reaches now (the groups with the Apply right, as chips) and which WMI
    filter a PC must pass, with a search for the group picker. The picker itself is the page's own form: the groups become toggle chips (still real
    check boxes with the same sids[] field), beside the WMI filter form. Reads $filtering. Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
@php $glCurrentWmi = collect($filtering['wmi'])->firstWhere('id', $filtering['wmi_current']); @endphp
<section class="mu-only gl-app gl-audience" data-mu-desk="gpo-tab-filtering" aria-label="Who the GPO applies to">
    <div class="gl-au__tiles">
        <div class="gl-au__tile mu-lg gl-rise" style="--i: 1">
            <small><x-icon name="users-round" :size="14" /> Applies to now</small>
            <div class="gl-au__chips">
                @foreach ($filtering['security']['apply'] as $a)<span class="gl-pill gl-pill--plain" translate="no">{{ $a['name'] }}</span>@endforeach
                @if ($filtering['security']['apply'] === [])<span class="gl-pill" data-tone="bad">nobody</span>@endif
            </div>
        </div>
        <div class="gl-au__tile mu-lg gl-rise" style="--i: 2">
            <small><x-icon name="sliders-horizontal" :size="14" /> WMI filter</small>
            <strong translate="no">@if ($glCurrentWmi){{ $glCurrentWmi['name'] }}@elseif ($filtering['wmi_current'])<span class="text-rose-700">{{ $filtering['wmi_current'] }}</span>@else <span class="gl-au__none">none</span> @endif</strong>
        </div>
    </div>
    @if ($editable)
        <label class="gl-search gl-rise" style="--i: 3"><span class="sr-only">Find a group</span><input type="search" placeholder="Find a group" data-gl-find autocomplete="off"></label>
    @endif
</section>

<script>
(function () {
  function boot() {
    var root = document.querySelector('[data-mu-desk="gpo-tab-filtering"]');
    var input = root && root.querySelector('[data-gl-find]');
    var box = document.querySelector('[data-gl-groups]');
    if (!input || !box) { return; }
    var labels = Array.prototype.slice.call(box.querySelectorAll('label'));
    input.addEventListener('input', function () {
        var q = input.value.trim().toLowerCase();
        labels.forEach(function (l) { l.hidden = q !== '' && l.textContent.toLowerCase().indexOf(q) === -1; });
    });
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
</script>

<style>
    html[data-ui="modern"] .gl-pane[data-gl-pane="filtering"] { display: grid; gap: 16px; align-items: start; }
    @media (min-width: 1100px) {
        html[data-ui="modern"] .gl-pane[data-gl-pane="filtering"] { grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr); }
        html[data-ui="modern"] .gl-pane[data-gl-pane="filtering"] > .gl-audience { grid-column: 1 / -1; }
    }
    html[data-ui="modern"] .gl-pane[data-gl-pane="filtering"] > * { min-width: 0; margin: 0 !important; }
    html[data-ui="modern"] .gl-au__tiles { display: grid; gap: 14px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 320px), 1fr)); }
    html[data-ui="modern"] .gl-au__tile { display: grid; gap: 10px; padding: 18px 22px; border-radius: var(--lg-r-xl); align-content: start; }
    html[data-ui="modern"] .gl-au__tile small { display: inline-flex; align-items: center; gap: 6px; font-size: 11px; letter-spacing: .1em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .gl-au__tile strong { color: #fff; font-size: 1.25rem; letter-spacing: -.02em; overflow-wrap: anywhere; }
    html[data-ui="modern"] .gl-au__chips { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .gl-au__none { color: var(--lg-text-3); font-weight: 500; }
    html[data-ui="modern"] .gl-audience .gl-search { max-width: 360px; }

    {{-- The group picker as toggle chips --}}
    html[data-ui="modern"] [data-gl-groups] { border: 0 !important; padding: 2px !important; display: flex !important; flex-wrap: wrap; gap: 8px !important; max-height: 340px; }
    html[data-ui="modern"] [data-gl-groups] label { position: relative; display: inline-flex; align-items: center; padding: 7px 14px; border-radius: 99px; background: var(--lg-control); border: 1px solid var(--lg-border); color: var(--lg-text-2); font-size: 13px; cursor: pointer; transition: background .25s var(--lg-spring), color .2s, transform .25s var(--lg-spring); }
    html[data-ui="modern"] [data-gl-groups] label[hidden] { display: none; }
    html[data-ui="modern"] [data-gl-groups] label:active { transform: scale(.96); }
    html[data-ui="modern"] [data-gl-groups] label:has(input:checked) { background: var(--lg-control-on); color: var(--lg-on-light); border-color: transparent; }
    html[data-ui="modern"] [data-gl-groups] label:has(input:focus-visible) { outline: 2px solid #fff; outline-offset: 2px; }
    html[data-ui="modern"] [data-gl-groups] input[type="checkbox"] { position: absolute; opacity: 0; width: 1px; height: 1px; pointer-events: none; }
    html[data-ui="modern"] [data-gpo-security-filter] form > label.flex { display: inline-flex; width: fit-content; padding: 7px 14px; border-radius: 99px; background: var(--lg-control); border: 1px solid var(--lg-border); }
    html[data-ui="modern"] [data-gpo-security-filter]:has(form) > .ds-card__body > p.text-sm:first-child { display: none; }
    html[data-ui="modern"] [data-gpo-wmi-filter]:has(form) > .ds-card__body > p.text-sm:first-child { display: none; }
</style>

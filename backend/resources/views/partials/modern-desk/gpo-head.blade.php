{{--
    Modern view, Group Policy app header: the app title and its sections as a segmented control (same sections, same routes as the classic
    tab row). Included by admin/group-policy/partials/subnav.blade.php for every Group Policy page; it hides the classic page header and tab row.
    Reads $title, $description, $gpoTabs (label, url, active). Modern view only (.mu-only).
--}}
@include('partials.modern-desk.gl-kit')
<div class="mu-only gl-app gl-gp-head" data-mu-desk="gpo-head" aria-label="Group Policy">
    <div class="gl-head gl-rise" style="--i: 0">
        <div>
            <p class="gl-cap"><x-icon name="scroll-text" :size="14" /> <span>Group Policy</span></p>
            <h1>{{ $title }}</h1>
            @if (! empty($description))<p class="gl-sub">{{ $description }}</p>@endif
        </div>
        <nav class="gl-seg" aria-label="Group Policy sections">
            @foreach ($gpoTabs as $tab)
                <a href="{{ $tab['url'] }}" @if ($tab['active']) aria-current="page" @endif>{{ $tab['label'] }}</a>
            @endforeach
        </nav>
    </div>
</div>

<style>
    {{-- On a phone the section control scrolls inside the header instead of widening the page --}}
    html[data-ui="modern"] .gl-gp-head .gl-head > * { min-width: 0; max-width: 100%; }
    html[data-ui="modern"] .gl-gp-head .gl-seg { overflow-x: auto; scrollbar-width: none; }
    {{-- The pages without their own sheet (object sections, Organization, Settings list, WMI filters, Domain connection): their forms and tables in glass --}}
    html[data-ui="modern"] :is([data-gpo-show], [data-gpo-containers], [data-gpo-catalog], [data-gpo-wmi-page], [data-gpo-setup]) .ds-card { border-radius: var(--lg-r-lg); background: var(--lg-fill), var(--lg-tint); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); }
    html[data-ui="modern"] :is([data-gpo-show], [data-gpo-containers], [data-gpo-catalog], [data-gpo-wmi-page], [data-gpo-setup]) .ds-card__title { font-family: var(--lg-font); font-size: 1.1rem; letter-spacing: -.02em; }
    html[data-ui="modern"] :is([data-gpo-show], [data-gpo-containers], [data-gpo-catalog], [data-gpo-wmi-page], [data-gpo-setup]) .ds-table-wrap { border-radius: var(--lg-r-md); overflow-x: auto; }
    html[data-ui="modern"] :is([data-gpo-show], [data-gpo-containers], [data-gpo-catalog], [data-gpo-wmi-page], [data-gpo-setup]) .ds-table th { font-family: var(--lg-font); text-transform: uppercase; letter-spacing: .06em; font-size: 10.5px; }
    html[data-ui="modern"] :is([data-gpo-show], [data-gpo-containers], [data-gpo-catalog], [data-gpo-wmi-page], [data-gpo-setup]) .ds-btn { border-radius: 99px; transition: transform .3s var(--lg-spring), background .2s; }
    html[data-ui="modern"] :is([data-gpo-show], [data-gpo-containers], [data-gpo-catalog], [data-gpo-wmi-page], [data-gpo-setup]) .ds-btn--primary { background: var(--lg-control-on) !important; color: var(--lg-on-light) !important; border-color: transparent !important; }
    html[data-ui="modern"] :is([data-gpo-show], [data-gpo-containers], [data-gpo-catalog], [data-gpo-wmi-page], [data-gpo-setup]) .ds-btn--primary * { color: inherit !important; }
    html[data-ui="modern"] :is([data-gpo-show], [data-gpo-containers], [data-gpo-catalog], [data-gpo-wmi-page], [data-gpo-setup]) .ds-btn:active { transform: scale(.97); }
    html[data-ui="modern"] :is([data-gpo-show], [data-gpo-containers], [data-gpo-catalog], [data-gpo-wmi-page], [data-gpo-setup]) :is(.ds-stat, .ds-alert) { border-radius: var(--lg-r-md); }
</style>

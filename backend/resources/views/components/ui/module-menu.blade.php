{{--
    The secondary menu of the current page's module (tabs right under the page header), so related functions are one click apart.
    Rendered by <x-ui.page-header>; the definition and the permission filtering live in App\Support\Navigation\ModuleMenus.
    Nothing is drawn for modules that draw their own tab strip, or when only one tab would be left.
--}}
@php
    $__menu = \App\Support\Navigation\ModuleMenus::forRoute(request()->route()?->getName(), \App\Support\Navigation\NavContext::forRequest());
@endphp
@if ($__menu)
    <div class="ds-module-menu" data-module-menu="{{ $__menu['key'] }}">
        <x-ui.tabs :label="$__menu['label'].' sections'" :items="$__menu['items']" />
    </div>
@endif

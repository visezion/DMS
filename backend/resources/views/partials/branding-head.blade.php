{{--
    Branding for the <head> of every HTML page: favicon + brand custom properties. Source: App\Support\Branding (Settings > Branding,
    organisation name, safe defaults). Include after the page's own stylesheets. Documented in docs/strategy/DESIGN_SYSTEM.md.
--}}
@php($brand = \App\Support\Branding::get())
@if($brand['favicon_url'] !== '')
    <link rel="icon" href="{{ $brand['favicon_url'] }}">
@else
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='{{ rawurlencode($brand['derived']['strong']) }}' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z'/%3E%3C/svg%3E">
@endif
<style id="brand-vars">{!! \App\Support\Branding::css() !!}
    .auth-brand-btn { background: var(--brand-primary-strong); color: var(--brand-primary-on-strong); }
    .auth-brand-text { color: var(--brand-primary-strong); }
</style>

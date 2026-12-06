{{-- Logo (or a neutral shield mark) plus the brand name, for public and auth pages. --}}
@php($brand = \App\Support\Branding::get())
<div class="brand-lockup" style="display:flex;align-items:center;gap:.6rem">
    @if($brand['logo_url'] !== '')
        <img src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}" style="max-height:2.5rem;max-width:11rem;width:auto;object-fit:contain">
    @else
        <span aria-hidden="true" style="display:inline-flex;width:2.25rem;height:2.25rem;align-items:center;justify-content:center;border-radius:8px;background:var(--brand-primary-strong);color:var(--brand-primary-on-strong)"><x-icon name="shield-check" :size="20" /></span>
        <strong>{{ $brand['name'] }}</strong>
    @endif
</div>

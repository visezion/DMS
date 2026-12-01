@props(['name', 'size' => 20, 'label' => null])
{{--
    Inline Lucide icon (ISC licence, see resources/icons/LICENSE-lucide.txt). Decorative by default (aria-hidden): keep the text
    label next to it. Pass label="..." only for an icon that stands alone, which then gets role="img".
    Sizes used across the dashboard: 16 (inside buttons, badges, nav) and 20 (page headers, stat tiles); 40 for empty states.
--}}
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="{{ (int) $size }}" height="{{ (int) $size }}" fill="none" stroke="currentColor" stroke-width="{{ (int) $size >= 32 ? 1.5 : 2 }}" stroke-linecap="round" stroke-linejoin="round" {{ $attributes->class(['ds-icon']) }} @if($label) role="img" aria-label="{{ $label }}" @else aria-hidden="true" focusable="false" @endif>{!! \App\Support\Icons\Icons::inner((string) $name) !!}</svg>

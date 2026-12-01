@props(['variant' => 'secondary', 'icon' => null, 'href' => null, 'type' => 'button', 'size' => null])
@php
    $variant = in_array($variant, ['primary', 'secondary', 'danger', 'ghost'], true) ? $variant : 'secondary';
    $class = 'ds-btn ds-btn--'.$variant.($size === 'sm' ? ' ds-btn--sm' : '');
@endphp
{{-- Button or link-styled-as-button. Variants: primary (one per page), secondary, danger (destructive), ghost. --}}
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class([$class]) }}>@if ($icon)<x-icon :name="$icon" :size="16" />@endif<span>{{ $slot }}</span></a>
@else
    <button type="{{ $type }}" {{ $attributes->class([$class]) }}>@if ($icon)<x-icon :name="$icon" :size="16" />@endif<span>{{ $slot }}</span></button>
@endif

@props(['tone' => 'neutral', 'label' => null, 'icon' => null])
@php
    $tone = in_array($tone, ['success', 'warning', 'danger', 'info', 'neutral'], true) ? $tone : 'neutral';
    $icon ??= ['success' => 'circle-check', 'warning' => 'triangle-alert', 'danger' => 'circle-x', 'info' => 'info', 'neutral' => 'circle-dashed'][$tone];
@endphp
{{-- Status badge: tone + icon + words. Never colour only: the text is always rendered. --}}
<span {{ $attributes->class(['ds-badge']) }} data-tone="{{ $tone }}"><x-icon :name="$icon" :size="16" /><span>{{ $label ?? $slot }}</span></span>

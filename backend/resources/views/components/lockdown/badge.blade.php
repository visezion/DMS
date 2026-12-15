@props(['tone' => 'slate', 'icon' => null])
{{-- Application control badge: takes the older tone names (emerald, amber, rose, sky, slate) and draws a ds badge with icon + words. --}}
@php
    $map = ['emerald' => 'success', 'amber' => 'warning', 'rose' => 'danger', 'sky' => 'info', 'slate' => 'neutral', 'violet' => 'info', 'orange' => 'warning', 'indigo' => 'info'];
@endphp
<x-ui.badge :tone="$map[$tone] ?? $tone" :icon="$icon" {{ $attributes }}>{{ $slot }}</x-ui.badge>

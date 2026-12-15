@props(['tone' => 'neutral', 'icon' => null])
{{-- One history entry; put items inside <ol class="ds-timeline">. tone colors the dot (success, warning, danger, info, neutral); the words say the state. --}}
@php
    $tone = in_array($tone, ['success', 'warning', 'danger', 'info', 'neutral'], true) ? $tone : 'neutral';
    $icon ??= ['success' => 'circle-check', 'warning' => 'triangle-alert', 'danger' => 'circle-x', 'info' => 'info', 'neutral' => 'circle-dashed'][$tone];
@endphp
<li {{ $attributes->class(['ds-timeline__item']) }} data-tone="{{ $tone }}">
    <span class="ds-timeline__dot" aria-hidden="true"><x-icon :name="$icon" :size="14" /></span>
    <div class="ds-timeline__body">{{ $slot }}</div>
</li>

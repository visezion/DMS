@props(['tone' => 'info'])
@php
    $tone = in_array($tone, ['success', 'warning', 'danger', 'info', 'neutral'], true) ? $tone : 'info';
    $icon = ['success' => 'circle-check', 'warning' => 'triangle-alert', 'danger' => 'circle-x', 'info' => 'info', 'neutral' => 'info'][$tone];
@endphp
<div {{ $attributes->class(['ds-alert']) }} data-tone="{{ $tone }}" role="{{ in_array($tone, ['danger', 'warning'], true) ? 'alert' : 'status' }}">
    <x-icon :name="$icon" :size="16" class="mt-0.5" />
    <div class="min-w-0">{{ $slot }}</div>
</div>

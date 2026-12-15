@props(['label', 'value', 'hint' => null, 'href' => null, 'tone' => 'slate', 'icon' => null])
@php
    // A number tile in the dashboard design (same look as x-ui.stat) that keeps this module's tone names and the
    // text-3xl value class the tests and print styles look for. The tone only colors the top edge and the icon chip;
    // the number and the words stay readable in both themes.
    $dsTone = ['emerald' => 'success', 'amber' => 'warning', 'orange' => 'warning', 'rose' => 'danger', 'sky' => 'info', 'violet' => 'info'][$tone] ?? null;
    $icons = ['emerald' => 'shield-check', 'amber' => 'triangle-alert', 'orange' => 'triangle-alert', 'rose' => 'circle-x', 'sky' => 'wrench', 'violet' => 'info', 'slate' => 'monitor'];
    $icon ??= $icons[$tone] ?? 'monitor';
    $tag = $href ? 'a' : 'div';
@endphp
<{{ $tag }} @if ($href) href="{{ $href }}" @endif {{ $attributes->merge(['class' => 'ds-stat']) }} @if ($dsTone) data-tone="{{ $dsTone }}" @endif data-stat>
    <p class="ds-stat__label"><x-icon :name="$icon" :size="16" />{{ $label }}</p>
    <p class="ds-stat__value pr-metric-value text-3xl">{{ $value }}</p>
    @if ($hint)<p class="ds-stat__hint">{{ $hint }}</p>@endif
</{{ $tag }}>

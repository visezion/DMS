@props(['label', 'value', 'hint' => null, 'icon' => null, 'tone' => null, 'href' => null, 'noTranslate' => false])
{{-- Stat tile: a real number with a label. Link it (href) when it drills into a list. tone: warning|danger for numbers that need attention. --}}
@php $tag = $href ? 'a' : 'div'; @endphp
<{{ $tag }} @if ($href) href="{{ $href }}" @endif class="ds-stat" @if ($tone) data-tone="{{ $tone }}" @endif data-stat>
    <p class="ds-stat__label">@if ($icon)<x-icon :name="$icon" :size="16" />@endif<span>{{ $label }}</span></p>
    <p class="ds-stat__value"@if ($noTranslate) translate="no"@endif>{{ $value }}</p>
    @if ($hint)<p class="ds-stat__hint">{{ $hint }}</p>@endif
</{{ $tag }}>

@props(['value' => 0, 'max' => 100, 'label' => null, 'tone' => null, 'ring' => false, 'size' => 112, 'sub' => null])
{{--
    Progress: a bar (default) or a ring (ring=true) with the percentage in the middle and an optional short line under it (sub).
    label: the accessible name ("Required steps done"). tone: success, warning, danger or none (accent).
--}}
@php
    $max = max(1, (float) $max);
    $pct = (int) round(max(0, min(100, ((float) $value / $max) * 100)));
    $tone = in_array($tone, ['success', 'warning', 'danger'], true) ? $tone : null;
@endphp
@if ($ring)
    @php $stroke = 10; $r = ($size - $stroke) / 2; $c = 2 * M_PI * $r; @endphp
    <div {{ $attributes->class(['ds-ring']) }} @if ($tone) data-tone="{{ $tone }}" @endif role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}" @if ($label) aria-label="{{ $label }}" @endif style="width: {{ $size }}px; height: {{ $size }}px">
        <svg width="{{ $size }}" height="{{ $size }}" viewBox="0 0 {{ $size }} {{ $size }}" aria-hidden="true">
            <circle class="ds-ring__track" cx="{{ $size / 2 }}" cy="{{ $size / 2 }}" r="{{ $r }}" fill="none" stroke-width="{{ $stroke }}" />
            <circle class="ds-ring__value" cx="{{ $size / 2 }}" cy="{{ $size / 2 }}" r="{{ $r }}" fill="none" stroke-width="{{ $stroke }}" stroke-linecap="round" stroke-dasharray="{{ round($c, 2) }}" stroke-dashoffset="{{ round($c * (1 - $pct / 100), 2) }}" />
        </svg>
        <span class="ds-ring__label"><span class="ds-ring__num" translate="no">{{ $pct }}%</span>@if ($sub)<span class="ds-ring__sub">{{ $sub }}</span>@endif</span>
    </div>
@else
    <div {{ $attributes->class(['ds-progress']) }} @if ($tone) data-tone="{{ $tone }}" @endif role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $pct }}" @if ($label) aria-label="{{ $label }}" @endif><span style="width: {{ $pct }}%"></span></div>
@endif

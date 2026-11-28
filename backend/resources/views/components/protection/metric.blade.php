@props(['label', 'value', 'hint' => null, 'href' => null, 'tone' => 'slate'])
@php
    // Full class names on purpose (Tailwind only generates classes it can read here). Tinted tiles carry their own text
    // colours: the dark theme recolours every slate text class to a light colour, which would vanish on a pale tile.
    $tones = [
        'slate' => ['box' => 'border-slate-200 bg-white', 'label' => 'text-slate-500', 'value' => 'text-slate-900', 'hint' => 'text-slate-500'],
        'emerald' => ['box' => 'border-emerald-200 bg-emerald-50', 'label' => 'text-emerald-700', 'value' => 'text-emerald-950', 'hint' => 'text-emerald-800'],
        'amber' => ['box' => 'border-amber-200 bg-amber-50', 'label' => 'text-amber-700', 'value' => 'text-amber-950', 'hint' => 'text-amber-800'],
        'rose' => ['box' => 'border-rose-200 bg-rose-50', 'label' => 'text-rose-700', 'value' => 'text-rose-950', 'hint' => 'text-rose-800'],
        'sky' => ['box' => 'border-sky-200 bg-sky-50', 'label' => 'text-sky-700', 'value' => 'text-sky-950', 'hint' => 'text-sky-800'],
        'orange' => ['box' => 'border-orange-200 bg-orange-50', 'label' => 'text-orange-700', 'value' => 'text-orange-950', 'hint' => 'text-orange-800'],
        'violet' => ['box' => 'border-violet-200 bg-violet-50', 'label' => 'text-violet-700', 'value' => 'text-violet-950', 'hint' => 'text-violet-800'],
    ];
    $c = $tones[$tone] ?? $tones['slate'];
    $box = 'block rounded-2xl border p-4 shadow-sm '.$c['box'];
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $box.' transition hover:shadow-md']) }}>
        <p class="text-[11px] font-semibold uppercase tracking-[0.18em] {{ $c['label'] }}">{{ $label }}</p>
        <p class="mt-2 text-3xl font-semibold {{ $c['value'] }}">{{ $value }}</p>
        @if ($hint)<p class="mt-1 text-xs {{ $c['hint'] }}">{{ $hint }}</p>@endif
    </a>
@else
    <div {{ $attributes->merge(['class' => $box]) }}>
        <p class="text-[11px] font-semibold uppercase tracking-[0.18em] {{ $c['label'] }}">{{ $label }}</p>
        <p class="mt-2 text-3xl font-semibold {{ $c['value'] }}">{{ $value }}</p>
        @if ($hint)<p class="mt-1 text-xs {{ $c['hint'] }}">{{ $hint }}</p>@endif
    </div>
@endif

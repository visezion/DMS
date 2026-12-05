@props(['percent' => null, 'tone' => 'sky', 'label' => null])
@php
    $fills = ['sky' => 'bg-sky-500', 'emerald' => 'bg-emerald-500', 'amber' => 'bg-amber-500', 'orange' => 'bg-orange-500', 'rose' => 'bg-rose-500', 'slate' => 'bg-slate-400'];
    $width = $percent === null ? 0 : max(0, min(100, (float) $percent));
@endphp
<div {{ $attributes->merge(['class' => 'min-w-[5rem]']) }}>
    <div class="h-2 w-full overflow-hidden rounded-full bg-slate-200" role="progressbar" @if ($percent !== null) aria-valuenow="{{ round($width) }}" aria-valuemin="0" aria-valuemax="100" @endif>
        <div class="h-full rounded-full {{ $fills[$tone] ?? $fills['sky'] }}" style="width: {{ $width }}%"></div>
    </div>
    @if ($label !== null)<p class="mt-1 text-[11px] text-slate-500">{{ $label }}</p>@endif
</div>

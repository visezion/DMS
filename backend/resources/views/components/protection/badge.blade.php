@props(['tone' => 'slate', 'dashed' => false])
@php
    // Full class names on purpose: Tailwind only generates classes it can read in these files.
    $tones = [
        'slate' => 'border-slate-200 bg-slate-100 text-slate-700',
        'emerald' => 'border-emerald-200 bg-emerald-100 text-emerald-700',
        'amber' => 'border-amber-200 bg-amber-100 text-amber-800',
        'rose' => 'border-rose-200 bg-rose-100 text-rose-700',
        'sky' => 'border-sky-200 bg-sky-100 text-sky-700',
        'violet' => 'border-violet-200 bg-violet-100 text-violet-700',
        'orange' => 'border-orange-200 bg-orange-100 text-orange-800',
        'indigo' => 'border-indigo-200 bg-indigo-100 text-indigo-700',
    ];
@endphp
<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-1 whitespace-nowrap rounded-full border px-2 py-0.5 text-[11px] font-medium '.($tones[$tone] ?? $tones['slate']).($dashed ? ' border-dashed' : '')]) }}>{{ $slot }}</span>

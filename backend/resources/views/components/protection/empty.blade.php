@props(['title'])
<div {{ $attributes->merge(['class' => 'rounded-xl border border-dashed border-slate-300 bg-slate-50 p-8 text-center']) }} data-empty-state>
    <p class="text-sm font-medium text-slate-700">{{ $title }}</p>
    @if (trim((string) $slot) !== '')
        <div class="mx-auto mt-1 max-w-xl text-xs text-slate-500">{{ $slot }}</div>
    @endif
</div>

<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="flex min-w-0 items-start gap-4">
            <span class="pr-header__icon flex h-12 w-12 shrink-0 items-center justify-center" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-7 w-7"><path d="M12 3 5 6v6c0 4.5 3 7.7 7 9 4-1.3 7-4.5 7-9V6l-7-3Z"/><path d="M9 12.5a3 3 0 1 0 1-2.2"/><path d="M8.5 8.5v2.2h2.2"/></svg>
            </span>
            <div class="min-w-0">
                <p class="pr-eyebrow text-xs font-semibold uppercase tracking-[0.22em]">{{ $eyebrow }}</p>
                <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $title }}</h2>
                @if ($description)
                    <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $description }}</p>
                @endif
            </div>
        </div>
        @isset($actions)
            <div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>
        @endisset
    </div>

    @php $activeGroup = \App\Support\Protection\Navigation::activeItem(); @endphp
    <nav class="pr-tabs mt-4 flex flex-wrap gap-2" aria-label="Workstation Protection sections">
        @foreach (\App\Support\Protection\Navigation::items() as $item)
            <a href="{{ route($item['route']) }}" class="pr-tab {{ \App\Support\Protection\Navigation::isActive($item) ? 'is-active' : '' }}" @if (\App\Support\Protection\Navigation::isActive($item)) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-4 w-4" aria-hidden="true">{!! $item['icon'] !!}</svg>
                <span>{{ $item['label'] }}</span>
            </a>
        @endforeach
    </nav>
    @if ($activeGroup && count($activeGroup['children']) > 1)
        <nav class="pr-subtabs mt-3 flex flex-wrap gap-x-5 gap-y-1 border-t border-slate-200 pt-2" aria-label="{{ $activeGroup['label'] }} pages">
            @foreach ($activeGroup['children'] as $child)
                @php $childActive = $child['patterns'] !== [] && request()->routeIs(...$child['patterns']); @endphp
                <a href="{{ \App\Support\Protection\Navigation::url($child) }}" class="pr-subtab {{ $childActive ? 'is-active' : '' }}" @if ($childActive) aria-current="page" @endif>{{ $child['label'] }}</a>
            @endforeach
        </nav>
    @endif
</section>

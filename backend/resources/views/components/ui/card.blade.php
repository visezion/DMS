@props(['title' => null, 'description' => null, 'icon' => null, 'flush' => false, 'dataTitle' => false])
{{-- Card: optional header (title, description, actions slot) and a body. flush=true removes the body padding (tables, lists).
     dataTitle: the title is a typed name (a room, a profile), shown as written in every language. --}}
<section {{ $attributes->class(['ds-card', 'ds-card--flush' => $flush]) }}>
    @if ($title || isset($actions))
        <div class="ds-card__header">
            <div class="min-w-0">
                @if ($title)
                    <h2 class="ds-card__title">@if ($icon)<x-icon :name="$icon" :size="16" />@endif<span @if ($dataTitle) translate="no" @endif>{{ $title }}</span></h2>
                @endif
                @if ($description)<p class="ds-card__desc">{{ $description }}</p>@endif
            </div>
            @isset($actions)<div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>@endisset
        </div>
    @endif
    <div class="ds-card__body">{{ $slot }}</div>
</section>

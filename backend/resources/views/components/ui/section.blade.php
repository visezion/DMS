@props(['title', 'text' => null, 'icon' => null])
{{-- Section heading between cards: icon, title, one line of text, actions on the right (the slot). --}}
<div {{ $attributes->class(['ds-section']) }}>
    <div class="min-w-0">
        <h2 class="ds-section__title">@if ($icon)<x-icon :name="$icon" :size="16" />@endif<span>{{ $title }}</span></h2>
        @if ($text)<p class="ds-section__text">{{ $text }}</p>@endif
    </div>
    @if ($slot->hasActualContent())<div class="flex flex-wrap items-center gap-2">{{ $slot }}</div>@endif
</div>

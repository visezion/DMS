@props(['title', 'text' => null, 'icon' => 'inbox'])
{{-- Empty state: say what is missing and what to do next (actions in the slot). --}}
<div {{ $attributes->class(['ds-empty']) }} data-empty>
    <x-icon :name="$icon" :size="40" class="ds-empty__icon" />
    <p class="ds-empty__title">{{ $title }}</p>
    @if ($text)<p class="ds-empty__text">{{ $text }}</p>@endif
    @if ($slot->hasActualContent())<div class="ds-empty__actions">{{ $slot }}</div>@endif
</div>

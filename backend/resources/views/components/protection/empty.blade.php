@props(['title', 'icon' => 'inbox'])
{{-- Empty state in the dashboard design: an icon, what is missing, and (in the slot) what to do next, including links and buttons. --}}
<div {{ $attributes->merge(['class' => 'ds-empty rounded-xl border border-dashed']) }} data-empty-state style="border-color: var(--ds-border-strong, var(--ds-border)); background: var(--ds-surface-2); padding: 1.75rem 1.25rem">
    <x-icon :name="$icon" :size="32" class="ds-empty__icon" />
    <p class="ds-empty__title">{{ $title }}</p>
    @if (trim((string) $slot) !== '')
        <div class="ds-empty__text" style="max-width: 36rem">{{ $slot }}</div>
    @endif
</div>

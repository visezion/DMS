@props(['title', 'description' => null, 'icon' => null, 'eyebrow' => null])
{{--
    Page header used by every top-level page: icon, one h1, one sentence of description and the primary actions (the slot).
    Usage: <x-ui.page-header title="Devices" description="..." icon="monitor"> <x-ui.button ...>Enroll</x-ui.button> </x-ui.page-header>
--}}
<header class="ds-page-header" data-page-header>
    <div class="ds-page-header__main">
        @if ($icon)
            <span class="ds-page-header__icon"><x-icon :name="$icon" :size="20" /></span>
        @endif
        <div class="min-w-0">
            @if ($eyebrow)<p class="ds-page-header__eyebrow">{{ $eyebrow }}</p>@endif
            <h1>{{ $title }}</h1>
            @if ($description)<p class="ds-page-header__desc">{{ $description }}</p>@endif
        </div>
    </div>
    @if ($slot->hasActualContent())
        <div class="ds-page-header__actions">{{ $slot }}</div>
    @endif
</header>
<x-ui.module-menu />

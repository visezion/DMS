@props(['title', 'description' => null, 'icon' => null, 'eyebrow' => null, 'help' => null])
{{--
    Page header used by every top-level page: icon, one h1, a short description and the primary actions (the slot).
    Long descriptions are shortened to their first sentence; the full text (or the explicit `help` text) opens from a small "?" button.
    Usage: <x-ui.page-header title="Devices" description="..." icon="monitor" help="(optional longer explanation)"> <x-ui.button ...>Enroll</x-ui.button> </x-ui.page-header>
--}}
@php
    $fullText = trim((string) ($help ?: $description));
    $shortText = trim((string) $description);
    // Keep only the first sentence when the description is long; the rest moves behind the "?" button.
    if ($shortText !== '' && mb_strlen($shortText) > 90 && preg_match('/^(.+?[.!?])\s+\S/u', $shortText, $m)) {
        $shortText = $m[1];
    }
    $hasMore = $fullText !== '' && $fullText !== $shortText;
@endphp
<header class="ds-page-header" data-page-header>
    <div class="ds-page-header__main">
        @if ($icon)
            <span class="ds-page-header__icon"><x-icon :name="$icon" :size="20" /></span>
        @endif
        <div class="min-w-0">
            @if ($eyebrow)<p class="ds-page-header__eyebrow">{{ $eyebrow }}</p>@endif
            <h1>{{ $title }}</h1>
            @if ($shortText !== '' || $hasMore)
                <div class="ds-page-header__descrow">
                    @if ($shortText !== '')<p class="ds-page-header__desc">{{ $shortText }}</p>@endif
                    @if ($hasMore)
                        <details class="ds-help" data-page-help>
                            <summary class="ds-help__btn" title="What is this page about?" aria-label="What is this page about?">
                                <x-icon name="circle-help" :size="16" />
                            </summary>
                            <div class="ds-help__panel" role="note">
                                <p class="ds-help__title">About {{ $title }}</p>
                                <p>{{ $fullText }}</p>
                            </div>
                        </details>
                    @endif
                </div>
            @endif
        </div>
    </div>
    @if ($slot->hasActualContent())
        <div class="ds-page-header__actions">{{ $slot }}</div>
    @endif
</header>
<x-ui.module-menu />

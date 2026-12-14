@props(['title', 'description' => null, 'icon' => null, 'eyebrow' => null, 'help' => null, 'dataTitle' => false])
{{--
    Page header used by every top-level page: icon, one h1, a short description and the primary actions (the slot).
    The visible description is one short line; the full explanation (`help`, or a long description) opens from a small "?" button.
    dataTitle: the title is a name typed by an admin (a package, a PC): it is shown as written in every language.
    Usage: <x-ui.page-header title="Devices" description="..." icon="monitor" help="(optional longer explanation)"> <x-ui.button ...>Enroll</x-ui.button> </x-ui.page-header>
--}}
@php
    // The visible line is ONE short line (owner rule); everything longer lives behind the "?" button.
    // `description` should be a few words; `help` holds the full explanation. A long description without `help`
    // still renders on one line (CSS ellipsis) and its full text moves into the help panel.
    // `help` may be a plain string, or a rich named slot (<x-slot:help>...</x-slot:help>) that wins over the string.
    // Without either, the structured entry for the current route (App\Support\PageHelp, resources/page-help) is used.
    $helpSlot = ($help instanceof \Illuminate\View\ComponentSlot && $help->hasActualContent()) ? $help : null;
    $helpString = is_string($help) ? trim($help) : '';
    $helpEntry = $helpSlot ? null : \App\Support\PageHelp::forCurrentRoute();
    $shortText = trim((string) $description);
    $fullText = trim($helpString !== '' ? $helpString : (mb_strlen($shortText) > 60 ? $shortText : ''));
    // A "?" whenever there is an explanation beyond the visible line: rich help, explicit help, or a long line that the CSS cuts off.
    $hasMore = $helpSlot !== null || $helpEntry !== null || ($fullText !== '' && ($helpString !== '' || $fullText !== $shortText || mb_strlen($shortText) > 60));
@endphp
<header class="ds-page-header" data-page-header>
    <div class="ds-page-header__main">
        @if ($icon)
            <span class="ds-page-header__icon"><x-icon :name="$icon" :size="20" /></span>
        @endif
        <div class="min-w-0">
            @if ($eyebrow)<p class="ds-page-header__eyebrow">{{ $eyebrow }}</p>@endif
            <h1 @if ($dataTitle) translate="no" @endif>{{ $title }}</h1>
            @if ($shortText !== '' || $hasMore)
                <div class="ds-page-header__descrow">
                    @if ($shortText !== '')<p class="ds-page-header__desc">{{ $shortText }}</p>@endif
                    @if ($hasMore)
                        <details class="ds-help" data-page-help>
                            <summary class="ds-help__btn" title="What is this page about?" aria-label="What is this page about?">
                                <x-icon name="circle-help" :size="16" />
                            </summary>
                            <div class="ds-help__panel" role="note">
                                <p class="ds-help__title">{!! $dataTitle ? '<span>About</span> <span translate="no">'.e($title).'</span>' : 'About '.e($title) !!}</p>
                                @if ($helpSlot)
                                    {{ $helpSlot }}
                                @elseif ($helpEntry)
                                    <x-ui.page-help-body :entry="$helpEntry" />
                                @else
                                    <p>{{ $fullText }}</p>
                                @endif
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

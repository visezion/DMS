@props(['title' => null, 'text' => null, 'eyebrow' => null, 'icon' => null, 'tone' => 'accent', 'dataTitle' => false])
{{--
    Hero: the summary at the top of a page (key numbers, progress, the main action). A thin colored strip on top says the tone.
    tone: accent (default), success, warning, danger, neutral. Body in the slot; an optional <x-slot:aside> sits on the right on wide screens
    (a progress ring, key facts, the main buttons).
    There is no visible heading block (icon, eyebrow, title, text): it repeated what the page header and the stat cards already say.
    The title only names the section for screen readers. A hero with neither a body nor an aside renders nothing.
--}}
@php
    $tone = in_array($tone, ['accent', 'success', 'warning', 'danger', 'neutral'], true) ? $tone : 'accent';
    $hasBody = $slot->hasActualContent();
@endphp
@if ($hasBody || isset($aside))
    <section {{ $attributes->class(['ds-hero']) }} data-tone="{{ $tone }}" @if ($title) aria-label="{{ $title }}" @endif>
        <div @class(['ds-hero__grid', 'has-aside' => isset($aside)])>
            <div class="min-w-0">{{ $slot }}</div>
            @isset($aside)<div class="min-w-0">{{ $aside }}</div>@endisset
        </div>
    </section>
@endif

@props(['title' => null, 'text' => null, 'eyebrow' => null, 'icon' => null, 'tone' => 'accent', 'dataTitle' => false])
{{--
    Hero: the summary at the top of a page (state, key numbers, the main action). A thin colored strip on top says the tone.
    tone: accent (default), success, warning, danger, neutral. Body in the slot; an optional <x-slot:aside> sits on the right on wide screens
    (a progress ring, key facts, the main buttons). dataTitle: the title is a typed name, shown as written in every language.
--}}
@php $tone = in_array($tone, ['accent', 'success', 'warning', 'danger', 'neutral'], true) ? $tone : 'accent'; @endphp
<section {{ $attributes->class(['ds-hero']) }} data-tone="{{ $tone }}">
    <div @class(['ds-hero__grid', 'has-aside' => isset($aside)])>
        <div class="min-w-0">
            @if ($title || $icon)
                <div class="ds-hero__head">
                    @if ($icon)<span class="ds-hero__icon"><x-icon :name="$icon" :size="24" /></span>@endif
                    <div class="min-w-0">
                        @if ($eyebrow)<p class="ds-hero__eyebrow">{{ $eyebrow }}</p>@endif
                        @if ($title)<h2 class="ds-hero__title" @if ($dataTitle) translate="no" @endif>{{ $title }}</h2>@endif
                        @if ($text)<p class="ds-hero__text">{{ $text }}</p>@endif
                    </div>
                </div>
            @endif
            @if ($slot->hasActualContent())<div @class(['ds-hero__body' => $title || $icon])>{{ $slot }}</div>@endif
        </div>
        @isset($aside)<div class="min-w-0">{{ $aside }}</div>@endisset
    </div>
</section>

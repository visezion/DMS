@php
    $eyebrow = $eyebrow ?? 'Endpoint Intelligence';
    $title = $title ?? '';
    $description = $description ?? null;
    $badges = is_array($badges ?? null) ? $badges : [];
    $actions = is_array($actions ?? null) ? $actions : [];
    $experimental = (bool) ($experimental ?? false);
    $heroIcon = $heroIcon ?? 'activity';
    $heroTone = $heroTone ?? 'accent';
    $heroState = is_array($heroState ?? null) ? $heroState : null; // ['tone' => success|warning|danger|info|neutral, 'label' => '...']
@endphp

{{-- The short page name (eyebrow) is the single h1; the page-header carries the main actions, the hero below it carries the state. --}}
<x-ui.page-header :title="$eyebrow" :description="$short ?? ''" :help="trim(($title !== '' ? $title.'. ' : '').($description ?? ''))" :icon="$heroIcon">
    @foreach ($actions as $i => $action)
        <x-ui.button :variant="$i === 0 ? 'primary' : 'secondary'" :href="$action['href'] ?? '#'">{{ $action['label'] ?? '' }}</x-ui.button>
    @endforeach
</x-ui.page-header>

@if ($title !== '')
    <x-ui.hero :tone="$heroTone" :icon="$heroIcon" :title="$title" :text="$description">
        @if ($experimental || $heroState !== null || $badges !== [])
            <div class="flex flex-wrap items-center gap-2">
                @if ($experimental)<x-ui.badge tone="warning" icon="flask-conical" label="Experimental" />@endif
                @if ($heroState !== null)<x-ui.badge :tone="$heroState['tone'] ?? 'neutral'" :label="$heroState['label'] ?? ''" data-hero-state />@endif
                @foreach ($badges as $badge)
                    <span class="ds-chip" @if (str_contains((string) ($badge['class'] ?? ''), 'primary')) data-tone="info" @endif @if (isset($badge['metric'])) data-metric="{{ $badge['metric'] }}" @endif><span>{{ $badge['label'] ?? '' }}</span></span>
                @endforeach
            </div>
        @endif
    </x-ui.hero>
@elseif ($experimental || $badges !== [])
    <div class="flex flex-wrap gap-2">
        @if ($experimental)<x-ui.badge tone="warning" label="Experimental" />@endif
        @foreach ($badges as $badge)
            <span class="ds-chip"><span>{{ $badge['label'] ?? '' }}</span></span>
        @endforeach
    </div>
@endif

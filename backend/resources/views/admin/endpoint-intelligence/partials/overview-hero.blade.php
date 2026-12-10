@php
    $eyebrow = $eyebrow ?? 'Endpoint Intelligence';
    $title = $title ?? '';
    $description = $description ?? null;
    $badges = is_array($badges ?? null) ? $badges : [];
    $actions = is_array($actions ?? null) ? $actions : [];
    $experimental = (bool) ($experimental ?? false);
    $heroIcon = $heroIcon ?? 'activity';
@endphp

{{-- The short page name (eyebrow) is the single h1; the longer lead sentence is kept as the first line of the description. --}}
<x-ui.page-header :title="$eyebrow" :description="$short ?? ''" :help="trim(($title !== '' ? $title.'. ' : '').($description ?? ''))" :icon="$heroIcon">
    @foreach ($actions as $i => $action)
        <x-ui.button :variant="$i === 0 ? 'primary' : 'secondary'" :href="$action['href'] ?? '#'">{{ $action['label'] ?? '' }}</x-ui.button>
    @endforeach
</x-ui.page-header>

@if ($experimental || $badges !== [])
    <div class="flex flex-wrap gap-2">
        @if ($experimental)<x-ui.badge tone="warning" label="Experimental" />@endif
        @foreach ($badges as $badge)
            <x-ui.badge :tone="str_contains((string) ($badge['class'] ?? ''), 'primary') ? 'info' : 'neutral'" :label="$badge['label'] ?? ''" :data-metric="$badge['metric'] ?? null" />
        @endforeach
    </div>
@endif

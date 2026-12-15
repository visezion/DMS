@php
    $cards = is_array($cards ?? null) ? $cards : [];
    $statTone = static function (array $card): ?string {
        if (isset($card['tone'])) {
            return $card['tone'];
        }
        $class = (string) ($card['class'] ?? '');
        return match (true) {
            str_contains($class, 'rose'), str_contains($class, 'red') => 'danger',
            str_contains($class, 'amber'), str_contains($class, 'orange') => 'warning',
            str_contains($class, 'emerald'), str_contains($class, 'green') => 'success',
            str_contains($class, 'blue'), str_contains($class, 'sky') => 'info',
            default => null,
        };
    };
@endphp

<section class="ds-stats">
    @foreach ($cards as $card)
        @if (isset($card['metric']))<div class="contents" data-metric="{{ $card['metric'] }}">@endif
        <x-ui.stat :label="$card['label'] ?? ''" :value="$card['value'] ?? ''" :hint="$card['description'] ?? null" :icon="$card['icon'] ?? null" :tone="$statTone($card)" />
        @if (isset($card['metric']))</div>@endif
    @endforeach
</section>

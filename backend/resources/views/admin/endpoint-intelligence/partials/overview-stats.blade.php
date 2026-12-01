@php
    $cards = is_array($cards ?? null) ? $cards : [];
    $statTone = static function (array $card): ?string {
        $class = (string) ($card['class'] ?? '');
        return match (true) {
            str_contains($class, 'rose'), str_contains($class, 'red') => 'danger',
            str_contains($class, 'amber'), str_contains($class, 'orange') => 'warning',
            default => null,
        };
    };
@endphp

<section class="ds-stats">
    @foreach ($cards as $card)
        <x-ui.stat :label="$card['label'] ?? ''" :value="$card['value'] ?? ''" :hint="$card['description'] ?? null" :tone="$statTone($card)" />
    @endforeach
</section>

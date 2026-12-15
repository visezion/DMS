<section class="ds-stats endpoint-intelligence-metrics">
    @foreach ($metrics as $label => $value)
        @php
            $normalizedLabel = ucfirst(str_replace('_', ' ', $label));
            $displayValue = is_scalar($value) || $value === null ? ($value ?? 'N/A') : json_encode($value);
            $metricIcon = ($icons ?? [])[$label] ?? 'activity';
            $metricTone = ($tones ?? [])[$label] ?? null;
        @endphp
        <x-ui.stat :label="$normalizedLabel" :value="$displayValue" :icon="$metricIcon" :tone="$metricTone" hint="Live Endpoint Intelligence projection" />
    @endforeach
</section>

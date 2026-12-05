<section class="ds-stats endpoint-intelligence-metrics">
    @foreach ($metrics as $label => $value)
        @php
            $normalizedLabel = ucfirst(str_replace('_', ' ', $label));
            $displayValue = is_scalar($value) || $value === null ? ($value ?? 'N/A') : json_encode($value);
        @endphp
        <x-ui.stat :label="$normalizedLabel" :value="$displayValue" hint="Live Endpoint Intelligence projection" />
    @endforeach
</section>

@props(['settings' => [], 'ticket' => false])
<span {{ $attributes->merge(['class' => 'inline-flex flex-wrap gap-x-1']) }} data-settings-summary>
    @foreach (\App\Services\Printing\PrintSettings::summary((array) $settings) as $i => [$label, $value])
        <span><span>{{ $label }}</span>@if ($value !== null) <span translate="no">{{ $value }}</span>@endif{{ $loop->last && ! $ticket ? '' : ',' }}</span>
    @endforeach
    @if ($ticket)<span>starts from a PrintTicket</span>@endif
</span>

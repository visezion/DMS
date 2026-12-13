@php
    $parts = \App\Support\AutonomyLabels::parseRationale((string) ($text ?? ''));
    $num = fn (string $v): string => app()->getLocale() === 'tr' ? number_format((float) $v, strlen(substr(strrchr($v, '.') ?: '', 1)), ',', '.') : $v;
@endphp
@php
    $pct = fn (string $v): string => app()->getLocale() === 'tr' ? '%'.(int) round((float) $v) : (int) round((float) $v).'%';
@endphp
@if($parts)
    <ul class="mt-2 space-y-1 text-sm leading-6 text-slate-700" data-rationale-parts>
        <li><span>Confidence</span>: <span translate="no">{{ $pct($parts['confidence']) }}</span></li>
        <li><span>Trigger</span>: <span>{{ \App\Support\EnumLabel::words($parts['trigger']) }}</span></li>
        <li><span>Telemetry corroboration</span>: <span translate="no">{{ $num($parts['telemetry']) }}</span></li>
        <li><span>Action</span>: <span>{{ \App\Support\EnumLabel::action($parts['action']) }}</span></li>
        <li><span>Safety class</span>: <span>{{ ucfirst($parts['safety']) }}</span></li>
        <li><span>Policy alignment</span>: <span translate="no">{{ $num($parts['alignment']) }}</span></li>
    </ul>
@else
    <p class="mt-2 text-sm leading-6 text-slate-700">{{ $text ?? '' }}</p>
@endif

@props(['value' => null, 'relative' => true])
@php
    $parsed = \App\Services\Protection\ProtectionTime::parse($value);
@endphp
@if ($parsed === null)
    <span class="text-slate-400">{{ \App\Support\Protection\ProtectionFormat::EMPTY }}</span>
@else
    <time datetime="{{ $parsed->utc()->format('Y-m-d\TH:i:s\Z') }}" title="{{ $parsed->diffForHumans() }}" {{ $attributes }}>{{ \App\Support\Protection\ProtectionFormat::dateTime($parsed) }}@if ($relative)<span class="block text-[11px] text-slate-400">{{ $parsed->diffForHumans() }}</span>@endif</time>
@endif

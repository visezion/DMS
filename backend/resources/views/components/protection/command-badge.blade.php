@props(['command'])
@php
    // A command that "succeeded" but whose restart the engine did not schedule is not finished from the operator's point of view:
    // the PC is still waiting for its restart, so it is shown as such instead of as a plain success.
    $deferral = \App\Support\Protection\ProtectionFormat::restartDeferral(is_array($command['result_summary'] ?? null) ? $command['result_summary'] : null);
@endphp
@if ($deferral && ($command['status'] ?? null) === 'succeeded')
    <x-protection.badge tone="amber" data-command-waiting="{{ $deferral['reason'] }}">{{ $deferral['title'] }}</x-protection.badge>
@else
    <x-protection.badge :tone="\App\Support\Protection\ProtectionFormat::commandTone($command['status'])">{{ \App\Support\Protection\ProtectionFormat::commandStatusLabel($command['status']) }}</x-protection.badge>
@endif

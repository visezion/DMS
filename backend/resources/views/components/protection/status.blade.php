@props(['status' => null])
@php
    // The only status vocabulary is ProtectionStatus::DISPLAY_STATUSES / DISPLAY_LABELS. Anything else is "Unknown":
    // a badge can say Protected only when the server-derived display status is protected.
    $key = in_array($status, \App\Services\Protection\ProtectionStatus::DISPLAY_STATUSES, true) ? $status : 'unknown';
    $tone = [
        'protected' => 'emerald',
        'unprotected' => 'orange',
        'maintenance' => 'sky',
        'pending_restart' => 'amber',
        'offline' => 'slate',
        'unsupported' => 'violet',
        'error' => 'rose',
        'unknown' => 'slate',
    ][$key];
@endphp
<x-protection.badge :tone="$tone" :dashed="$key === 'unknown'" data-status="{{ $key }}"><span class="h-1.5 w-1.5 rounded-full bg-current" aria-hidden="true"></span>{{ \App\Support\Protection\ProtectionFormat::statusLabel($key) }}</x-protection.badge>

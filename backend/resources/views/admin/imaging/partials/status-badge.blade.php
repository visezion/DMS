@php
    $tone = match ($status) {
        'done', 'active' => 'success',
        'failed', 'stalled' => 'danger',
        'cancelled', 'revoked', 'expired', 'used up' => 'neutral',
        'armed', 'enrolled', 'uploading' => 'info',
        default => 'warning',
    };
    $label = [
        'queued' => 'queued', 'staging' => 'downloading', 'staged' => 'downloaded', 'arming' => 'arming', 'armed' => 'restarting into WinPE',
        'enrolled' => 'back, reporting', 'uploading' => 'uploading capture', 'done' => 'done', 'failed' => 'failed', 'cancelled' => 'cancelled', 'stalled' => 'stalled',
    ][$status] ?? $status;
@endphp
<x-ui.badge :tone="$tone">{{ $label }}</x-ui.badge>

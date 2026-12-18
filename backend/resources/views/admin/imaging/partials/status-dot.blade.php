@php
    $miMark = match ($status) {
        'done', 'active' => 'ok',
        'failed', 'stalled' => 'bad',
        'queued', 'staging', 'staged', 'arming' => 'warn',
        'armed', 'enrolled', 'uploading' => 'live',
        default => 'idle',
    };
    $miLabel = [
        'queued' => 'queued', 'staging' => 'downloading', 'staged' => 'downloaded', 'arming' => 'arming', 'armed' => 'restarting into WinPE',
        'enrolled' => 'back, reporting', 'uploading' => 'uploading capture', 'done' => 'done', 'failed' => 'failed', 'cancelled' => 'cancelled', 'stalled' => 'stalled',
    ][$status] ?? $status;
@endphp
<span class="mi-state"><span class="mi-dot @if ($miMark !== 'idle') mi-dot--{{ $miMark }} @endif @if ($miMark === 'warn') mi-dot--pulse @endif" aria-hidden="true"></span>{{ $miLabel }}</span>

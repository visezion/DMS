@props(['value', 'label' => null])
@php
    // One status badge for every severity, band and state word on the Endpoint Intelligence pages: tone + icon + the word itself.
    $word = strtolower(trim((string) $value));
    $tone = match (true) {
        in_array($word, ['critical', 'failed', 'failure', 'rejected', 'error', 'blocked', 'denied', 'rolled_back', 'rollback_failed', 'timed_out'], true) => 'danger',
        in_array($word, ['high', 'degraded', 'warning', 'medium', 'pending', 'pending_approval', 'awaiting_approval', 'draft', 'awaiting', 'waiting', 'open', 'expired', 'investigating'], true) => 'warning',
        in_array($word, ['healthy', 'completed', 'complete', 'success', 'succeeded', 'approved', 'executed', 'published', 'resolved', 'auto_executed', 'low', 'closed', 'ok', 'passed', 'allowed'], true) => 'success',
        in_array($word, ['running', 'info', 'validated', 'planned', 'queued', 'dispatched', 'simulated', 'proposed', 'new'], true) => 'info',
        default => 'neutral',
    };
@endphp
<x-ui.badge :tone="$tone" {{ $attributes->class(['capitalize']) }}>{{ $label ?? str_replace('_', ' ', (string) $value) }}</x-ui.badge>

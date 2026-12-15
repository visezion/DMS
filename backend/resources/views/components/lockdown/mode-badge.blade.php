@props(['mode' => 'none'])
{{-- The mode of a policy or PC (not set up, audit, enforce) as a status badge: icon + words. --}}
@php
    $tone = \App\Services\Lockdown\LockdownText::MODE_TONES[$mode] ?? 'slate';
    $icon = ['audit' => 'eye', 'enforce' => 'shield-check'][$mode] ?? 'circle-dashed';
@endphp
<x-lockdown.badge :tone="$tone" :icon="$icon" {{ $attributes }}>{{ \App\Services\Lockdown\LockdownText::mode($mode) }}</x-lockdown.badge>

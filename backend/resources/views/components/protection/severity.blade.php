@props(['severity' => 'info'])
@php
    $tone = ['info' => 'sky', 'warning' => 'amber', 'critical' => 'rose'][$severity] ?? 'slate';
@endphp
<x-protection.badge :tone="$tone" data-severity="{{ $severity }}">{{ ucfirst((string) $severity) }}</x-protection.badge>

<?php

return [
    'standalone_mode' => env('DMS_STANDALONE_MODE', true),
    'enforce_mtls' => env('DMS_ENFORCE_MTLS', false),
    'command_signing_required' => env('DMS_COMMAND_SIGNING_REQUIRED', true),
    'checkin_interval_seconds' => (int) env('DMS_CHECKIN_INTERVAL_SECONDS', 60),
    'replay_window_seconds' => (int) env('DMS_REPLAY_WINDOW_SECONDS', 300),
    'keyset_cache_seconds' => (int) env('DMS_KEYSET_CACHE_SECONDS', 300),
    'package_hash_allow_private_hosts' => env('DMS_PACKAGE_HASH_ALLOW_PRIVATE_HOSTS', false),
    'supported_locales' => [
        'en' => 'English',
        'tr' => 'Turkce',
    ],

    // Workstation Protection signals of the risk engine (App\Domain\Risk\RiskScoringService). Durations are minutes.
    'protection_risk' => [
        // A device expected to be protected that reports "unprotected"/"error" for at least this long is a finding.
        'not_enforced_after_minutes' => (int) env('DMS_PROTECTION_RISK_NOT_ENFORCED_AFTER_MINUTES', 240),
        // ... and a worse one after this long.
        'not_enforced_escalate_after_minutes' => (int) env('DMS_PROTECTION_RISK_NOT_ENFORCED_ESCALATE_AFTER_MINUTES', 1440),
        // A restart that has been required (protection not converged) for at least this long.
        'restart_pending_after_minutes' => (int) env('DMS_PROTECTION_RISK_RESTART_PENDING_AFTER_MINUTES', 1440),
        // Consecutive failed/timed-out maintenance runs within the look-back window that count as "repeated".
        'maintenance_failures_threshold' => (int) env('DMS_PROTECTION_RISK_MAINTENANCE_FAILURES', 2),
        'maintenance_failure_window_days' => (int) env('DMS_PROTECTION_RISK_MAINTENANCE_WINDOW_DAYS', 14),
    ],
];

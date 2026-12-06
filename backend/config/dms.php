<?php

return [
    'standalone_mode' => env('DMS_STANDALONE_MODE', true),
    // Prometheus metrics at GET /metrics (counts and timestamps only). Off unless a token is set; the scraper sends it as a bearer token.
    'metrics' => [
        'token' => env('DMS_METRICS_TOKEN', ''),
    ],
    'enforce_mtls' => env('DMS_ENFORCE_MTLS', false),
    'command_signing_required' => env('DMS_COMMAND_SIGNING_REQUIRED', true),
    'checkin_interval_seconds' => (int) env('DMS_CHECKIN_INTERVAL_SECONDS', 60),
    'replay_window_seconds' => (int) env('DMS_REPLAY_WINDOW_SECONDS', 300),
    'keyset_cache_seconds' => (int) env('DMS_KEYSET_CACHE_SECONDS', 300),
    'package_hash_allow_private_hosts' => env('DMS_PACKAGE_HASH_ALLOW_PRIVATE_HOSTS', false),
    // Device -> server request authentication. `required`: every device request must carry a valid Ed25519
    // signature (fresh installs). `compat`: devices that never registered a signing key may call unsigned until
    // the window set by `dms:device-auth compat` ends (upgrade path; see docs/strategy/SECURITY_REMEDIATION.md).
    'device_auth' => [
        'mode' => env('DMS_DEVICE_AUTH_MODE', 'required'),
        'max_compat_days' => 90,
    ],

    // Internal PKI (docs/strategy/SETUP_AND_PKI.md): ECDSA P-256 root + issuing CA, APP_KEY-encrypted keys.
    'pki' => [
        // Folder of encrypted CA/device key files (0700). Defaults to storage/app/pki.
        'dir' => env('DMS_PKI_DIR'),
        // Where the reverse proxy reads fullchain.pem + privkey.pem (mounted read-only into nginx/Caddy). Defaults to storage/app/pki/deploy.
        'deploy_dir' => env('DMS_PKI_DEPLOY_DIR'),
        'root_valid_years' => 20,
        'intermediate_valid_years' => 5,
        // Short-lived certificates replace a CRL: renewed automatically (dms:pki:renew, daily) when fewer than renew_before_days remain.
        'server_valid_days' => (int) env('DMS_PKI_SERVER_VALID_DAYS', 90),
        'device_valid_days' => (int) env('DMS_PKI_DEVICE_VALID_DAYS', 90),
        'renew_before_days' => (int) env('DMS_PKI_RENEW_BEFORE_DAYS', 30),
    ],

    // First-run web setup wizard: one-time token printed by `php artisan dms:setup --web`.
    'setup' => [
        'token_ttl_minutes' => (int) env('DMS_SETUP_TOKEN_TTL_MINUTES', 120),
    ],
    // Agent trust contracts (docs/strategy/AGENT_HARDENING.md): offline-style root key, root-signed keyset, signed packages.
    'trust' => [
        // Folder of the (APP_KEY-encrypted) root private key files. Defaults to storage/app/keys.
        'key_dir' => env('DMS_TRUST_KEY_DIR'),
        // Path of the internal CA certificate (PEM) that agents pin; exposed to installer bundles.
        'ca_certificate_path' => env('DMS_TRUST_CA_CERT_PATH'),
        // How long a root rotation stays in the keyset (agents that still pin the old root apply it, then verify against the new one).
        'rotation_publish_days' => (int) env('DMS_TRUST_ROTATION_PUBLISH_DAYS', 120),
        // The one-time root offer for agents enrolled before pinning stays open this long after `dms:trust-root init`.
        'offer_days' => (int) env('DMS_TRUST_OFFER_DAYS', 60),
    ],

    // Agent check-in security telemetry (agent_security) and missed check-in alerts.
    'agent_security' => [
        'events_per_checkin' => 50,
        'events_per_device_max' => 500,
        'event_retention_days' => (int) env('DMS_AGENT_SECURITY_RETENTION_DAYS', 180),
        // A device not seen for this many check-in intervals raises a `checkin_missed` event.
        'missed_checkin_intervals' => (int) env('DMS_MISSED_CHECKIN_INTERVALS', 10),
        'missed_checkin_min_minutes' => (int) env('DMS_MISSED_CHECKIN_MIN_MINUTES', 15),
        // Inventory delta protocol announced in bootstrap.
        'inventory_delta_supported' => (bool) env('DMS_INVENTORY_DELTA_SUPPORTED', true),
        'inventory_full_interval_minutes' => (int) env('DMS_INVENTORY_FULL_INTERVAL_MINUTES', 360),
        'inventory_collect_interval_seconds' => (int) env('DMS_INVENTORY_COLLECT_INTERVAL_SECONDS', 300),
    ],

    // Interactive API tokens (POST /api/v1/auth/login) expire after this many minutes (setting auth.token_ttl_minutes overrides).
    'api_token_ttl_minutes' => (int) env('DMS_API_TOKEN_TTL_MINUTES', 480),

    // Web-UI launcher for the Python agent backend (host process). Dev only; blocked in production unless enabled.
    'allow_backend_launcher' => env('DMS_ALLOW_BACKEND_LAUNCHER', false),

    'supported_locales' => [
        'en' => 'English',
        'tr' => 'Türkçe',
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

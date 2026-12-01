<?php

/** Branch relays (docs/strategy/AGENT_GATEWAY.md section 7). */
return [
    // Hard cap on how old a relayed device request may be (now - the device's own signing timestamp). A relay can
    // never hold a request longer than this; it is also how long request nonces are remembered.
    'max_age_seconds' => max(300, (int) env('DMS_RELAY_MAX_AGE_SECONDS', 7 * 86400)),

    // Lifetime of a one-time enrolment token created by an administrator.
    'enrolment_token_ttl_hours' => max(1, (int) env('DMS_RELAY_TOKEN_TTL_HOURS', 24)),

    // A relay with no heartbeat for this long is shown as offline (the relay sends one about every minute).
    'offline_after_seconds' => max(60, (int) env('DMS_RELAY_OFFLINE_AFTER_SECONDS', 300)),

    // A queue whose oldest pending item is older than this is flagged in the console.
    'stale_queue_seconds' => max(60, (int) env('DMS_RELAY_STALE_QUEUE_SECONDS', 900)),
];

<?php

return [
    /*
     | Enforce needs a second person: the person who asks for enforce cannot approve it. Turn off only on a
     | one-administrator install (the approval is still recorded, with approver_type "human").
     */
    'require_second_person' => (bool) env('DMS_LOCKDOWN_REQUIRE_SECOND_PERSON', true),

    /* How long a pending enforce approval waits before it expires (hours). */
    'approval_ttl_hours' => 24,

    /* The agent refuses approvals older than this (days); the server never publishes older ones either. */
    'approval_max_age_days' => 30,

    /* An app control report older than this (hours) does not count as evidence for enforce. */
    'report_max_age_hours' => 48,

    /* AI assistants and automation may never enforce or remove App Control. Whether they may use the kill switch is configurable; default no. */
    'ai_may_use_kill_switch' => (bool) env('DMS_LOCKDOWN_AI_KILL_SWITCH', false),

    /* Kill switch command lifetime (minutes). */
    'kill_switch_ttl_minutes' => 15,
];

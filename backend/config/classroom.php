<?php

/*
 | Room and lab management (docs/strategy/CLASSROOM.md).
 */
return [
    // A PC that checked in within this many minutes counts as online in the host console.
    'online_minutes' => 10,
    // While a session runs, the console asks each PC for its state (who is signed in) at most this often.
    'report_interval_minutes' => 3,
    // How many hours ahead bookings occurrences are turned into runs.
    'materialize_hours' => 36,
    // A host lock never lasts longer than this, and never longer than the session.
    'max_lock_minutes' => 120,
    // Sign-in records name users: they are deleted after this many days.
    'attendance_retention_days' => 180,
    // Seconds before the restart that "end session" cleanup announces.
    'cleanup_restart_delay_seconds' => 30,
];

<?php

/*
 | Classroom and lab management (docs/strategy/CLASSROOM.md).
 */
return [
    // A PC that checked in within this many minutes counts as online in the teacher console.
    'online_minutes' => 10,
    // While a class runs, the console asks each PC for its state (who is signed in) at most this often.
    'report_interval_minutes' => 3,
    // How many hours ahead timetable occurrences are turned into runs.
    'materialize_hours' => 36,
    // A lecturer lock never lasts longer than this, and never longer than the class.
    'max_lock_minutes' => 120,
    // Sign-in records name students: they are deleted after this many days.
    'attendance_retention_days' => 180,
    // Seconds before the restart that "end class" cleanup announces.
    'cleanup_restart_delay_seconds' => 30,
];

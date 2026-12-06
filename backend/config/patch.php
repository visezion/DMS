<?php

/*
 | Patch management (Updates): timings of a patch run. Every wait is bounded; a device that does not make progress
 | inside its bound is marked "needs attention" (protected devices stay thawed until a person decides).
 */
return [
    // A second person must approve a run that thaws protected PCs.
    'require_distinct_approver' => (bool) env('PATCH_REQUIRE_DISTINCT_APPROVER', true),

    'offline_after_minutes' => 20,
    'scan_timeout_minutes' => 20,
    'thaw_timeout_minutes' => 30,
    'policy_timeout_minutes' => 20,
    'install_timeout_minutes' => 120,
    'reboot_min_wait_seconds' => 90,
    'reboot_timeout_minutes' => 30,
    'refreeze_timeout_minutes' => 45,
    'max_install_passes' => 3,
    'default_window_minutes' => 240,
    'auto_scan_after_hours' => 24,
];

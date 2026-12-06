<?php

/*
 | Automation (workflow engine) and the optional local AI connector. See docs/strategy/AUTOMATION_AND_AI.md.
 | Every limit here is a ceiling: a workflow can ask for less, never for more.
 */
return [
    'max_devices_per_run' => (int) env('AUTOMATION_MAX_DEVICES', 200),
    'default_max_devices' => 25,
    'default_stop_on_error_percent' => 30,
    'max_steps_per_workflow' => 40,
    'max_steps_per_tick' => 60,
    'max_runs_per_workflow_per_hour' => (int) env('AUTOMATION_MAX_RUNS_PER_HOUR', 20),
    'default_run_timeout_minutes' => 1440,
    'default_step_timeout_minutes' => 120,
    'approval_expiry_hours' => 48,
    'max_retries' => 5,
    'retry_base_seconds' => 30,
    'retry_max_seconds' => 3600,
    'lock_seconds' => 600,
    // A changing action on more than this many devices needs an approval step even in a pre-approved workflow.
    'wide_change_devices' => 10,
    // The person who decides an approval must not be the person who started the run.
    'require_distinct_approver' => (bool) env('AUTOMATION_REQUIRE_DISTINCT_APPROVER', true),

    'ai' => [
        'max_prompt_chars' => 12000,
        'max_context_items' => 40,
        'max_output_tokens' => 700,
        'default_timeout_seconds' => 30,
    ],
];

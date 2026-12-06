<?php

return [
    /*
     | Privileged policy execution: policy rules that can run a free-form command as SYSTEM (command, scheduled_task,
     | script steps, anything that is not exactly a built-in preset) need the policies.privileged_execute permission and
     | a second person's approval before DMS sends them to a device.
     */
    'privileged' => [
        /* The approver must not be the author, the last editor or the person who asked. Turn off only on a one-administrator install (approval is still recorded). */
        'require_second_person' => (bool) env('DMS_POLICY_PRIVILEGED_REQUIRE_SECOND_PERSON', true),

        /* An approval is valid this many days, counted from the decision, until the version is dispatched for the first time. */
        'approval_ttl_days' => (int) env('DMS_POLICY_PRIVILEGED_APPROVAL_DAYS', 7),

        /* A privileged version is not assigned to more devices than this without an explicit confirmation. */
        'max_devices' => (int) env('DMS_POLICY_PRIVILEGED_MAX_DEVICES', 25),

        /* A raw command job (run_command) waits this many hours for a second person; then it expires with its runs. */
        'job_approval_ttl_hours' => (int) env('DMS_JOB_APPROVAL_TTL_HOURS', 24),
    ],
];

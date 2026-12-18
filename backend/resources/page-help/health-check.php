<?php

return [
    // ---------------------------------------------------------------- Health check
    'admin.health-check' => [
        'purpose' => 'A self-test of DMS: it checks the server and, when you choose a test PC, one real PC, and tells you what is wrong in plain words.',
        'actions' => [
            'Click Run now to run every check straight away.',
            'Choose a test PC and click Save, so the check also asks that PC to diagnose itself.',
            'Read the last result: each check shows Pass, Warning, Failed or Skipped, with what to do.',
            'Open the test PC from the result to read its full diagnosis.',
        ],
        'sees' => [
            'In Modern view: watch the heartbeat line for the overall result and open a channel to read the detail of any check.',
            'The result of the last run, check by check.',
            'The last 20 runs with the time, what started them (you, an upgrade or the daily run) and how they ended.',
            'The version that is deployed now.',
        ],
        'know' => [
            'DMS runs this check by itself two minutes after every upgrade and once a day. The Overview tells you when the last run failed or warned.',
            'The test PC check needs agent 1.14.0 or newer on that PC. It only reads: nothing on the PC is changed.',
            'A run stays Running until the test PC answers (at most 5 minutes), then it is finished by itself.',
            'The daily run only warns when the test PC is off, for example switched off at night by a power schedule. A manual or upgrade run fails.',
            'Server checks (database, scheduler, backups, disk) are for the people who run the server; in a multi-organization install an organization sees only the test PC checks.',
        ],
        'related' => [['Getting started', 'admin.getting-started'], ['Backups and recovery', 'admin.backups.index'], ['Audit logs', 'admin.audit']],
    ],
];

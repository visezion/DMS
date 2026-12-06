<?php

/*
 | Group Policy (Samba AD). The module exists only while an enabled Samba AD connection exists (Integrations).
 | Changes run samba-tool on this server, so they need the Samba tools (Linux / Docker); viewing and PC reports work anywhere.
 */
return [
    // How often PCs report their Group Policy state on their own (hours). 0 turns the automatic reports off.
    'report_interval_hours' => (int) env('DMS_GPO_REPORT_INTERVAL_HOURS', 24),

    // Seconds one samba-tool call may take before it is stopped.
    'samba_tool_timeout' => (int) env('DMS_GPO_SAMBA_TOOL_TIMEOUT', 60),

    /* Unlock per session (no stored Administrator password): how long an unlock lasts in one person's session, in minutes. */
    'unlock_minutes' => (int) env('DMS_GPO_UNLOCK_MINUTES', 15),

    // Most registry settings one GPO may hold through DMS.
    'max_entries' => 500,

    // Minutes an agent Group Policy job stays deliverable.
    'job_ttl_minutes' => 30,

    // Where a copy of a GPO is kept before it is deleted (empty: storage/app/private/gpo-backups).
    'backup_dir' => env('DMS_GPO_BACKUP_DIR'),
];

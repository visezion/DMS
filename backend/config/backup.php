<?php

/*
 | DMS server self-backup (docs/strategy/BACKUP_AND_DR.md). Everything here is optional; the settings the administrator changes in the
 | console live in the platform_settings table (keys "backup.*"), not here.
 */
return [
    // Where encrypted archives are written on this server before (optionally) being copied off. Defaults to storage/app/backups.
    'dir' => env('DMS_BACKUP_DIR'),
    // Explicit paths to the database dump tools; empty = look in PATH.
    'mysqldump_path' => env('DMS_BACKUP_MYSQLDUMP', ''),
    'pg_dump_path' => env('DMS_BACKUP_PG_DUMP', ''),
    // Optional age(1) binary; used instead of the built-in DMSB1 container when an age recipient (age1...) is configured.
    'age_path' => env('DMS_BACKUP_AGE', ''),
    // Alert when the last successful backup is older than this many hours (status page + backup.failed event).
    'stale_after_hours' => (int) env('DMS_BACKUP_STALE_HOURS', 36),
];

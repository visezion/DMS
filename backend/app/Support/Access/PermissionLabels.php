<?php

namespace App\Support\Access;

use Illuminate\Support\Str;

/**
 * Readable names for permission slugs on the roles, users and permissions pages. A slug such as "identity.logon.manage" used to show
 * as "Logon.manage" and "printing.view" as just "View"; the catalog gives the odd ones a clear name and a one-line explanation, and
 * every other slug falls back to its words ("assets.view" => "View").
 */
final class PermissionLabels
{
    /** @var array<string,array{0:string,1:string}> slug => [name, what it allows] */
    private const CATALOG = [
        'identity.logon.view' => ['View Windows sign-in', 'See the Windows sign-in settings, the bridges and the sign-in activity.'],
        'identity.logon.manage' => ['Manage Windows sign-in', 'Change the Windows sign-in settings, enrol and revoke bridges, and send sign-in jobs to computers.'],
        'identity.roles.approve' => ['Approve role rules', 'Approve changes to the rules that give people roles automatically.'],
        'directory.access.approve' => ['Approve administrator rights', 'Approve or reject requests for temporary administrator rights on a computer.'],
        'directory.access.manage' => ['Request administrator rights', 'Ask for temporary administrator rights on a computer and cancel or revoke them.'],
        'directory.laps.reveal' => ['Reveal local administrator passwords', 'Show the local administrator password of a computer (needs your password and a reason).'],
        'config.history.view' => ['View settings history', 'See earlier versions of the settings and what changed.'],
        'config.history.rollback' => ['Roll back settings', 'Restore an earlier version of the settings.'],
        'printing.view' => ['View printing', 'See printers, print servers, printer assignments and the printing status of computers.'],
        'printing.manage' => ['Manage printing', 'Create, change and delete printers, print servers and queues, and change the printing settings.'],
        'printing.deploy' => ['Assign printers to computers', 'Assign printers to computers and groups and ask computers to apply their printers now.'],
    ];

    /** @var array<string,string> */
    private const GROUPS = [
        'config' => 'Settings history',
        'gpo' => 'Group Policy',
        'kb' => 'Knowledge base',
        'ai' => 'AI',
    ];

    public static function label(string $slug): string
    {
        return self::CATALOG[$slug][0] ?? Str::headline(str_replace('.', ' ', Str::after($slug, '.')));
    }

    public static function description(string $slug): ?string
    {
        return self::CATALOG[$slug][1] ?? null;
    }

    public static function group(string $group): string
    {
        return self::GROUPS[$group] ?? Str::headline(str_replace(['_', '-'], ' ', $group));
    }
}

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
        // Users and roles open for the Super Admin role only (the controllers check it), so these two alone give no access.
        'access.read' => ['View users and roles', 'User and role pages open only for Super Admins. Giving this to another role adds nothing.'],
        'access.write' => ['Change users and roles', 'Only Super Admins can create, change or disable users and roles. Giving this to another role adds nothing.'],
        'ai.use' => ['Use AI helpers', 'Use the optional AI helpers for summaries, explanations and drafts. They only suggest.'],
        'app_control.view' => ['View application control', 'See application control reports and audit results.'],
        'app_control.audit' => ['Audit application control', 'Create and edit application control policies in audit mode, which only records what would be blocked.'],
        'app_control.enforce' => ['Enforce application control', 'Publish application control policies that block applications.'],
        'app_control.killswitch' => ['Reset application control', 'Switch application control back to audit mode or remove it from a computer.'],
        'assets.view' => ['View assets', 'See the asset register, software licenses and asset reports.'],
        'assets.manage' => ['Manage assets', 'Create, edit, import, assign and retire assets, and manage software licenses.'],
        'assistant.use' => ['Use the guided assistant', 'Use the guided assistant to build policies and jobs.'],
        'assistant.convert' => ['Convert assistant drafts', 'Turn an assistant draft into a real policy or job.'],
        'audit.read' => ['View the audit log', 'Read the record of who changed what.'],
        'automation.view' => ['View automations', 'See automation workflows and their runs.'],
        'automation.edit' => ['Edit automations', 'Create and change automation workflows.'],
        'automation.publish' => ['Publish automations', 'Make an automation workflow live.'],
        'automation.run' => ['Run automations', 'Start an automation workflow by hand.'],
        'autonomous.read' => ['View autonomous actions', 'See what the autonomous response engine detected and did.'],
        'autonomous.manage' => ['Manage autonomous response', 'Change the rules and limits of autonomous response.'],
        'autonomous.approve' => ['Approve autonomous actions', 'Approve actions that autonomous response proposes.'],
        'autonomous.execute' => ['Run autonomous actions', 'Run an autonomous response action now.'],
        'autonomy.manage' => ['Manage AI autonomy level', 'Choose how much the AI may do without asking.'],
        'backup.view' => ['View server backups', 'See backups, their checks and the backup settings.'],
        'backup.manage' => ['Manage server backups', 'Start backups, change backup settings and run restore drills.'],
        'classroom.view' => ['View rooms', 'See rooms, the bookings, room profiles and lab usage reports.'],
        'classroom.manage' => ['Manage rooms', 'Manage rooms, room profiles and the bookings, and control any room at any time.'],
        'classroom.teach' => ['Host sessions in a room', 'Control the PCs of a room during your own sessions: lock screens, send messages, log off, end session.'],
        'config.history.view' => ['View settings history', 'See earlier versions of the settings and what changed.'],
        'config.history.rollback' => ['Roll back settings', 'Restore an earlier version of the settings.'],
        'device_control.edit' => ['Edit device control rules', 'Create and edit USB and device control policies.'],
        'devices.read' => ['View devices', 'See computers, their details and their status.'],
        'devices.diagnose' => ['Diagnose computers', 'Ask a computer to check itself (disks, services, network, event log) and read what it reports. Nothing is changed.'],
        'devices.write' => ['Change devices', 'Edit computers, assign tags and send commands to them.'],
        'devices.decommission' => ['Retire devices', 'Retire a computer and remove it from management.'],
        'directory.view' => ['View directory', 'See directory people, groups and synchronization status.'],
        'directory.manage' => ['Manage directory', 'Change directory connections and run synchronization.'],
        'directory.access.approve' => ['Approve administrator rights', 'Approve or reject requests for temporary administrator rights on a computer.'],
        'directory.access.manage' => ['Request administrator rights', 'Ask for temporary administrator rights on a computer and cancel or revoke them.'],
        'directory.laps.reveal' => ['Reveal local administrator passwords', 'Show the local administrator password of a computer (needs your password and a reason).'],
        'endpoint_backup.manage' => ['Manage computer file backup', 'Manage file backup policies, snapshots and file restores.'],
        'gpo.view' => ['View Group Policy', 'See Group Policy objects and their links.'],
        'gpo.manage' => ['Manage Group Policy', 'Create, change, link and delete Group Policy objects.'],
        'groups.read' => ['View device groups', 'See device groups and their members.'],
        'groups.write' => ['Change device groups', 'Create groups, edit them and change their members.'],
        'health.read' => ['View health scores', 'See the health score of each computer.'],
        'helpdesk.view' => ['View help desk', 'See tickets and requests from users.'],
        'helpdesk.work' => ['Work on tickets', 'Reply to tickets, change their status and take them over.'],
        'helpdesk.manage' => ['Manage help desk', 'Assign any ticket, change response targets and self-service settings, and approve changes.'],
        'identity.logon.view' => ['View Windows sign-in', 'See the Windows sign-in settings, the bridges and the sign-in activity.'],
        'identity.logon.manage' => ['Manage Windows sign-in', 'Change the Windows sign-in settings, enrol and revoke bridges, and send sign-in jobs to computers.'],
        'identity.roles.approve' => ['Approve role rules', 'Approve changes to the rules that give people roles automatically.'],
        'imaging.view' => ['View imaging', 'See images, deployments and imaging status.'],
        'imaging.capture' => ['Capture images', 'Capture a computer as a reusable image.'],
        'imaging.deploy' => ['Deploy images', 'Install an image on computers.'],
        'imaging.manage' => ['Manage imaging', 'Change imaging settings, images and boot setup.'],
        'incidents.read' => ['View incidents', 'See security incidents and their timeline.'],
        'incidents.review' => ['Review incidents', 'Review incidents and mark them as handled.'],
        'jobs.read' => ['View jobs', 'See jobs and their results.'],
        'jobs.write' => ['Create and run jobs', 'Create jobs, send them to computers and cancel them.'],
        'kb.manage' => ['Manage knowledge base', 'Write and edit knowledge base articles.'],
        'network.view' => ['View network', 'See subnets, addresses and switches.'],
        'network.manage' => ['Manage network', 'Change subnets, switches and network settings.'],
        'network.probe' => ['Scan the network', 'Start scans and wake-up requests on the network.'],
        'packages.read' => ['View software packages', 'See software packages and versions.'],
        'packages.write' => ['Change software packages', 'Add, edit and remove software packages and versions.'],
        'patch.view' => ['View patching', 'See available updates and patch status.'],
        'patch.approve' => ['Approve updates', 'Approve or decline updates before they roll out.'],
        'patch.run' => ['Run patching', 'Start installing updates on computers.'],
        'platform.admin' => ['Administer the platform', 'Rotate the command-signing key, upload agent builds, control host processes and change platform settings.'],
        'policies.read' => ['View policies', 'See policies and where they apply.'],
        'policies.write' => ['Change policies', 'Create, edit, publish and delete policies.'],
        'policies.privileged_execute' => ['Run privileged policy actions', 'Run policy actions that need full system rights on computers.'],
        'printing.view' => ['View printing', 'See printers, print servers, printer assignments and the printing status of computers.'],
        'printing.manage' => ['Manage printing', 'Create, change and delete printers, print servers and queues, and change the printing settings.'],
        'power.view' => ['View power schedules', 'See power schedules, what they did on each computer and the estimated energy saved.'],
        'power.manage' => ['Manage power schedules', 'Create and change power schedules, and wake up or shut down their computers now.'],
        'printing.deploy' => ['Assign printers to computers', 'Assign printers to computers and groups and ask computers to apply their printers now.'],
        'protection.view' => ['View protection', 'See the Workstation Protection pages (read only).'],
        'protection.manage' => ['Manage protection', 'Manage protection policies, volumes, overlay, exclusions, schedules, blackout periods and settings.'],
        'protection.operate' => ['Operate protection', 'Freeze, thaw, restart, power off and send messages to computers, and run diagnostics.'],
        'protection.recovery' => ['Recover protection', 'Use recovery codes and emergency recovery, and remove the protection engine.'],
        'protection.releases' => ['Manage protection releases', 'Manage engine releases and deploy the engine to computers.'],
        'software_usage.view' => ['View software usage', 'See which licensed programs are used, on how many computers and for how long.'],
        'software_usage.manage' => ['Manage software usage', 'Add, change and delete the licensed programs that are watched, and set the currency label.'],
        'relays.view' => ['View relays', 'See branch relays and their status: queue, cache and last contact.'],
        'relays.manage' => ['Manage relays', 'Register branch relays, create enrollment tokens, and disable, enable or revoke relays.'],
        'remediation.read' => ['View remediation plans', 'See suggested fixes and their results.'],
        'remediation.plan' => ['Plan remediation', 'Create plans that fix problems on computers.'],
        'remediation.approve' => ['Approve remediation', 'Approve a remediation plan before it runs.'],
        'remediation.execute' => ['Run remediation', 'Run an approved remediation plan.'],
        'remote.view' => ['View remote sessions', 'See remote sessions and their history.'],
        'remote.start' => ['Start remote sessions', 'Open a remote session to a computer while the user is present.'],
        'remote.unattended' => ['Start unattended sessions', 'Open a remote session to a computer when nobody is at it.'],
        'risk.read' => ['View risk scores', 'See risk scores and what raises them.'],
        'risk.write' => ['Change risk settings', 'Change how risk is calculated and mark risks as accepted.'],
        'settings.manage' => ['Manage settings', 'Set up integrations, notification routing and organization settings.'],
    ];

    /** @var array<string,string> */
    private const GROUPS = [
        'access' => 'Users and roles',
        'ai' => 'AI assistant',
        'app_control' => 'Application control',
        'assets' => 'Assets',
        'assistant' => 'Guided assistant',
        'audit' => 'Audit log',
        'automation' => 'Automations',
        'autonomous' => 'Autonomous response',
        'autonomy' => 'AI autonomy',
        'backup' => 'Server backups',
        'classroom' => 'Rooms',
        'config' => 'Settings history',
        'device_control' => 'Device control',
        'devices' => 'Devices',
        'directory' => 'Directory',
        'endpoint_backup' => 'Computer file backup',
        'gpo' => 'Group Policy',
        'groups' => 'Device groups',
        'health' => 'Health',
        'helpdesk' => 'Help desk',
        'identity' => 'Identity',
        'imaging' => 'Imaging',
        'incidents' => 'Incidents',
        'jobs' => 'Jobs',
        'kb' => 'Knowledge base',
        'network' => 'Network',
        'packages' => 'Software packages',
        'patch' => 'Patching',
        'platform' => 'Platform',
        'policies' => 'Policies',
        'power' => 'Power schedules',
        'printing' => 'Printing',
        'protection' => 'Workstation protection',
        'relays' => 'Relays',
        'remediation' => 'Remediation',
        'remote' => 'Remote sessions',
        'risk' => 'Risk',
        'settings' => 'Settings',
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

<?php

declare(strict_types=1);

namespace App\Support\Docs;

/**
 * The narrated video tutorials shown on Docs > Video tutorials and linked from the page help of the page each one covers.
 *
 * The catalog (titles, sections, the pages covered) ships with the code. The MP4 files do not: they are large, so they are
 * kept out of git and copied onto the server into the tutorials folder (config dms.tutorials_path, by default
 * storage/app/tutorials, which is the shared storage volume on a Docker install). A file is named after its id:
 * 05-devices-groups.mp4. A video whose file is not there is listed as not installed and never streamed.
 */
final class TutorialVideos
{
    /**
     * id => [section, title, routes (the first is the page the video starts on), intro].
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>, 3: string}>
     */
    private const CATALOG = [
        '01-overview' => ['Overview', 'Overview', ['admin.dashboard'], 'Read the Overview dashboard: see what needs attention, how healthy your fleet is, and where to go next.'],
        '02-getting-started' => ['Overview', 'Getting started', ['admin.getting-started'], 'Use the setup checklist to bring DMS from a fresh install to production, one step at a time.'],
        '03-devices-all-devices' => ['Devices', 'All devices', ['admin.devices'], 'Find any PC in your fleet, see its status at a glance, and open its full details.'],
        '04-devices-enroll' => ['Devices', 'Enroll devices', ['admin.enroll-devices'], 'Bring a new Windows PC under management with an enrollment token and the DMS agent installer.'],
        '05-devices-groups' => ['Devices', 'Groups', ['admin.groups'], 'Collect PCs into groups so you can send policies, software and jobs to many of them at once.'],
        '06-devices-power-schedules' => ['Devices', 'Power schedules', ['admin.power.index', 'admin.power.create'], 'Wake PCs before people start work and shut them down in the evening, without interrupting anyone who is signed in.'],
        '07-devices-branch-relays' => ['Devices', 'Branch relays', ['admin.relays.index'], 'Register a relay on a branch network so its PCs keep working when the link to the server is down.'],
        '08-devices-inventory-assets' => ['Devices', 'Inventory and assets', ['admin.assets'], 'See the hardware and software on every PC, and keep an asset register with owners, warranties and licenses.'],
        '09-protection-overview' => ['Workstation Protection', 'Protection overview', ['admin.protection.overview'], 'Learn how reboot-to-restore protection works and read the Overview page to see at a glance whether your lab is protected.'],
        '10-protection-computers' => ['Workstation Protection', 'Computers', ['admin.protection.devices'], 'Find PCs by protection state, open one PC to see its protection detail, and prepare freeze, thaw and restart actions safely.'],
        '11-protection-maintenance' => ['Workstation Protection', 'Maintenance', ['admin.protection.schedules'], 'Schedule maintenance windows that thaw protected PCs, install updates, and freeze them again automatically.'],
        '12-protection-settings' => ['Workstation Protection', 'Protection settings', ['admin.protection.policies'], 'Understand protection policies, engine updates, protected drives, saved-data space, fleet limits and recovery codes.'],
        '13-protection-reports' => ['Workstation Protection', 'Reports and history', ['admin.protection.reports'], 'Review how maintenance and protection commands went over a date range, and which PCs need attention.'],
        '14-software-packages' => ['Software and updates', 'Software packages', ['admin.packages'], 'Build a software library, add a package with a version and a detection rule, and install it on a group of PCs.'],
        '15-software-policies' => ['Software and updates', 'Policies', ['admin.policies'], 'Understand what a policy is, create one from a preset, publish a version, and assign it to a group.'],
        '16-software-updates' => ['Software and updates', 'Updates', ['admin.patch.index', 'admin.patch.updates', 'admin.patch.rings', 'admin.patch.runs'], 'Manage Windows updates for your PCs: see what is missing, approve updates, roll them out in rings, and schedule patch runs.'],
        '17-software-usage' => ['Software and updates', 'Software usage', ['admin.software-usage.index'], 'See which licensed programs your PCs really use, so you can stop paying for licenses you do not need.'],
        '18-software-windows-images' => ['Software and updates', 'Windows images', ['admin.imaging.index', 'admin.imaging.deployments', 'admin.imaging.drivers'], 'Keep golden Windows images, driver packs and deployments, and learn how DMS re-images a lab PC.'],
        '19-software-jobs' => ['Software and updates', 'Jobs', ['admin.jobs'], 'Follow every action sent to your PCs, queue a job yourself, and repeat or investigate jobs that failed.'],
        '20-software-agent-delivery' => ['Software and updates', 'Agent delivery', ['admin.agent'], 'See how the DMS agent reaches your PCs: releases, the installer bundle, updates, and the agent backend status.'],
        '21-security-application-control' => ['Security', 'Application control', ['admin.lockdown.policies', 'admin.lockdown.index'], 'Decide which programs may run on your PCs: watch first in audit mode, approve the apps you need, then switch blocking on.'],
        '22-security-hardening' => ['Security', 'Security hardening', ['admin.security-hardening'], 'Read the DMS security score, understand each checklist control, and learn how to fix a warning.'],
        '23-automation-workflows' => ['Automation', 'Workflows', ['admin.automation.index', 'admin.automation.workflows.create'], 'Build an automation workflow with a trigger, conditions and steps, test it with a dry run, and publish it.'],
        '24-automation-runs-approvals' => ['Automation', 'Runs and approvals', ['admin.automation.runs'], 'Follow every workflow run, read its steps, and approve or reject a run that waits for a person.'],
        '25-automation-ai-helpers' => ['Automation', 'AI helpers', ['admin.automation.ai'], 'Learn what the optional AI helpers do, and that DMS works fully without them.'],
        '26-automation-endpoint-intelligence' => ['Automation', 'Fleet health, risk and incidents', ['admin.intelligence.health', 'admin.intelligence.index', 'admin.intelligence.risk', 'admin.intelligence.incidents', 'admin.intelligence.assistant'], 'See which PCs need attention first, why they are risky, how related events form an incident, and how to ask the assistant.'],
        '27-automation-legacy' => ['Automation', 'Legacy autonomy pages', ['admin.automation.legacy'], 'A short tour of the older remediation and autonomy pages, and why workflows replace them.'],
        '28-people-directory' => ['People and support', 'Directory', ['admin.directory.index'], 'See the people, groups and computers of your organization, and how they come from OpenLDAP or Active Directory.'],
        '29-people-windows-sign-in' => ['People and support', 'Windows sign-in', ['admin.identity.logon.activity', 'admin.identity.logon.settings', 'admin.identity.logon.service'], 'Let people sign in to Windows PCs with their organization account, and watch every sign-in attempt.'],
        '30-people-group-policy' => ['People and support', 'Group Policy', ['admin.gpo.index', 'admin.gpo.setup'], 'Turn on Group Policy by connecting a Samba AD domain, then read and manage Group Policy objects from DMS.'],
        '31-people-remote-support' => ['People and support', 'Remote support', ['admin.remote.sessions', 'admin.remote.links', 'admin.remote.rules'], 'Keep a record of every remote session, link computers to your remote tool, and decide when users must agree.'],
        '32-people-helpdesk' => ['People and support', 'Helpdesk', ['admin.helpdesk.index', 'admin.helpdesk.kb', 'admin.helpdesk.reports', 'admin.helpdesk.settings'], 'Work through the ticket queue, open and handle a ticket, write knowledge base articles, read reports and set service targets.'],
        '33-rooms-rooms' => ['Rooms and network', 'Rooms', ['admin.classroom.index', 'admin.classroom.calendar', 'admin.classroom.profiles'], 'See every room live, control its PCs during a class, book sessions on the calendar, and set room profiles.'],
        '34-rooms-network' => ['Rooms and network', 'Network', ['admin.network.index', 'admin.network.subnets', 'admin.network.switches', 'admin.network.unknown'], 'See which subnets, switches and unknown devices are on your network, and find any address.'],
        '35-rooms-printing' => ['Rooms and network', 'Printing', ['admin.printing.index', 'admin.printing.printers.index'], 'Put printers on PCs automatically, and see whether each PC received them.'],
        '36-records-audit-logs' => ['Records and help', 'Audit logs', ['admin.audit'], 'Find out who changed what and when, using the tamper-evident audit log, its filters and the detail view of each entry.'],
        '37-records-docs-notes' => ['Records and help', 'Documentation and admin notes', ['admin.notes'], 'Use the built-in documentation to look things up, and keep handover notes for your team.'],
        '38-settings-general' => ['Settings', 'All settings and General', ['admin.settings.all'], 'Find any settings page from one place, and learn what the General settings control.'],
        '39-settings-organization-branding' => ['Settings', 'Organization and branding', ['admin.settings.organization'], 'Describe your organization and give the console your own name, logo and colors.'],
        '40-settings-integrations' => ['Settings', 'Integrations', ['admin.integrations.index'], 'Connect DMS to your directory, single sign-on, monitoring, backup storage and other outside services.'],
        '41-settings-backups' => ['Settings', 'Backups and recovery', ['admin.backups.index'], 'Keep encrypted backups of the DMS server, check them automatically, and know how to restore.'],
        '42-settings-health-check' => ['Settings', 'Health check', ['admin.health-check'], 'Run a self-test of DMS and of one real PC, and read the result in plain words.'],
        '43-settings-config-history' => ['Settings', 'Configuration history', ['admin.config-history.index'], 'See every version of your policies and integration settings, compare them, and roll back safely.'],
        '44-settings-certificates' => ['Settings', 'Certificates and trust', ['admin.settings.certificates.index'], 'Understand the internal certificate authority, the agent trust root and how browsers and PCs come to trust DMS.'],
        '45-settings-users-roles' => ['Settings', 'Users and roles', ['admin.access.roles', 'admin.access.users', 'admin.access'], 'Create a role with only the permissions it needs, add a staff account, and protect sign-in with MFA.'],
    ];

    /** The folder that holds the MP4 files. */
    public static function folder(): string
    {
        return rtrim((string) config('dms.tutorials_path', storage_path('app/tutorials')), '/\\');
    }

    /**
     * Every video in catalog order, with whether its file is on this server.
     *
     * @return list<array{id: string, number: int, section: string, title: string, intro: string, route: string, installed: bool, size: int}>
     */
    public static function all(): array
    {
        $out = [];
        foreach (self::CATALOG as $id => [$section, $title, $routes, $intro]) {
            $path = self::path($id);
            $out[] = [
                'id' => $id,
                'number' => (int) substr($id, 0, 2),
                'section' => $section,
                'title' => $title,
                'intro' => $intro,
                'route' => $routes[0],
                'installed' => $path !== null,
                'size' => $path !== null ? (int) filesize($path) : 0,
            ];
        }

        return $out;
    }

    /**
     * The videos grouped by their sidebar section, in catalog order.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function bySection(): array
    {
        $groups = [];
        foreach (self::all() as $video) {
            $groups[$video['section']][] = $video;
        }

        return $groups;
    }

    /** True when the id is in the catalog (the only ids that are ever turned into a file name). */
    public static function exists(string $id): bool
    {
        return isset(self::CATALOG[$id]);
    }

    /** The file of a catalog video when it is on this server; null for an unknown id or a missing file. */
    public static function path(string $id): ?string
    {
        if (! self::exists($id)) {
            return null;
        }
        $path = self::folder().DIRECTORY_SEPARATOR.$id.'.mp4';

        return is_file($path) && is_readable($path) ? $path : null;
    }

    /**
     * The installed video that covers a page, for the "Watch the video" link in its page help.
     *
     * @return array{id: string, title: string}|null
     */
    public static function forRoute(?string $routeName): ?array
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }
        foreach (self::CATALOG as $id => [, $title, $routes]) {
            if (in_array($routeName, $routes, true) && self::path($id) !== null) {
                return ['id' => $id, 'title' => $title];
            }
        }

        return null;
    }
}

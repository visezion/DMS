<?php

namespace App\Support\Navigation;

use Illuminate\Support\Facades\Route;

/**
 * The single definition of the Settings hub (/admin/settings/all): twelve categories, each a card with the pages that
 * hold its settings. It is data only; nothing here changes what a page does or who may open it.
 *
 * Who sees an entry (NavContext::allows): the entry's own 'only'/'perm' gate AND the permission middleware of its route.
 * Because the route is checked too, the hub can never show a link that ends in a 403, and a page that gets a stricter
 * middleware later disappears from the hub by itself.
 *
 * 'route' may be a list of candidate route names (the first that exists is used); a category with 'pending' and no
 * resolvable entry is shown as "not available yet" instead of linking to a page that does not exist.
 */
final class SettingsCatalog
{
    /** @return list<array<string,mixed>> */
    public static function definition(): array
    {
        return [
            [
                'key' => 'organization', 'title' => 'Organization and branding', 'icon' => 'building-2',
                'description' => 'Who you are and how the console looks.',
                'entries' => [
                    self::e('General settings', 'Platform defaults, sign-in and MFA policy, environment and transport, enrollment and agent policy.', 'admin.settings', 'sliders-horizontal', ['only' => 'super', 'keywords' => 'platform sign-in mfa policy https url agent policy enrollment operations kill switch']),
                    self::e('Organization', 'Name, contact, time zone and locale of your organization.', 'admin.settings.organization', 'building-2', ['keywords' => 'company name timezone contact']),
                    self::e('Branding', 'Console name, logo, colors and favicon.', 'admin.settings.branding', 'palette', ['only' => 'super', 'keywords' => 'logo color color theme favicon']),
                ],
            ],
            [
                'key' => 'people', 'title' => 'People and access', 'icon' => 'users',
                'description' => 'Who can sign in, what they may do, and how they prove it.',
                'entries' => [
                    self::e('Users', 'Staff accounts, roles per user, activate or remove.', 'admin.access.users', 'users', ['only' => 'super', 'keywords' => 'accounts staff admins']),
                    self::e('Roles and permissions', 'What each role may open and change.', 'admin.access.roles', 'key-round', ['only' => 'super', 'keywords' => 'rbac permission']),
                    self::e('Directory sources (LDAP, OIDC)', 'Connect LDAP, Active Directory or OIDC single sign-on.', 'admin.directory.sources.index', 'contact', ['keywords' => 'ldap oidc sso active directory single sign-on']),
                    self::e('Sign-in and MFA policy', 'Require MFA, lockout and session rules (General settings, Security controls).', 'admin.settings', 'fingerprint', ['only' => 'super', 'keywords' => 'mfa two-factor password lockout session']),
                    self::e('Local admin passwords', 'Rotating local administrator passwords and who may reveal them.', 'admin.directory.laps.index', 'lock-keyhole', ['keywords' => 'laps local administrator']),
                    self::e('Windows sign-in', 'Let people sign in to Windows with their directory account: connections, limits and the sign-in service.', 'admin.identity.logon.settings', 'key-round', ['perm' => [['identity.logon.view']], 'keywords' => 'windows logon credential provider openldap samba domain tile']),
                    self::e('My profile and MFA', 'Your own name, language, password and MFA device.', 'admin.profile', 'user-cog', ['keywords' => 'account password mfa authenticator locale']),
                    self::e('My security keys', 'Passkeys and hardware keys for your own account.', 'admin.account.keys', 'key-round', ['keywords' => 'passkey webauthn yubikey']),
                ],
            ],
            [
                'key' => 'devices', 'title' => 'Devices and agents', 'icon' => 'monitor',
                'description' => 'Getting computers under management and keeping them connected.',
                'entries' => [
                    self::e('Enroll devices', 'Enrollment tokens and the install command for new computers.', 'admin.enroll-devices', 'plus', ['keywords' => 'enrollment token install']),
                    self::e('Agent delivery', 'Agent releases, installers and the backend connection test.', 'admin.agent', 'download', ['keywords' => 'installer msi release update push']),
                    self::e('Agent policy', 'Run-command enablement, download origins and package signature rules (General settings).', 'admin.settings', 'scroll-text', ['only' => 'super', 'keywords' => 'run command download origin signature inventory schedule']),
                    self::e('Branch relays', 'Register branch relays, issue their tokens and watch their status.', 'admin.relays.index', 'router', ['perm' => [['relays.view', 'relays.manage']], 'keywords' => 'relay branch office offline cache']),
                    self::e('Groups', 'Device groups used by policies, packages, updates and rooms.', 'admin.groups', 'layers'),
                ],
            ],
            [
                'key' => 'security', 'title' => 'Protection and security', 'icon' => 'shield-check',
                'description' => 'Freeze, application control, hardening and trust.',
                'entries' => [
                    self::e('Protection settings', 'Workstation protection (Freeze) defaults and the local override password.', 'admin.protection.settings', 'shield-check', ['keywords' => 'freeze deep freeze protection']),
                    self::e('Protection policies', 'What is protected on which computers, and what is kept.', 'admin.protection.policies', 'scroll-text', ['keywords' => 'freeze policy thaw']),
                    self::e('Protected drives and saved-data space', 'Which drives are protected and where data is kept.', 'admin.protection.volumes', 'hard-drive', ['keywords' => 'volume storage']),
                    self::e('Engine updates', 'Protection engine releases and rollout.', 'admin.protection.releases', 'refresh-cw', ['keywords' => 'release engine']),
                    self::e('Application control policies', 'Audit, then enforce, which programs may run (enforce is confirmed with your password).', 'admin.lockdown.policies', 'app-window', ['keywords' => 'lockdown applocker allowlist block']),
                    self::e('Security hardening', 'Security posture checks and the platform hardening checklist.', 'admin.security-hardening', 'shield', ['only' => 'super', 'keywords' => 'posture score command center']),
                    self::e('Certificates and trust', 'The internal certificate authority and the server certificate.', 'admin.settings.certificates.index', 'file-badge', ['perm' => [['platform.admin']], 'keywords' => 'ca tls https pki root']),
                ],
            ],
            [
                'key' => 'software', 'title' => 'Software and updates', 'icon' => 'package',
                'description' => 'What gets installed and when updates roll out.',
                'entries' => [
                    self::e('Software packages', 'Package catalog, versions and deployment defaults.', 'admin.packages', 'package', ['keywords' => 'install msi winget deploy']),
                    self::e('Policies', 'Configuration policies, their versions and assignments.', 'admin.policies', 'scroll-text'),
                    self::e('Policy catalog', 'The reusable settings policies are built from.', 'admin.catalog', 'book-open', ['only' => 'super']),
                    self::e('Update rings', 'Rings, deferrals and maintenance windows for Windows updates.', 'admin.patch.rings', 'refresh-cw', ['keywords' => 'patch windows update ring deferral']),
                ],
            ],
            [
                'key' => 'classrooms', 'title' => 'Classrooms', 'icon' => 'graduation-cap',
                'description' => 'Rooms, profiles and the timetable.',
                'entries' => [
                    self::e('Rooms', 'Rooms, their computers and layout.', 'admin.classroom.rooms', 'layout-grid', ['perm' => [['classroom.view', 'classroom.manage']]]),
                    self::e('Classroom profiles', 'What a lesson locks, allows and opens.', 'admin.classroom.profiles', 'sliders-horizontal', ['perm' => [['classroom.view', 'classroom.manage']], 'keywords' => 'lesson profile exam']),
                    self::e('Timetable', 'Scheduled lessons per room.', 'admin.classroom.timetable', 'calendar-clock', ['perm' => [['classroom.view', 'classroom.manage']], 'keywords' => 'schedule lesson']),
                ],
            ],
            [
                'key' => 'network', 'title' => 'Network', 'icon' => 'network',
                'description' => 'Subnets, SNMP credentials, vendor list and sweep opt-in.',
                'entries' => [
                    self::e('Network settings', 'SNMP credentials, OUI vendor import and the opt-in network sweep.', 'admin.network.settings', 'settings', ['keywords' => 'snmp oui sweep scan credentials vendor']),
                    self::e('Subnets', 'The networks DMS knows about.', 'admin.network.subnets', 'network'),
                ],
            ],
            [
                'key' => 'printing', 'title' => 'Printing', 'icon' => 'printer',
                'description' => 'Turn printing on, print servers and who manages printers.',
                'entries' => [
                    self::e('Printing settings', 'Turn printing on, choose who manages printers and the PaperCut client package.', 'admin.printing.settings', 'settings', ['perm' => [['printing.view']], 'keywords' => 'printer printing cups ipp papercut print server point and print']),
                    self::e('Print servers', 'The CUPS and Samba print servers your printers come from.', 'admin.printing.servers', 'printer', ['perm' => [['printing.view']], 'keywords' => 'cups ipp papercut printer samba smb queue']),
                ],
            ],
            [
                'key' => 'support', 'title' => 'Support', 'icon' => 'life-buoy',
                'description' => 'Helpdesk rules and remote support consent.',
                'entries' => [
                    self::e('Helpdesk settings', 'SLA targets, automatic tickets and the self-service link.', 'admin.helpdesk.settings', 'life-buoy', ['keywords' => 'sla self-service ticket auto']),
                    self::e('Remote support rules', 'When a session starts without asking the user, per device group.', 'admin.remote.rules', 'monitor-up', ['keywords' => 'consent meshcentral guacamole rustdesk unattended']),
                    self::e('Remote device links', 'Match devices to your remote-support tools.', 'admin.remote.links', 'plug'),
                ],
            ],
            [
                'key' => 'automation', 'title' => 'Automation and AI', 'icon' => 'bot',
                'description' => 'Workflows, approvals and AI helpers.',
                'entries' => [
                    self::e('Workflows', 'Create and publish workflows, their triggers and approval steps.', 'admin.automation.index', 'bot', ['keywords' => 'schedule trigger approval']),
                    self::e('AI helpers', 'What the AI helpers may read and suggest; which provider they use.', 'admin.automation.ai', 'sparkles', ['keywords' => 'llm ai provider model ollama']),
                    self::e('Endpoint intelligence and legacy tools', 'Legacy autonomy and remediation pages, still available.', 'admin.automation.legacy', 'history', ['keywords' => 'autonomy remediation intelligence']),
                ],
            ],
            [
                'key' => 'integrations', 'title' => 'Integrations and notifications', 'icon' => 'plug',
                'description' => 'Connectors and where alerts are sent.',
                'entries' => [
                    self::e('Integrations', 'Connectors: LDAP, OIDC, MeshCentral, Guacamole, NetBox, AI provider, mail and chat.', 'admin.integrations.index', 'plug', ['keywords' => 'connector ldap oidc meshcentral guacamole netbox llm slack teams webhook smtp']),
                    self::e('Notification routing', 'Which events go to which connector (on the Integrations page).', 'admin.integrations.index', 'bell', ['keywords' => 'alert notify email webhook outbox']),
                ],
            ],
            [
                'key' => 'backup', 'title' => 'Backup and recovery', 'icon' => 'hard-drive',
                'description' => 'Backups of the DMS database and settings, and how to restore them.',
                'pending' => 'Not available yet.',
                'entries' => [
                    self::e('Backups and restore drills', 'Server self-backup: target, schedule, encryption key, verify and restore drills.', ['admin.backups.index'], 'hard-drive', ['perm' => [['backup.view', 'backup.manage']], 'platform_scope' => true, 'keywords' => 'backup restore disaster recovery dr s3 sftp archive']),
                    self::e('Endpoint file backup', 'Optional backup of files on managed computers.', 'admin.backups.endpoints', 'database', ['perm' => [['endpoint_backup.manage']], 'keywords' => 'restic endpoint files']),
                    self::e('Configuration history', 'Versions of your settings, what changed, and rollback.', 'admin.config-history.index', 'history', ['perm' => [['config.history.view', 'config.history.rollback']], 'keywords' => 'rollback diff versions']),
                ],
            ],
            [
                'key' => 'system', 'title' => 'System', 'icon' => 'server',
                'description' => 'Platform, organizations (tenants) and the audit trail.',
                'entries' => [
                    self::e('Platform settings', 'Environment, HTTPS address and operations controls (General settings).', 'admin.settings', 'server', ['only' => 'super', 'keywords' => 'environment https posture']),
                    self::e('Organizations (tenants)', 'Create organizations and switch which one you manage.', 'admin.saas.tenants', 'building-2', ['only' => 'saas', 'keywords' => 'tenancy tenant switch saas']),
                    self::e('Platform dashboard', 'Fleet totals across organizations.', 'admin.saas.dashboard', 'server', ['only' => 'saas']),
                    self::e('Health check', 'Self-test of the server and a test PC, after every upgrade and every day.', 'admin.health-check', 'heart-pulse', ['perm' => [['settings.manage']], 'keywords' => 'self test upgrade diagnose status check']),
                    self::e('Audit logs', 'Who changed what, and when.', 'admin.audit', 'history', ['keywords' => 'log history trail']),
                    self::e('Documentation', 'Functions guide and operator documentation.', 'admin.docs', 'book-open'),
                ],
            ],
        ];
    }

    /**
     * The catalogue for one user: entries filtered (route resolved, permission and platform gates applied), empty
     * categories dropped (a 'pending' category stays, flagged, so the owner can see what is coming).
     *
     * @return list<array<string,mixed>>
     */
    public static function visible(NavContext $ctx): array
    {
        $out = [];
        foreach (self::definition() as $category) {
            $entries = [];
            $resolvedAny = false;
            foreach ($category['entries'] as $entry) {
                $route = self::resolveRoute($entry['route']);
                if ($route === null) {
                    continue;
                }
                $resolvedAny = true;
                $entry['route'] = $route;
                if (! $ctx->allows($entry)) {
                    continue;
                }
                $entry['url'] = route($route);
                $entries[] = $entry;
            }

            $category['entries'] = $entries;
            $category['pending'] = ! $resolvedAny ? ($category['pending'] ?? null) : null;
            if ($entries === [] && $category['pending'] === null) {
                continue;
            }
            $out[] = $category;
        }

        return $out;
    }

    /**
     * Every route name the catalogue can link to (for the "no dead links" test); candidates that do not exist yet are skipped.
     *
     * @return list<string>
     */
    public static function routeNames(): array
    {
        $names = [];
        foreach (self::definition() as $category) {
            foreach ($category['entries'] as $entry) {
                $route = self::resolveRoute($entry['route']);
                if ($route !== null) {
                    $names[] = $route;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @param string|list<string> $candidates */
    private static function resolveRoute(string|array $candidates): ?string
    {
        foreach ((array) $candidates as $name) {
            if (Route::has($name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param  string|list<string>  $route
     * @param  array<string,mixed>  $extra  only, perm, keywords
     * @return array<string,mixed>
     */
    private static function e(string $label, string $description, string|array $route, string $icon, array $extra = []): array
    {
        return array_merge(['label' => $label, 'description' => $description, 'route' => $route, 'icon' => $icon, 'only' => null, 'perm' => [], 'keywords' => '', 'platform_scope' => false], $extra);
    }
}

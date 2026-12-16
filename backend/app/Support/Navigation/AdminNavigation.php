<?php

namespace App\Support\Navigation;

use App\Support\Protection\Navigation as ProtectionNavigation;
use Closure;

/**
 * The single definition of the admin sidebar. One array feeds the desktop sidebar and the mobile drawer (both render
 * resources/views/partials/admin-nav.blade.php), the topbar breadcrumb and the navigation tests, so they cannot drift apart.
 *
 * Gates (kept exactly as the old hand-written sidebar had them):
 *   'perm' => [['a.read','a.write'], ['b.view']]   every inner list must be satisfied; inside a list ANY slug is enough
 *                                                   (super-admins pass everything, that is what the $can callback does)
 *   'only' => 'super' | 'saas' | 'intel'            platform flags the layout works out (super-admin, SaaS tenant manager,
 *                                                   Endpoint Intelligence enabled and the user holds one of its permissions)
 * An item with neither is shown to every signed-in admin.
 *
 * Active state uses Laravel route-name patterns (request()->routeIs), the same ones the old sidebar used.
 */
final class AdminNavigation
{
    /** @return list<array<string,mixed>> */
    public static function definition(): array
    {
        $devices = [['devices.read', 'devices.write']];

        return [
            [
                'key' => 'overview', 'label' => null, 'icon' => 'layout-dashboard', 'flat' => true, 'items' => [
                    self::item('overview', 'Overview', 'admin.dashboard', ['admin.dashboard'], 'layout-dashboard'),
                    // Hidden once every required setup step is done; it comes back if one stops being done.
                    self::item('getting-started', 'Getting started', 'admin.getting-started', ['admin.getting-started*'], 'list-checks', ['unless' => 'setup_complete']),
                ],
            ],
            [
                'key' => 'devices', 'label' => 'Devices', 'icon' => 'monitor', 'items' => [
                    self::item('enroll', 'Enroll devices', 'admin.enroll-devices', ['admin.enroll-devices*'], 'plus', ['perm' => [['devices.write']]]),
                    self::item('devices', 'All devices', 'admin.devices', ['admin.devices', 'admin.devices.show', 'admin.devices.live', 'admin.devices.update', 'admin.devices.delete', 'admin.devices.reenroll'], 'monitor', ['perm' => $devices]),
                    self::item('groups', 'Groups', 'admin.groups', ['admin.groups*'], 'layers', ['perm' => [['groups.read', 'groups.write']]]),
                    self::item('power', 'Power schedules', 'admin.power.index', ['admin.power*'], 'power', ['perm' => [['power.view', 'power.manage']], 'data' => 'data-power-nav']),
                    self::item('relays', 'Branch relays', 'admin.relays.index', ['admin.relays*'], 'router', ['perm' => [['relays.view', 'relays.manage']], 'data' => 'data-relays-nav']),
                    self::item('assets', 'Inventory and assets', 'admin.assets', ['admin.assets*'], 'boxes', ['perm' => $devices, 'children' => [
                        self::child('Asset overview', 'admin.assets', ['admin.assets']),
                        self::child('Hardware', 'admin.assets.hardware', ['admin.assets.hardware']),
                        self::child('Software', 'admin.assets.software', ['admin.assets.software']),
                        self::child('Clients', 'admin.assets.clients', ['admin.assets.clients']),
                        self::child('Asset register', 'admin.assets.register', ['admin.assets.register*', 'admin.assets.licences', 'admin.assets.planning', 'admin.assets.reports'], ['perm' => [['assets.view']], 'data' => 'data-asset-register-nav']),
                    ]]),
                ],
            ],
            [
                'key' => 'protection', 'label' => ProtectionNavigation::SECTION_LABEL, 'icon' => 'shield-check', 'data' => 'data-protection-nav',
                'perm' => [['protection.view']],
                'items' => self::protectionItems(),
            ],
            [
                'key' => 'software', 'label' => 'Software and updates', 'icon' => 'package', 'items' => [
                    self::item('packages', 'Software packages', 'admin.packages', ['admin.packages*'], 'package', ['perm' => [['packages.read', 'packages.write']]]),
                    self::item('policies', 'Policies', 'admin.policies', ['admin.policies*'], 'scroll-text', ['perm' => [['policies.read', 'policies.write']], 'children' => [
                        self::child('Policies', 'admin.policies', ['admin.policies*']),
                        self::child('Policy catalog', 'admin.catalog', ['admin.catalog*'], ['only' => 'super']),
                        self::child('Policy categories', 'admin.policy-categories', ['admin.policy-categories*'], ['only' => 'super']),
                    ]]),
                    self::item('patch', 'Updates', 'admin.patch.index', ['admin.patch*'], 'refresh-cw', ['perm' => [['patch.view']], 'data' => 'data-patch-nav']),
                    self::item('software-usage', 'Software usage', 'admin.software-usage.index', ['admin.software-usage*'], 'activity', ['perm' => [['software_usage.view']]]),
                    self::item('imaging', 'Windows images', 'admin.imaging.index', ['admin.imaging*'], 'hard-drive', ['perm' => [['imaging.view']], 'data' => 'data-imaging-nav']),
                    self::item('jobs', 'Jobs', 'admin.jobs', ['admin.jobs*'], 'list-checks', ['perm' => [['jobs.read']]]),
                    self::item('agent', 'Agent delivery', 'admin.agent', ['admin.agent*'], 'download', ['perm' => [['jobs.write']]]),
                ],
            ],
            [
                'key' => 'security', 'label' => 'Security', 'icon' => 'shield', 'items' => [
                    self::item('lockdown', 'Application control', 'admin.lockdown.index', ['admin.lockdown*'], 'app-window', ['perm' => [['app_control.view']], 'data' => 'data-lockdown-nav']),
                    self::item('hardening', 'Security hardening', 'admin.security-hardening', ['admin.security-hardening*', 'admin.security-command-center*'], 'shield-check', ['only' => 'super']),
                ],
            ],
            [
                // One Automation area: workflows and AI helpers first, then the Endpoint intelligence pages (links kept, same permission and
                // 'intel' gates) and the legacy autonomy/remediation pages, which still work and are labelled Legacy.
                'key' => 'automation', 'label' => 'Automation', 'icon' => 'bot', 'data' => 'data-automation-nav', 'items' => [
                    self::item('auto-workflows', 'Workflows', 'admin.automation.index', ['admin.automation.index', 'admin.automation.workflows*', 'admin.automation.legacy'], 'bot', ['perm' => [['automation.view']]]),
                    self::item('auto-runs', 'Runs and approvals', 'admin.automation.runs', ['admin.automation.runs*'], 'history', ['perm' => [['automation.view']]]),
                    self::item('auto-ai', 'AI helpers', 'admin.automation.ai', ['admin.automation.ai*'], 'sparkles', ['perm' => [['ai.use']]]),
                    self::item('ei-health', 'Fleet health', 'admin.intelligence.health', ['admin.intelligence.health*'], 'heart-pulse', ['only' => 'intel', 'perm' => [['health.read']]]),
                    self::item('ei-risk', 'Risk dashboard', 'admin.intelligence.risk', ['admin.intelligence.risk*'], 'shield-alert', ['only' => 'intel', 'perm' => [['risk.read']]]),
                    self::item('ei-incidents', 'Incidents', 'admin.intelligence.incidents', ['admin.intelligence.incidents*'], 'siren', ['only' => 'intel', 'perm' => [['incidents.read']]]),
                    self::item('ei-assistant', 'Assistant', 'admin.intelligence.assistant', ['admin.intelligence.assistant*'], 'sparkles', ['only' => 'intel', 'perm' => [['assistant.use']]]),
                    self::item('ei-remediation', 'Remediation', 'admin.intelligence.remediation', ['admin.intelligence.remediation*'], 'wrench', ['only' => 'intel', 'perm' => [['remediation.read']], 'badge' => 'Legacy']),
                    self::item('ei-actions', 'Action history', 'admin.intelligence.actions', ['admin.intelligence.actions*'], 'history', ['only' => 'intel', 'perm' => [['remediation.read']], 'badge' => 'Legacy']),
                    self::item('ei-approvals', 'Approvals', 'admin.intelligence.approvals', ['admin.intelligence.approvals*'], 'circle-check', ['only' => 'intel', 'perm' => [['remediation.approve']], 'badge' => 'Legacy']),
                    self::item('ei-autonomy', 'Autonomy', 'admin.intelligence.autonomy', ['admin.intelligence.autonomy*'], 'sliders-horizontal', ['only' => 'intel', 'perm' => [['autonomy.manage']], 'badge' => 'Legacy']),
                    self::item('ei-decisions', 'Autonomous decisions', 'admin.intelligence.autonomous.decisions', ['admin.intelligence.autonomous.decisions*'], 'gavel', ['only' => 'intel', 'perm' => [['autonomous.read']], 'badge' => 'Legacy']),
                    self::item('ei-auto-policies', 'Autonomous policies', 'admin.intelligence.autonomous.policies', ['admin.intelligence.autonomous.policies*'], 'scroll-text', ['only' => 'intel', 'perm' => [['autonomous.manage']], 'badge' => 'Legacy']),
                    self::item('ei-mappings', 'Risk mappings', 'admin.intelligence.autonomous.mappings', ['admin.intelligence.autonomous.mappings*'], 'list-checks', ['only' => 'intel', 'perm' => [['autonomous.manage']], 'badge' => 'Legacy']),
                    self::item('ei-catalog', 'Action catalog', 'admin.intelligence.autonomous.catalog', ['admin.intelligence.autonomous.catalog*'], 'book-open', ['only' => 'intel', 'perm' => [['autonomous.manage']], 'badge' => 'Legacy']),
                    self::item('ei-simulate', 'Simulation', 'admin.intelligence.autonomous.simulate', ['admin.intelligence.autonomous.simulate*'], 'flask-conical', ['only' => 'intel', 'perm' => [['autonomous.manage']], 'badge' => 'Legacy']),
                ],
            ],
            [
                'key' => 'people', 'label' => 'People and support', 'icon' => 'users', 'items' => [
                    self::item('directory', 'Directory', 'admin.directory.index', ['admin.directory*'], 'contact', ['perm' => [['directory.view']], 'data' => 'data-directory-nav']),
                    self::item('identity-logon', 'Windows sign-in', 'admin.identity.logon.activity', ['admin.identity.logon*'], 'activity', ['perm' => [['identity.logon.view']], 'data' => 'data-identity-logon-nav']),
                    self::item('group-policy', 'Group Policy', 'admin.gpo.index', ['admin.gpo*'], 'scroll-text', ['only' => 'gpo', 'perm' => [['gpo.view']], 'data' => 'data-gpo-nav']),
                    self::item('remote', 'Remote support', 'admin.remote.sessions', ['admin.remote*'], 'monitor-up', ['perm' => [['remote.view']], 'data' => 'data-remote-nav']),
                    self::item('helpdesk', 'Helpdesk', 'admin.helpdesk.index', ['admin.helpdesk*'], 'life-buoy', ['perm' => [['helpdesk.view']], 'data' => 'data-helpdesk-nav']),
                ],
            ],
            [
                'key' => 'rooms', 'label' => 'Rooms and network', 'icon' => 'graduation-cap', 'items' => [
                    self::item('classroom', 'Rooms', 'admin.classroom.index', ['admin.classroom*'], 'graduation-cap', ['perm' => [['classroom.view', 'classroom.teach', 'classroom.manage']], 'data' => 'data-classroom-nav']),
                    self::item('network', 'Network', 'admin.network.index', ['admin.network*'], 'network', ['perm' => [['network.view']], 'data' => 'data-network-nav']),
                    self::item('printing', 'Printing', 'admin.printing.index', ['admin.printing*'], 'printer', ['perm' => [['printing.view']], 'data' => 'data-printing-nav']),
                ],
            ],
            [
                'key' => 'records', 'label' => 'Records and help', 'icon' => 'file-text', 'items' => [
                    self::item('audit', 'Audit logs', 'admin.audit', ['admin.audit*'], 'history', ['perm' => [['audit.read']]]),
                    self::item('docs', 'Documentation', 'admin.docs', ['admin.docs*'], 'book-open'),
                    self::item('notes', 'Admin notes', 'admin.notes', ['admin.notes*'], 'notebook-pen'),
                ],
            ],
            [
                'key' => 'settings', 'label' => 'Settings', 'icon' => 'settings', 'only' => 'super', 'items' => [
                    // The hub lists every settings screen of every module, filtered to what the user may open (SettingsCatalog).
                    self::item('settings-all', 'All settings', 'admin.settings.all', ['admin.settings.all'], 'layout-grid'),
                    self::item('settings', 'General', 'admin.settings', ['admin.settings'], 'sliders-horizontal'),
                    self::item('organization', 'Organization', 'admin.settings.organization', ['admin.settings.organization*'], 'building-2'),
                    self::item('branding', 'Branding', 'admin.settings.branding', ['admin.settings.branding*'], 'palette'),
                    self::item('integrations', 'Integrations', 'admin.integrations.index', ['admin.integrations*'], 'plug'),
                    self::item('backups', 'Backups and recovery', 'admin.backups.index', ['admin.backups*'], 'hard-drive', ['perm' => [['backup.view', 'backup.manage']], 'data' => 'data-backups-nav']),
                    self::item('health-check', 'Health check', 'admin.health-check', ['admin.health-check*'], 'heart-pulse', ['perm' => [['settings.manage']], 'data' => 'data-health-nav']),
                    self::item('config-history', 'Configuration history', 'admin.config-history.index', ['admin.config-history*'], 'history', ['perm' => [['config.history.view', 'config.history.rollback']]]),
                    // The page itself requires platform.admin (it manages the internal CA), so the link is only shown to platform admins.
                    self::item('certificates', 'Certificates and trust', 'admin.settings.certificates.index', ['admin.settings.certificates*'], 'file-badge', ['perm' => [['platform.admin']]]),
                    self::item('users', 'Users', 'admin.access.users', ['admin.access', 'admin.access.users*'], 'users'),
                    self::item('roles', 'Roles', 'admin.access.roles', ['admin.access.roles*', 'admin.access.permissions*'], 'key-round'),
                ],
            ],
            [
                'key' => 'platform', 'label' => 'Platform', 'icon' => 'server', 'only' => 'saas', 'items' => [
                    self::item('saas-dashboard', 'SaaS dashboard', 'admin.saas.dashboard', ['admin.saas.dashboard*'], 'server'),
                    self::item('saas-tenants', 'SaaS tenants', 'admin.saas.tenants', ['admin.saas.tenants*'], 'building-2'),
                ],
            ],
        ];
    }

    /**
     * The definition filtered for one user, with the active item and group marked.
     *
     * @param  Closure(array<int,string>|string):bool  $can  true when the user holds ANY of the given permission slugs
     * @param  array{super?:bool,saas?:bool,intel?:bool}  $flags
     * @param  Closure(string...):bool|null  $routeIs  defaults to request()->routeIs
     * @return list<array<string,mixed>>
     */
    public static function visible(Closure $can, array $flags = [], ?Closure $routeIs = null): array
    {
        $routeIs ??= fn (string ...$patterns): bool => $patterns !== [] && request()->routeIs(...$patterns);
        $out = [];

        foreach (self::definition() as $group) {
            if (! self::allowed($group, $can, $flags)) {
                continue;
            }

            $items = [];
            foreach ($group['items'] as $item) {
                if (! self::allowed($item, $can, $flags)) {
                    continue;
                }
                $children = [];
                foreach ($item['children'] as $child) {
                    if (self::allowed($child, $can, $flags)) {
                        $child['active'] = $routeIs(...$child['patterns']);
                        $children[] = $child;
                    }
                }
                $item['children'] = $children;
                $item['active'] = $routeIs(...$item['patterns'])
                    || collect($children)->contains(fn (array $c): bool => $c['active']);
                $items[] = $item;
            }

            if ($items === []) {
                continue;
            }

            $group['items'] = $items;
            $group['active'] = collect($items)->contains(fn (array $i): bool => $i['active']);
            $out[] = $group;
        }

        return $out;
    }

    /**
     * Group and item of the current page, for the topbar breadcrumb.
     *
     * @param  list<array<string,mixed>>  $visible  result of visible()
     * @return array{group:?string,item:?string}
     */
    public static function current(array $visible): array
    {
        foreach ($visible as $group) {
            foreach ($group['items'] as $item) {
                if ($item['active']) {
                    return ['group' => $group['label'], 'item' => $item['label']];
                }
            }
        }

        return ['group' => null, 'item' => null];
    }

    /**
     * Every route name the navigation links to (for the "no dead links" test).
     *
     * @return list<string>
     */
    public static function routeNames(): array
    {
        $names = [];
        foreach (self::definition() as $group) {
            foreach ($group['items'] as $item) {
                $names[] = $item['route'];
                foreach ($item['children'] as $child) {
                    $names[] = $child['route'];
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @param array<string,mixed> $node */
    private static function allowed(array $node, Closure $can, array $flags): bool
    {
        $only = $node['only'] ?? null;
        if ($only !== null && empty($flags[$only])) {
            return false;
        }
        $unless = $node['unless'] ?? null;
        if ($unless !== null && ! empty($flags[$unless])) {
            return false;
        }
        foreach ($node['perm'] ?? [] as $anyOf) {
            if (! $can($anyOf)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $patterns
     * @param  array<string,mixed>  $extra  perm, only, data, badge, children
     * @return array<string,mixed>
     */
    private static function item(string $key, string $label, string $route, array $patterns, string $icon, array $extra = []): array
    {
        $item = array_merge([
            'key' => $key, 'label' => $label, 'route' => $route, 'fragment' => null, 'patterns' => $patterns,
            'icon' => $icon, 'icon_raw' => null, 'children' => [], 'badge' => null, 'data' => null, 'more' => false,
        ], $extra);
        // Legacy pages stay reachable but are listed after the primary ones, collapsed under "More" (admin-nav partial).
        $item['more'] = $item['more'] || $item['badge'] === 'Legacy';

        return $item;
    }

    /**
     * @param  list<string>  $patterns
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private static function child(string $label, string $route, array $patterns, array $extra = []): array
    {
        return array_merge(['label' => $label, 'route' => $route, 'fragment' => null, 'patterns' => $patterns, 'data' => null], $extra);
    }

    /**
     * The Protection section keeps its own list (it also feeds the in-page tab strip); this maps it to the shared item shape.
     *
     * @return list<array<string,mixed>>
     */
    private static function protectionItems(): array
    {
        return array_map(function (array $p): array {
            return self::item('protection-'.$p['key'], $p['label'], $p['route'], $p['patterns'], 'shield-check', [
                'icon_raw' => $p['icon'],
                'children' => array_map(
                    fn (array $c): array => self::child($c['label'], $c['route'], $c['patterns'], ['fragment' => $c['fragment']]),
                    $p['children']
                ),
            ]);
        }, ProtectionNavigation::items());
    }
}

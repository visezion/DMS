<?php

namespace App\Support\Navigation;

use Illuminate\Support\Facades\Route;

/**
 * Secondary menus (tabs under the page header) for the areas whose pages do not draw their own: Settings, Automation,
 * Devices, Software, Security, Account, Records and Platform. Modules that already render their own tab strip (Helpdesk,
 * Remote support, Network, Classrooms, Updates, Application control, Workstation Protection, Assets, Directory, Access
 * control) are deliberately not listed here, so a page never shows two strips.
 *
 * The strip is drawn by <x-ui.page-header> (so it sits right under the header on every page) through <x-ui.module-menu>.
 * A tab is shown only when the user may open its page (NavContext::allows: the route's own permission middleware plus the
 * tab's 'only'/'perm'). A tab with no 'patterns' is a link out to a neighbouring module: it never claims to be the current page.
 */
final class ModuleMenus
{
    /** @return array<string,array{label:string,icon:string,tabs:list<array<string,mixed>>}> */
    public static function definition(): array
    {
        return [
            'settings' => [
                'label' => 'Settings', 'icon' => 'settings', 'tabs' => [
                    self::tab('All settings', 'admin.settings.all', ['admin.settings.all'], 'layout-grid'),
                    self::tab('General', 'admin.settings', ['admin.settings'], 'sliders-horizontal', ['only' => 'super']),
                    self::tab('Organization', 'admin.settings.organization', ['admin.settings.organization*'], 'building-2'),
                    self::tab('Branding', 'admin.settings.branding', ['admin.settings.branding*'], 'palette', ['only' => 'super']),
                    self::tab('Integrations', 'admin.integrations.index', ['admin.integrations*'], 'plug'),
                    self::tab('Certificates and trust', 'admin.settings.certificates.index', ['admin.settings.certificates*'], 'file-badge', ['perm' => [['platform.admin']]]),
                    self::tab('Users', 'admin.access.users', [], 'users', ['only' => 'super']),
                    self::tab('Roles', 'admin.access.roles', [], 'key-round', ['only' => 'super']),
                ],
            ],
            'automation' => [
                'label' => 'Automation', 'icon' => 'bot', 'tabs' => [
                    self::tab('Workflows', 'admin.automation.index', ['admin.automation.index', 'admin.automation.workflows*'], 'bot'),
                    self::tab('Runs and approvals', 'admin.automation.runs', ['admin.automation.runs*'], 'history'),
                    self::tab('AI helpers', 'admin.automation.ai', ['admin.automation.ai*'], 'sparkles'),
                    self::tab('Endpoint intelligence and legacy', 'admin.automation.legacy', ['admin.automation.legacy'], 'wrench'),
                ],
            ],
            'devices' => [
                'label' => 'Devices', 'icon' => 'monitor', 'tabs' => [
                    self::tab('All devices', 'admin.devices', ['admin.devices', 'admin.devices.show', 'admin.devices.live', 'admin.devices.update', 'admin.devices.delete', 'admin.devices.reenroll'], 'monitor'),
                    self::tab('Enroll devices', 'admin.enroll-devices', ['admin.enroll-devices*'], 'plus'),
                    self::tab('Groups', 'admin.groups', ['admin.groups*'], 'layers'),
                    self::tab('Branch relays', 'admin.relays.index', ['admin.relays*'], 'router', ['perm' => [['relays.view', 'relays.manage']]]),
                    self::tab('Inventory and assets', 'admin.assets', [], 'boxes'),
                ],
            ],
            'software' => [
                'label' => 'Software and updates', 'icon' => 'package', 'tabs' => [
                    self::tab('Packages', 'admin.packages', ['admin.packages*'], 'package'),
                    self::tab('Policies', 'admin.policies', ['admin.policies*'], 'scroll-text'),
                    self::tab('Policy catalog', 'admin.catalog', ['admin.catalog*'], 'book-open', ['only' => 'super']),
                    self::tab('Policy categories', 'admin.policy-categories', ['admin.policy-categories*'], 'list-checks', ['only' => 'super']),
                    self::tab('Jobs', 'admin.jobs', ['admin.jobs*'], 'list-checks'),
                    self::tab('Agent delivery', 'admin.agent', ['admin.agent*'], 'download'),
                    self::tab('Updates', 'admin.patch.index', [], 'refresh-cw'),
                ],
            ],
            'security' => [
                'label' => 'Security', 'icon' => 'shield', 'tabs' => [
                    self::tab('Security hardening', 'admin.security-hardening', ['admin.security-hardening*', 'admin.security-command-center*'], 'shield-check', ['only' => 'super']),
                    self::tab('Application control', 'admin.lockdown.index', [], 'app-window'),
                    self::tab('Workstation protection', 'admin.protection.overview', [], 'shield-check'),
                    self::tab('Certificates and trust', 'admin.settings.certificates.index', [], 'file-badge', ['perm' => [['platform.admin']]]),
                    self::tab('Audit logs', 'admin.audit', [], 'history'),
                ],
            ],
            'account' => [
                'label' => 'Account', 'icon' => 'user', 'tabs' => [
                    self::tab('Profile and MFA', 'admin.profile', ['admin.profile*'], 'user-cog'),
                    self::tab('Security keys', 'admin.account.keys', ['admin.account.keys*'], 'key-round'),
                ],
            ],
            'records' => [
                'label' => 'Records and help', 'icon' => 'file-text', 'tabs' => [
                    self::tab('Audit logs', 'admin.audit', ['admin.audit*'], 'history'),
                    self::tab('Documentation', 'admin.docs', ['admin.docs*'], 'book-open'),
                    self::tab('Getting started', 'admin.getting-started', ['admin.getting-started*'], 'circle-help'),
                    self::tab('Admin notes', 'admin.notes', ['admin.notes*'], 'notebook-pen'),
                ],
            ],
            'platform' => [
                'label' => 'Platform', 'icon' => 'server', 'tabs' => [
                    self::tab('SaaS dashboard', 'admin.saas.dashboard', ['admin.saas.dashboard*'], 'server', ['only' => 'saas']),
                    self::tab('SaaS tenants', 'admin.saas.tenants', ['admin.saas.tenants*'], 'building-2', ['only' => 'saas']),
                ],
            ],
        ];
    }

    /**
     * The menu of the current page for this user, or null when the page belongs to no listed module (or only one tab
     * would remain, which is not a menu).
     *
     * @return array{key:string,label:string,items:list<array<string,mixed>>}|null
     */
    public static function forRoute(?string $currentRoute, NavContext $ctx): ?array
    {
        if ($currentRoute === null || $currentRoute === '') {
            return null;
        }

        foreach (self::definition() as $key => $menu) {
            $isCurrent = false;
            foreach ($menu['tabs'] as $tab) {
                if ($tab['patterns'] !== [] && self::matches($currentRoute, $tab['patterns'])) {
                    $isCurrent = true;
                    break;
                }
            }
            if (! $isCurrent) {
                continue;
            }

            $items = [];
            foreach ($menu['tabs'] as $tab) {
                if (! Route::has($tab['route']) || ! $ctx->allows($tab)) {
                    continue;
                }
                $items[] = [
                    'label' => $tab['label'], 'url' => route($tab['route']), 'icon' => $tab['icon'],
                    'active' => $tab['patterns'] !== [] && self::matches($currentRoute, $tab['patterns']),
                ];
            }

            return count($items) > 1 ? ['key' => $key, 'label' => $menu['label'], 'items' => $items] : null;
        }

        return null;
    }

    /** @return list<string> every route name the menus link to (for the "no dead links" test) */
    public static function routeNames(): array
    {
        $names = [];
        foreach (self::definition() as $menu) {
            foreach ($menu['tabs'] as $tab) {
                $names[] = $tab['route'];
            }
        }

        return array_values(array_unique($names));
    }

    /** @param list<string> $patterns */
    private static function matches(string $route, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (\Illuminate\Support\Str::is($pattern, $route)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $patterns
     * @param  array<string,mixed>  $extra  only, perm
     * @return array<string,mixed>
     */
    private static function tab(string $label, string $route, array $patterns, string $icon, array $extra = []): array
    {
        return array_merge(['label' => $label, 'route' => $route, 'patterns' => $patterns, 'icon' => $icon, 'only' => null, 'perm' => []], $extra);
    }
}

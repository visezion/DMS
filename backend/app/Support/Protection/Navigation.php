<?php

namespace App\Support\Protection;

/**
 * Workstation Protection navigation, grouped by what people use it for. One list feeds the desktop sidebar, the mobile
 * sidebar and the in-page tab strip, so the three can never drift apart.
 *
 * Five top items; each one lists the pages that live under it (`children`). Every route still exists under its own name and
 * URL: a page that is not a top item is reached through its group's second row.
 */
final class Navigation
{
    public const SECTION_LABEL = 'Workstation Protection';

    /**
     * @return list<array{key:string,label:string,route:string,patterns:list<string>,icon:string,children:list<array{label:string,route:string,fragment:?string,patterns:list<string>}>}>
     */
    public static function items(): array
    {
        return [
            [
                'key' => 'overview',
                'label' => 'Overview',
                'route' => 'admin.protection.overview',
                'patterns' => ['admin.protection.overview'],
                'icon' => '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="3" width="8" height="5" rx="1.5"/><rect x="13" y="10" width="8" height="11" rx="1.5"/><rect x="3" y="13" width="8" height="8" rx="1.5"/>',
                'children' => [],
            ],
            [
                'key' => 'computers',
                'label' => 'Computers',
                'route' => 'admin.protection.devices',
                'patterns' => ['admin.protection.devices*', 'admin.protection.groups*', 'admin.protection.recovery*', 'admin.protection.actions*', 'admin.protection.batches*', 'admin.protection.commands*', 'admin.protection.approvals*'],
                'icon' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/><path d="m9.5 10 1.8 1.8L14.5 8.5"/>',
                'children' => [
                    ['label' => 'All computers', 'route' => 'admin.protection.devices', 'fragment' => null, 'patterns' => ['admin.protection.devices*', 'admin.protection.actions*', 'admin.protection.batches*', 'admin.protection.commands*']],
                    ['label' => 'Rooms and groups', 'route' => 'admin.protection.groups', 'fragment' => null, 'patterns' => ['admin.protection.groups*']],
                    ['label' => 'Recovery codes', 'route' => 'admin.protection.recovery', 'fragment' => null, 'patterns' => ['admin.protection.recovery*']],
                ],
            ],
            [
                'key' => 'maintenance',
                'label' => 'Maintenance',
                'route' => 'admin.protection.schedules',
                'patterns' => ['admin.protection.schedules*', 'admin.protection.blackouts*'],
                'icon' => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M8 2v4M16 2v4M3 10h18"/><path d="M12 13v3l2 1"/>',
                'children' => [
                    ['label' => 'Scheduled maintenance', 'route' => 'admin.protection.schedules', 'fragment' => null, 'patterns' => ['admin.protection.schedules*', 'admin.protection.blackouts*']],
                ],
            ],
            [
                'key' => 'settings',
                'label' => 'Settings',
                'route' => 'admin.protection.policies',
                'patterns' => ['admin.protection.policies*', 'admin.protection.volumes*', 'admin.protection.storage*', 'admin.protection.releases*', 'admin.protection.settings*', 'admin.protection.readiness*'],
                'icon' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9 7 7M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/>',
                'children' => [
                    ['label' => 'Policies', 'route' => 'admin.protection.policies', 'fragment' => null, 'patterns' => ['admin.protection.policies*']],
                    ['label' => 'Engine updates', 'route' => 'admin.protection.releases', 'fragment' => null, 'patterns' => ['admin.protection.releases*']],
                    ['label' => 'Protected drives', 'route' => 'admin.protection.volumes', 'fragment' => null, 'patterns' => ['admin.protection.volumes*']],
                    ['label' => 'Saved-data space', 'route' => 'admin.protection.storage', 'fragment' => null, 'patterns' => ['admin.protection.storage*']],
                    ['label' => 'Protection settings', 'route' => 'admin.protection.settings', 'fragment' => null, 'patterns' => ['admin.protection.settings*']],
                    ['label' => 'Native readiness', 'route' => 'admin.protection.readiness', 'fragment' => null, 'patterns' => ['admin.protection.readiness*']],
                ],
            ],
            [
                'key' => 'history',
                'label' => 'Reports and history',
                'route' => 'admin.protection.reports',
                'patterns' => ['admin.protection.reports*', 'admin.protection.events*'],
                'icon' => '<path d="M4 20h16"/><path d="M6 20v-6M11 20V6M16 20v-9M21 20V3"/>',
                'children' => [
                    ['label' => 'Reports', 'route' => 'admin.protection.reports', 'fragment' => null, 'patterns' => ['admin.protection.reports*']],
                    ['label' => 'History', 'route' => 'admin.protection.events', 'fragment' => null, 'patterns' => ['admin.protection.events*']],
                    // Approvals live on the recovery page; this is a shortcut to them, so it never claims to be the current page.
                    ['label' => 'Approvals', 'route' => 'admin.protection.recovery', 'fragment' => 'approvals', 'patterns' => []],
                ],
            ],
        ];
    }

    /**
     * Whether the current request belongs to the given item (its route name matches one of the patterns).
     *
     * @param  array{patterns:list<string>}  $item
     */
    public static function isActive(array $item): bool
    {
        return $item['patterns'] !== [] && request()->routeIs(...$item['patterns']);
    }

    /** The top item the current request belongs to, if any. */
    public static function activeItem(): ?array
    {
        foreach (self::items() as $item) {
            if (self::isActive($item)) {
                return $item;
            }
        }

        return null;
    }

    public static function url(array $child): string
    {
        return route($child['route']).($child['fragment'] ? '#'.$child['fragment'] : '');
    }

    public static function sectionActive(): bool
    {
        return request()->routeIs('admin.protection.*');
    }
}

<?php

namespace App\Support\Protection;

/**
 * The twelve Workstation Protection pages: one list feeds the desktop sidebar, the mobile sidebar and the
 * in-page tab strip, so the three can never drift apart.
 */
final class Navigation
{
    public const SECTION_LABEL = 'Workstation Protection';

    /**
     * @return list<array{key:string,label:string,route:string,patterns:list<string>,icon:string}>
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
            ],
            [
                'key' => 'devices',
                'label' => 'Protected Devices',
                'route' => 'admin.protection.devices',
                'patterns' => ['admin.protection.devices*', 'admin.protection.actions*', 'admin.protection.batches*', 'admin.protection.commands*', 'admin.protection.approvals*'],
                'icon' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/><path d="m9.5 10 1.8 1.8L14.5 8.5"/>',
            ],
            [
                'key' => 'groups',
                'label' => 'Groups',
                'route' => 'admin.protection.groups',
                'patterns' => ['admin.protection.groups*'],
                'icon' => '<path d="M16 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"/><path d="M8 12a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Z"/><path d="M2.5 20a5.5 5.5 0 0 1 11 0"/><path d="M13 20a5 5 0 0 1 8.5-3.5"/>',
            ],
            [
                'key' => 'policies',
                'label' => 'Policies',
                'route' => 'admin.protection.policies',
                'patterns' => ['admin.protection.policies*'],
                'icon' => '<path d="M4 7h16"/><path d="M4 17h16"/><path d="M7 7v10"/><path d="M17 7v10"/><circle cx="7" cy="11" r="2.5"/><circle cx="17" cy="13" r="2.5"/>',
            ],
            [
                'key' => 'volumes',
                'label' => 'Volume Management',
                'route' => 'admin.protection.volumes',
                'patterns' => ['admin.protection.volumes*'],
                'icon' => '<ellipse cx="12" cy="6" rx="8" ry="3"/><path d="M4 6v6c0 1.7 3.6 3 8 3s8-1.3 8-3V6"/><path d="M4 12v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
            ],
            [
                'key' => 'storage',
                'label' => 'Persistent Storage',
                'route' => 'admin.protection.storage',
                'patterns' => ['admin.protection.storage*'],
                'icon' => '<rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 16.5h.01M11 16.5h.01"/><path d="m5 13 2-8h10l2 8"/>',
            ],
            [
                'key' => 'schedules',
                'label' => 'Maintenance Schedules',
                'route' => 'admin.protection.schedules',
                'patterns' => ['admin.protection.schedules*', 'admin.protection.blackouts*'],
                'icon' => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M8 2v4M16 2v4M3 10h18"/><path d="M12 13v3l2 1"/>',
            ],
            [
                'key' => 'events',
                'label' => 'Protection Events',
                'route' => 'admin.protection.events',
                'patterns' => ['admin.protection.events*'],
                'icon' => '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
            ],
            [
                'key' => 'recovery',
                'label' => 'Recovery Management',
                'route' => 'admin.protection.recovery',
                'patterns' => ['admin.protection.recovery*'],
                'icon' => '<circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 8.2-8.2M16 7l3 3M14 9l2 2"/>',
            ],
            [
                'key' => 'releases',
                'label' => 'Engine & Driver Releases',
                'route' => 'admin.protection.releases',
                'patterns' => ['admin.protection.releases*'],
                'icon' => '<path d="M12 3 4 7l8 4 8-4-8-4Z"/><path d="M4 7v10l8 4 8-4V7"/><path d="M12 11v10"/>',
            ],
            [
                'key' => 'reports',
                'label' => 'Reports & Analytics',
                'route' => 'admin.protection.reports',
                'patterns' => ['admin.protection.reports*'],
                'icon' => '<path d="M4 20h16"/><path d="M6 20v-6M11 20V6M16 20v-9M21 20V3"/>',
            ],
            [
                'key' => 'settings',
                'label' => 'Protection Settings',
                'route' => 'admin.protection.settings',
                'patterns' => ['admin.protection.settings*'],
                'icon' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9 7 7M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/>',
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
        return request()->routeIs(...$item['patterns']);
    }

    public static function sectionActive(): bool
    {
        return request()->routeIs('admin.protection.*');
    }
}

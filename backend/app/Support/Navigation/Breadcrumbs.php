<?php

namespace App\Support\Navigation;

use Illuminate\Support\Str;

/**
 * The topbar trail on every page: Home > Group > Page. The group and page come from the sidebar definition
 * (AdminNavigation, the item that is active); a page that is not in the sidebar (profile, the Settings hub for a user who
 * has no Settings group, ...) falls back to the module menu that lists it (ModuleMenus), and finally to the page's own heading.
 */
final class Breadcrumbs
{
    /**
     * @param  list<array<string,mixed>>  $visible  AdminNavigation::visible() result
     * @return list<array{label:string,url:?string,current:bool,fallback?:bool}>
     */
    public static function trail(array $visible, ?string $route, ?string $fallbackLabel, string $homeUrl): array
    {
        $trail = [['label' => 'Home', 'url' => $homeUrl, 'current' => false]];

        foreach ($visible as $group) {
            foreach ($group['items'] as $item) {
                if (! $item['active']) {
                    continue;
                }
                if (! empty($group['flat']) || $group['label'] === null) {
                    // The Overview page is Home itself.
                    $trail[0]['current'] = true;

                    return $trail;
                }
                $first = $group['items'][0] ?? null;
                $trail[] = ['label' => (string) $group['label'], 'url' => $first && $first['route'] !== $item['route'] ? route($first['route']) : null, 'current' => false];
                $trail[] = ['label' => (string) $item['label'], 'url' => null, 'current' => true];

                return $trail;
            }
        }

        if ($route !== null) {
            foreach (ModuleMenus::definition() as $menu) {
                foreach ($menu['tabs'] as $tab) {
                    if ($tab['patterns'] !== [] && self::matches($route, $tab['patterns'])) {
                        $trail[] = ['label' => (string) $menu['label'], 'url' => null, 'current' => false];
                        $trail[] = ['label' => (string) $tab['label'], 'url' => null, 'current' => true];

                        return $trail;
                    }
                }
            }
        }

        if ($fallbackLabel !== null && $fallbackLabel !== '') {
            $trail[] = ['label' => $fallbackLabel, 'url' => null, 'current' => true, 'fallback' => true];
        } else {
            $trail[0]['current'] = true;
        }

        return $trail;
    }

    /** @param list<string> $patterns */
    private static function matches(string $route, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (Str::is($pattern, $route)) {
                return true;
            }
        }

        return false;
    }
}

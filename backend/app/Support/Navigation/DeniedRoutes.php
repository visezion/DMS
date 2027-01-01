<?php

namespace App\Support\Navigation;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * The dashboard addresses a signed-in user may not use, so the page can hide buttons and forms that would only answer
 * "Access denied". The server still refuses every such request: this only keeps the page honest for limited roles.
 *
 * A route is denied when one of its `permission:x` middleware is missing for the user, or when a menu or settings entry for
 * it is not allowed (NavContext::allows covers the Super Admin only pages whose controllers check that themselves). Super Admins get
 * an empty list, so nothing changes for them.
 *
 * Rows keep the route order, because the browser must pick the first route that matches, as Laravel does. An allowed route
 * is kept only when it could match the same address as a later denied one (for example /groups/create before
 * /groups/{groupId}); the others cannot change the answer and are left out.
 */
final class DeniedRoutes
{
    /** @return list<array{0:string,1:string,2:int}> [methods joined by "|", path regex without the base path, 1 denied / 0 allowed] */
    public static function forContext(NavContext $ctx): array
    {
        if ($ctx->user() === null || ! empty($ctx->flags()['super'])) {
            return [];
        }

        $deniedNames = self::menuDenied($ctx);
        $rows = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if ($uri !== 'admin' && ! str_starts_with($uri, 'admin/')) {
                continue;
            }
            $denied = isset($deniedNames[(string) $route->getName()]);
            if (! $denied) {
                foreach ($route->gatherMiddleware() as $middleware) {
                    if (is_string($middleware) && str_starts_with($middleware, 'permission:') && ! $ctx->can(substr($middleware, strlen('permission:')))) {
                        $denied = true;
                        break;
                    }
                }
            }
            $rows[] = ['route' => $route, 'methods' => array_values(array_diff($route->methods(), ['HEAD'])), 'denied' => $denied];
        }

        $out = [];
        foreach ($rows as $i => $row) {
            if (! $row['denied'] && ! self::shadowsLaterDenied($row, array_slice($rows, $i + 1))) {
                continue;
            }
            $out[] = [implode('|', $row['methods']), self::regex($row['route']), $row['denied'] ? 1 : 0];
        }

        foreach ($out as $row) {
            if ($row[2] === 1) {
                return $out;
            }
        }

        return [];
    }

    /** @return array<string,true> route names whose menu entry this user may not open */
    private static function menuDenied(NavContext $ctx): array
    {
        $names = [];
        $walk = function (array $nodes) use (&$walk, &$names, $ctx): void {
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }
                if (isset($node['route']) && is_string($node['route']) && (isset($node['only']) || ! empty($node['perm']) || ! empty($node['platform_scope'])) && ! $ctx->allows($node)) {
                    $names[$node['route']] = true;
                }
                $walk($node);
            }
        };
        $walk(AdminNavigation::definition());
        $walk(ModuleMenus::definition());
        // Settings pages whose controllers check the permission themselves (backups, endpoint file backup) are listed here.
        $walk(SettingsCatalog::definition());

        return $names;
    }

    /**
     * @param  array{route:RoutingRoute,methods:list<string>,denied:bool}  $row
     * @param  list<array{route:RoutingRoute,methods:list<string>,denied:bool}>  $later
     */
    private static function shadowsLaterDenied(array $row, array $later): bool
    {
        $mine = explode('/', $row['route']->uri());
        foreach ($later as $other) {
            if (! $other['denied'] || array_intersect($row['methods'], $other['methods']) === []) {
                continue;
            }
            $theirs = explode('/', $other['route']->uri());
            if (str_contains($row['route']->uri(), '?}') || str_contains($other['route']->uri(), '?}')) {
                return true;
            }
            if (count($mine) !== count($theirs)) {
                continue;
            }
            $overlap = true;
            foreach ($mine as $k => $segment) {
                if ($segment !== $theirs[$k] && ! str_contains($segment, '{') && ! str_contains($theirs[$k], '{')) {
                    $overlap = false;
                    break;
                }
            }
            if ($overlap) {
                return true;
            }
        }

        return false;
    }

    /** The route's path as a JavaScript-compatible regular expression, anchored, starting with "/admin". */
    private static function regex(RoutingRoute $route): string
    {
        $wheres = $route->wheres;
        $out = '';
        foreach (explode('/', $route->uri()) as $segment) {
            if (preg_match('/^\{(\w+)(\?)?\}$/', $segment, $m)) {
                $pattern = isset($wheres[$m[1]]) ? '(?:'.$wheres[$m[1]].')' : '[^/]+';
                $out .= ($m[2] ?? '') === '?' ? '(?:/'.$pattern.')?' : '/'.$pattern;

                continue;
            }
            // A segment mixing text and a parameter ("file.{ext}") is matched loosely.
            $out .= '/'.(str_contains($segment, '{') ? '[^/]+' : preg_quote($segment, '#'));
        }

        return '^'.$out.'/?$';
    }
}

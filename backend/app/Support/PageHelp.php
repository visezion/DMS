<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Route;

/**
 * Structured help for the "?" popover of every page header.
 *
 * Entries live in resources/page-help/*.php (each file returns [routeName => entry]) and are looked up by the
 * route name of the current request. An entry has: purpose (string), actions, sees, know (lists of strings) and
 * related (list of [label, routeName] pairs; pairs whose route does not exist or needs parameters are skipped).
 */
final class PageHelp
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $catalog = null;

    /** @return array<string, array<string, mixed>> */
    public static function catalog(): array
    {
        if (self::$catalog === null) {
            $all = [];
            foreach (glob(resource_path('page-help').'/*.php') ?: [] as $file) {
                $part = require $file;
                if (is_array($part)) {
                    $all = array_merge($all, $part);
                }
            }
            self::$catalog = $all;
        }

        return self::$catalog;
    }

    /** @return array<string, mixed>|null */
    public static function forCurrentRoute(): ?array
    {
        $name = request()->route()?->getName();

        return is_string($name) ? (self::catalog()[$name] ?? null) : null;
    }

    /** @param  array<string, mixed>  $entry
     *  @return list<array{0: string, 1: string}> label + url of related pages that can be linked */
    public static function related(array $entry): array
    {
        $links = [];
        $nav = \App\Support\Navigation\NavContext::forRequest();
        foreach ((array) ($entry['related'] ?? []) as $pair) {
            if (! is_array($pair) || count($pair) < 2 || ! Route::has($pair[1])) {
                continue;
            }
            if (! $nav->allows(['route' => $pair[1]])) {
                continue; // never offer a page the user cannot open
            }
            try {
                $links[] = [(string) $pair[0], route($pair[1])];
            } catch (\Throwable) {
                // needs route parameters: not linkable from here
            }
        }

        return $links;
    }
}

<?php

namespace App\Support\Navigation;

use App\Support\UiTextLocalizer;
use Illuminate\Support\Facades\Route;

/**
 * The entries of the quick search (Ctrl+K / Cmd+K). Built on the server for the signed-in user and embedded as JSON, so the
 * browser never learns about a page the user cannot open. Three sources, all permission-filtered the same way as the sidebar
 * and the Settings hub (NavContext::allows, which includes the route's own permission middleware):
 *   - every page of the sidebar (AdminNavigation) and its sub-pages,
 *   - every entry of the Settings hub (SettingsCatalog),
 *   - a few key actions ("Create a ticket", "Enroll a device", ...) that open an existing GET page.
 */
final class CommandPalette
{
    /** @return list<array{id:string,label:string,group:string,hint:string,url:string,icon:string,type:string,keywords:string}> */
    public static function entries(NavContext $ctx): array
    {
        $out = [];
        $seen = [];
        $add = function (array $e) use (&$out, &$seen): void {
            $key = $e['url'].'|'.mb_strtolower($e['label']);
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $e['id'] = (string) count($out);
            $out[] = $e;
        };

        $flags = $ctx->flags();
        foreach (AdminNavigation::visible($ctx->canClosure(), $flags, fn (string ...$p): bool => false) as $group) {
            $groupLabel = $group['label'] ?? 'Overview';
            foreach ($group['items'] as $item) {
                if (! Route::has($item['route']) || ! $ctx->allows(['route' => $item['route']])) {
                    continue;
                }
                $label = $item['label'];
                $add(self::row($label, $groupLabel, $item['badge'] ? (string) $item['badge'] : '', route($item['route']).($item['fragment'] ? '#'.$item['fragment'] : ''), $item['icon'], 'page', ''));
                foreach ($item['children'] as $child) {
                    if (! Route::has($child['route']) || ! $ctx->allows(['route' => $child['route']])) {
                        continue;
                    }
                    $add(self::row($child['label'], $groupLabel.' / '.$label, '', route($child['route']).($child['fragment'] ? '#'.$child['fragment'] : ''), $item['icon'], 'page', ''));
                }
            }
        }

        foreach (SettingsCatalog::visible($ctx) as $category) {
            foreach ($category['entries'] as $entry) {
                $add(self::row($entry['label'], 'Settings / '.$category['title'], 'Setting', $entry['url'], $entry['icon'], 'setting', $entry['keywords'].' '.$entry['description']));
            }
        }
        $add(self::row('All settings', 'Settings', 'Hub', route('admin.settings.all'), 'layout-grid', 'setting', 'settings hub overview everything'));

        foreach (self::actions() as $action) {
            if (Route::has($action['route']) && $ctx->allows($action + ['only' => $action['only'] ?? null])) {
                $add(self::row($action['label'], 'Actions', 'Action', route($action['route']), $action['icon'], 'action', $action['keywords'] ?? ''));
            }
        }

        return self::localized($out, app()->getLocale());
    }

    /**
     * The entries in the page language: labels, groups ("Settings / Printing" part by part) and hints. The browser script works on this
     * JSON, so the page translator never sees it. The English label stays in the search text, so a person can type either language.
     *
     * @param  list<array<string,string>>  $entries
     * @return list<array<string,string>>
     */
    private static function localized(array $entries, string $locale): array
    {
        if ($locale === 'en') {
            return $entries;
        }
        $localizer = new UiTextLocalizer;
        $cache = [];
        $word = function (string $text) use ($localizer, $locale, &$cache): string {
            $text = trim($text);
            if ($text === '') {
                return '';
            }

            return $cache[$text] ??= $localizer->translatePlain($text, $locale)['text'];
        };

        foreach ($entries as $i => $e) {
            $entries[$i]['label'] = $word($e['label']);
            $entries[$i]['group'] = implode(' / ', array_map($word, explode(' / ', $e['group'])));
            $entries[$i]['hint'] = $word($e['hint']);
            $entries[$i]['keywords'] = trim($e['keywords'].' '.$e['label']);
        }

        return $entries;
    }

    /** @return list<array<string,mixed>> */
    private static function actions(): array
    {
        return [
            ['label' => 'Enroll a device', 'route' => 'admin.enroll-devices', 'icon' => 'plus', 'keywords' => 'add computer new install agent'],
            ['label' => 'Create a ticket', 'route' => 'admin.helpdesk.create', 'icon' => 'ticket', 'keywords' => 'new helpdesk issue'],
            ['label' => 'Write a knowledge-base article', 'route' => 'admin.helpdesk.kb.create', 'icon' => 'book-open', 'keywords' => 'new kb article'],
            ['label' => 'Create a workflow', 'route' => 'admin.automation.workflows.create', 'icon' => 'bot', 'keywords' => 'new automation'],
            ['label' => 'Create a user', 'route' => 'admin.access.users.new', 'icon' => 'users', 'only' => 'super', 'keywords' => 'new staff account invite'],
            ['label' => 'Create a group', 'route' => 'admin.groups.create-page', 'icon' => 'layers', 'keywords' => 'new device group'],
            ['label' => 'Add an asset', 'route' => 'admin.assets.register.create', 'icon' => 'boxes', 'keywords' => 'new register inventory'],
            ['label' => 'Import users', 'route' => 'admin.directory.users.import', 'icon' => 'contact', 'keywords' => 'csv directory'],
            ['label' => 'Open the audit log', 'route' => 'admin.audit', 'icon' => 'history', 'keywords' => 'who changed'],
            ['label' => 'Open my profile', 'route' => 'admin.profile', 'icon' => 'user', 'keywords' => 'password mfa language'],
        ];
    }

    /** @return array{id:string,label:string,group:string,hint:string,url:string,icon:string,type:string,keywords:string} */
    private static function row(string $label, string $group, string $hint, string $url, string $icon, string $type, string $keywords): array
    {
        return ['id' => '', 'label' => $label, 'group' => $group, 'hint' => $hint, 'url' => $url, 'icon' => $icon, 'type' => $type, 'keywords' => trim($keywords)];
    }
}

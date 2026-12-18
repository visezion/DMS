<?php

namespace App\Support;

use App\Models\ControlPlaneSetting;
use App\Models\PlatformSetting;
use Throwable;

/**
 * The ONE source of branding for every page, email and printable (docs/strategy/DESIGN_SYSTEM.md, "Branding").
 *
 * Reads Settings > Branding (control_plane_settings key ui.branding) and the organisation name (platform setting org.name).
 * It never throws: when nothing is configured, or the database is not ready or is down (setup wizard, error pages),
 * it returns safe defaults. Colours are validated, and the derived colours used for text and buttons are always readable
 * (WCAG 2.x AA, 4.5:1) whatever primary colour was configured.
 */
final class Branding
{
    public const DEFAULT_NAME = 'DMS';
    public const LEGACY_DEFAULT_NAME = 'DMS Admin';
    public const DEFAULT_TAGLINE = 'Centralized control for Windows fleet operations';
    public const DEFAULT_PRIMARY = '#0EA5E9';
    public const DEFAULT_ACCENT = '#F97316';
    public const DEFAULT_BACKGROUND = '#F1F5F9';
    public const DEFAULT_SIDEBAR_TINT = '#FFFFFF';
    public const DEFAULT_RADIUS = 12;

    /** Wallpapers of the modern view, the Command Center and the sign-in pages; "custom" is a picture uploaded in Branding. */
    public const WALLPAPERS = ['painting', 'warm', 'lake', 'custom'];
    public const DEFAULT_WALLPAPER = 'painting';

    /** Modern view menus: the dock is icons only or opens with its names on hover; the app's menu card is always open,
     *  icons only, or icons that open on hover. */
    public const DOCK_MODES = ['icons', 'hover'];
    public const DEFAULT_DOCK_MODE = 'icons';
    public const MENU_MODES = ['open', 'icons', 'hover'];
    public const DEFAULT_MENU_MODE = 'open';

    /** Surfaces text is drawn on, light and dark theme (design-system tokens --ds-surface / --ds-bg). */
    private const LIGHT_SURFACE = '#FFFFFF';
    private const DARK_SURFACE = '#111C2D';
    private const DARK_BG = '#0F172A';
    private const WHITE = '#FFFFFF';
    private const NEAR_BLACK = '#0B1220';

    /** Container key of the per-request memo (the container is rebuilt per request and per test, so nothing goes stale). */
    private const MEMO_KEY = 'dms.branding.memo';

    /**
     * @return array<string,mixed>
     */
    public static function get(): array
    {
        $app = app();
        if (! $app->bound(self::MEMO_KEY)) {
            $app->instance(self::MEMO_KEY, self::build());
        }

        return $app->make(self::MEMO_KEY);
    }

    /** Forget the per-request memo (after Settings > Branding is saved, and in tests). */
    public static function flush(): void
    {
        app()->forgetInstance(self::MEMO_KEY);
    }

    /** "<Page> · <Brand name>"; just the brand name when there is no page title. */
    public static function title(?string $page = null): string
    {
        $brand = (string) self::get()['name'];
        $page = trim((string) $page);

        return $page === '' || $page === $brand ? $brand : $page.' · '.$brand;
    }

    /**
     * Derived colours for an arbitrary primary colour. Public so it can be tested without a database.
     *
     * @return array{primary:string,strong:string,on_strong:string,on_dark:string,on_on_dark:string,soft_light:string,soft_dark:string}
     */
    public static function derive(string $primary): array
    {
        $primary = self::normalizeHex($primary) ?? self::DEFAULT_PRIMARY;

        $softLight = self::mix($primary, self::LIGHT_SURFACE, 0.90);
        $strong = self::ensureContrast($primary, [self::LIGHT_SURFACE, $softLight], 4.5, darken: true);

        $softDark = self::mix($primary, self::DARK_BG, 0.82);
        $onDark = self::ensureContrast($primary, [self::DARK_SURFACE, self::DARK_BG, $softDark], 4.5, darken: false);

        return [
            'primary' => $primary,
            'strong' => $strong,
            'on_strong' => self::readableOn($strong),
            'on_dark' => $onDark,
            'on_on_dark' => self::readableOn($onDark),
            'soft_light' => $softLight,
            'soft_dark' => $softDark,
        ];
    }

    /** WCAG 2.x contrast ratio between two #RRGGBB colours. */
    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        [$hi, $lo] = $la >= $lb ? [$la, $lb] : [$lb, $la];

        return ($hi + 0.05) / ($lo + 0.05);
    }

    /**
     * The :root custom properties for the page (light) plus the dark-theme overrides. Safe to print inside a <style> element:
     * every value is a validated hex colour or an integer.
     */
    public static function css(): string
    {
        $b = self::get();
        $d = $b['derived'];
        $accent = $b['accent'];

        return ':root{'
            .'--brand-primary:'.$b['primary'].';'
            .'--brand-primary-strong:'.$d['strong'].';'
            .'--brand-primary-on-strong:'.$d['on_strong'].';'
            .'--brand-primary-on-dark:'.$d['on_dark'].';'
            .'--brand-primary-on-on-dark:'.$d['on_on_dark'].';'
            .'--brand-primary-soft:'.$b['primary'].'1A;'
            .'--brand-primary-soft-2:'.$b['primary'].'26;'
            .'--brand-primary-soft-12:'.$b['primary'].'12;'
            .'--brand-primary-soft-24:'.$b['primary'].'24;'
            .'--brand-primary-border:'.$b['primary'].'66;'
            .'--brand-accent:'.$accent.';'
            .'--brand-accent-soft:'.$accent.'1A;'
            .'--brand-accent-soft-2:'.$accent.'26;'
            .'--brand-accent-border:'.$accent.'66;'
            .'--brand-radius-base:'.$b['radius'].'px;'
            .'--brand-radius-sm:max(2px,calc(var(--brand-radius-base) - 4px));'
            .'--brand-radius-md:max(4px,calc(var(--brand-radius-base) - 2px));'
            .'--brand-radius-lg:var(--brand-radius-base);'
            .'--brand-radius-xl:calc(var(--brand-radius-base) + 2px);'
            .'--brand-radius-2xl:calc(var(--brand-radius-base) + 4px);'
            .'--brand-radius-3xl:calc(var(--brand-radius-base) + 8px);'
            .'--brand-background:'.$b['background'].';'
            .'--brand-background-light:'.$b['background'].';'
            .'--brand-surface:'.$b['sidebar_tint'].';'
            .'}'
            .'html[data-theme="dark"]{'
            .'--brand-primary-strong:'.$d['on_dark'].';'
            .'--brand-primary-on-strong:'.$d['on_on_dark'].';'
            .'}';
    }

    /** Absolute logo URL for emails (relative upload paths are made absolute), or null. */
    public static function absoluteLogoUrl(): ?string
    {
        $logo = (string) self::get()['logo_url'];
        if ($logo === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $logo) === 1) {
            return $logo;
        }

        try {
            return url($logo);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function build(): array
    {
        $stored = [];
        $orgName = '';
        try {
            $row = ControlPlaneSetting::query()->find('ui.branding');
            $value = is_array($row?->value ?? null) ? ($row->value['value'] ?? []) : [];
            $stored = is_array($value) ? $value : [];
        } catch (Throwable) {
            $stored = [];
        }
        try {
            // Settings > Organization stores the name JSON-encoded in platform_settings (it is never a secret).
            $orgName = trim((string) json_decode((string) PlatformSetting::query()->find('org.name')?->value, true));
        } catch (Throwable) {
            $orgName = '';
        }

        $configured = trim((string) ($stored['project_name'] ?? ''));
        if (in_array($configured, ['', self::DEFAULT_NAME, self::LEGACY_DEFAULT_NAME], true)) {
            $configured = '';
        }
        $name = $configured !== '' ? $configured : ($orgName !== '' ? $orgName : self::DEFAULT_NAME);

        $primary = self::normalizeHex($stored['primary_color'] ?? null) ?? self::DEFAULT_PRIMARY;
        $tagline = trim((string) ($stored['project_tagline'] ?? ''));

        // One wallpaper for everyone; a picture that went missing falls back to the painting.
        $wallpaper = in_array($stored['wallpaper'] ?? null, self::WALLPAPERS, true) ? (string) $stored['wallpaper'] : self::DEFAULT_WALLPAPER;
        $wallpaperUrl = self::assetUrl($stored['wallpaper_url'] ?? null);
        if ($wallpaper === 'custom' && $wallpaperUrl === '') {
            $wallpaper = self::DEFAULT_WALLPAPER;
        }

        return [
            'name' => $name,
            'org_name' => $orgName,
            'tagline' => $tagline !== '' ? $tagline : self::DEFAULT_TAGLINE,
            'primary' => $primary,
            'accent' => self::normalizeHex($stored['accent_color'] ?? null) ?? self::DEFAULT_ACCENT,
            'background' => self::normalizeHex($stored['background_color'] ?? null) ?? self::DEFAULT_BACKGROUND,
            'sidebar_tint' => self::normalizeHex($stored['sidebar_tint'] ?? null) ?? self::DEFAULT_SIDEBAR_TINT,
            'radius' => max(0, min(32, (int) ($stored['border_radius_px'] ?? self::DEFAULT_RADIUS))),
            'logo_url' => self::assetUrl($stored['logo_url'] ?? null),
            'favicon_url' => self::assetUrl($stored['favicon_url'] ?? null),
            'wallpaper' => $wallpaper,
            'wallpaper_url' => $wallpaper === 'custom' ? $wallpaperUrl : '',
            'wallpaper_width' => max(0, (int) ($stored['wallpaper_width'] ?? 0)),
            'wallpaper_height' => max(0, (int) ($stored['wallpaper_height'] ?? 0)),
            'dock_mode' => in_array($stored['dock_mode'] ?? null, self::DOCK_MODES, true) ? (string) $stored['dock_mode'] : self::DEFAULT_DOCK_MODE,
            'menu_mode' => in_array($stored['menu_mode'] ?? null, self::MENU_MODES, true) ? (string) $stored['menu_mode'] : self::DEFAULT_MENU_MODE,
            'derived' => self::derive($primary),
        ];
    }

    private static function assetUrl(mixed $value): string
    {
        $url = is_string($value) ? trim($value) : '';
        if ($url === '' || preg_match('#^(https?:)?//|^/#i', $url) !== 1) {
            return '';
        }
        // Images DMS serves itself (/uploads/...) are shown by path. Older versions stored them as full addresses built from
        // the upload request (http://<ip>/uploads/...), which broke under another host name or https.
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        if (str_starts_with($path, '/uploads/')) {
            return $path;
        }
        // Same host, different scheme (http upload URL behind an https front) -> follow the current request scheme.
        try {
            $request = request();
            $parts = parse_url($url);
            if (is_array($parts) && isset($parts['host'], $parts['scheme'])
                && strtolower((string) $parts['host']) === strtolower($request->getHost())
                && strtolower((string) $parts['scheme']) !== strtolower($request->getScheme())) {
                $port = isset($parts['port']) ? ':'.$parts['port'] : '';

                return $request->getScheme().'://'.$parts['host'].$port.($parts['path'] ?? '')
                    .(isset($parts['query']) ? '?'.$parts['query'] : '');
            }
        } catch (Throwable) {
            // no request (console): keep the stored URL
        }

        return $url;
    }

    private static function normalizeHex(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^#[0-9A-Fa-f]{6}$/', trim($value)) !== 1) {
            return null;
        }

        return strtoupper(trim($value));
    }

    /**
     * Move $hex towards black (darken) or white until it has $min contrast against every background.
     *
     * @param  array<int,string>  $backgrounds
     */
    private static function ensureContrast(string $hex, array $backgrounds, float $min, bool $darken): string
    {
        $target = $darken ? '#000000' : '#FFFFFF';
        $ok = static function (string $c) use ($backgrounds, $min): bool {
            foreach ($backgrounds as $bg) {
                if (self::contrast($c, $bg) < $min) {
                    return false;
                }
            }

            return true;
        };

        $candidate = $hex;
        for ($step = 0; $step <= 20 && ! $ok($candidate); $step++) {
            $candidate = self::mix($hex, $target, $step / 20);
        }

        return $candidate;
    }

    /** Colour of the text that reads best on $bg. */
    private static function readableOn(string $bg): string
    {
        return self::contrast(self::WHITE, $bg) >= self::contrast(self::NEAR_BLACK, $bg) ? self::WHITE : self::NEAR_BLACK;
    }

    /** $weight of $a mixed with the rest of $b. */
    private static function mix(string $a, string $b, float $weightOfB): string
    {
        $ca = self::rgb($a);
        $cb = self::rgb($b);
        $out = '#';
        foreach ([0, 1, 2] as $i) {
            $out .= str_pad(dechex((int) round($ca[$i] * (1 - $weightOfB) + $cb[$i] * $weightOfB)), 2, '0', STR_PAD_LEFT);
        }

        return strtoupper($out);
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    private static function luminance(string $hex): float
    {
        $lin = array_map(static function (int $v): float {
            $c = $v / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
    }
}

<?php

namespace App\Services\Printing;

/**
 * The printer settings a print profile can give a printer (the contract is docs/strategy/PRINTING.md, "Printer settings and
 * default printer"; the agent's PrintPayload applies the same rules). Every key is optional: a key that is not set leaves the
 * printer as it is. normalize() returns the clean settings or throws with one message per bad field; nothing else is accepted.
 */
final class PrintSettings
{
    /** Print Schema keywords namespace (psk). */
    public const PSK = 'http://schemas.microsoft.com/windows/2003/08/printing/printschemakeywords';

    public const COLORS = ['color', 'mono', 'grayscale'];
    public const DUPLEX = ['one_sided', 'long_edge', 'short_edge'];
    public const PAPER_SIZES = [
        'ISOA3', 'ISOA4', 'ISOA5', 'ISOA6', 'ISOB4', 'ISOB5', 'JISB4', 'JISB5',
        'NorthAmericaLetter', 'NorthAmericaLegal', 'NorthAmericaTabloid', 'NorthAmericaExecutive', 'NorthAmericaStatement',
    ];
    public const ORIENTATIONS = ['portrait', 'landscape'];
    public const QUALITIES = ['draft', 'normal', 'high'];
    public const PAGES_PER_SHEET = [1, 2, 4, 6, 9, 16];
    public const MAX_VENDOR = 20;

    public const KEYS = ['color', 'duplex', 'paper_size', 'orientation', 'collate', 'quality', 'pages_per_sheet', 'input_bin', 'media_type', 'vendor'];

    public const NS_PATTERN = '/^[A-Za-z][A-Za-z0-9+.-]*:[^\s"\'<>]{1,190}$/D';
    public const QNAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.-]{0,99}$/D';

    /** Friendly names for the paper sizes (the dashboard shows these, the payload carries the keyword). */
    public const PAPER_LABELS = [
        'ISOA3' => 'A3', 'ISOA4' => 'A4', 'ISOA5' => 'A5', 'ISOA6' => 'A6', 'ISOB4' => 'B4 (ISO)', 'ISOB5' => 'B5 (ISO)',
        'JISB4' => 'B4 (JIS)', 'JISB5' => 'B5 (JIS)', 'NorthAmericaLetter' => 'Letter', 'NorthAmericaLegal' => 'Legal',
        'NorthAmericaTabloid' => 'Tabloid', 'NorthAmericaExecutive' => 'Executive', 'NorthAmericaStatement' => 'Statement',
    ];

    /** One-click starting points (the person can still change every value). */
    public const PRESETS = [
        'save_paper' => ['label' => 'Save paper', 'settings' => ['color' => 'mono', 'duplex' => 'long_edge']],
        'standard' => ['label' => 'Standard', 'settings' => ['color' => 'color', 'duplex' => 'one_sided', 'paper_size' => 'ISOA4']],
        'draft' => ['label' => 'Draft', 'settings' => ['quality' => 'draft', 'pages_per_sheet' => 2, 'color' => 'mono']],
        'photo' => ['label' => 'Photo', 'settings' => ['quality' => 'high', 'color' => 'color', 'duplex' => 'one_sided']],
    ];

    /**
     * @param  array<string,mixed>  $input  settings as posted (strings from a form are accepted for collate and pages_per_sheet)
     * @return array<string,mixed> the clean settings, keys in KEYS order; empty when nothing is set
     *
     * @throws PrintSettingsException with errors keyed by field
     */
    public static function normalize(array $input): array
    {
        $errors = [];
        $out = [];
        foreach (array_keys($input) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                $errors[(string) $key] = 'Unknown printer setting "'.$key.'".';
            }
        }

        foreach (['color' => self::COLORS, 'duplex' => self::DUPLEX, 'paper_size' => self::PAPER_SIZES, 'orientation' => self::ORIENTATIONS, 'quality' => self::QUALITIES] as $key => $allowed) {
            $value = $input[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_string($value) || ! in_array($value, $allowed, true)) {
                $errors[$key] = 'Choose one of the listed values for "'.str_replace('_', ' ', $key).'".';

                continue;
            }
            $out[$key] = $value;
        }

        if (array_key_exists('collate', $input) && $input['collate'] !== null && $input['collate'] !== '') {
            $c = $input['collate'];
            $bool = is_bool($c) ? $c : (in_array($c, ['1', 1, 'true', 'on'], true) ? true : (in_array($c, ['0', 0, 'false', 'off'], true) ? false : null));
            $bool === null ? $errors['collate'] = 'Collate must be on or off.' : $out['collate'] = $bool;
        }

        if (array_key_exists('pages_per_sheet', $input) && $input['pages_per_sheet'] !== null && $input['pages_per_sheet'] !== '') {
            $p = $input['pages_per_sheet'];
            $n = is_int($p) ? $p : (is_string($p) && ctype_digit($p) ? (int) $p : null);
            $n === null || ! in_array($n, self::PAGES_PER_SHEET, true)
                ? $errors['pages_per_sheet'] = 'Pages per sheet must be 1, 2, 4, 6, 9 or 16.'
                : $out['pages_per_sheet'] = $n;
        }

        foreach (['input_bin', 'media_type'] as $key) {
            $value = $input[$key] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $ref = self::ref($value);
            $ref === null ? $errors[$key] = 'The "'.str_replace('_', ' ', $key).'" option is not valid. Read the options from a PC again.' : $out[$key] = $ref;
        }

        $vendor = $input['vendor'] ?? null;
        if ($vendor !== null && $vendor !== [] && $vendor !== '') {
            if (! is_array($vendor) || ! array_is_list($vendor) || count($vendor) > self::MAX_VENDOR) {
                $errors['vendor'] = 'At most '.self::MAX_VENDOR.' vendor options are allowed.';
            } else {
                $clean = [];
                $seen = [];
                foreach ($vendor as $pair) {
                    $feature = is_array($pair) ? self::ref($pair['feature'] ?? null) : null;
                    $option = is_array($pair) ? self::ref($pair['option'] ?? null) : null;
                    if ($feature === null || $option === null || count($pair) !== 2) {
                        $errors['vendor'] = 'A vendor option is not valid. Read the options from a PC again.';

                        break;
                    }
                    $k = $feature['ns'].'|'.$feature['name'];
                    if (isset($seen[$k])) {
                        $errors['vendor'] = 'Each vendor feature can be set only once.';

                        break;
                    }
                    $seen[$k] = true;
                    $clean[] = ['feature' => $feature, 'option' => $option];
                }
                if (! isset($errors['vendor']) && $clean !== []) {
                    $out['vendor'] = $clean;
                }
            }
        }

        if ($errors !== []) {
            throw new PrintSettingsException($errors);
        }

        $ordered = [];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $out)) {
                $ordered[$key] = $out[$key];
            }
        }

        return $ordered;
    }

    /** True when the settings array is valid (used for stored rows before they are sent). */
    public static function valid(mixed $settings): bool
    {
        if (! is_array($settings)) {
            return false;
        }
        try {
            return self::normalize($settings) === $settings;
        } catch (PrintSettingsException) {
            return false;
        }
    }

    /**
     * A {ns, name} option or feature reference, or null when invalid.
     *
     * @return array{ns:string,name:string}|null
     */
    public static function ref(mixed $value): ?array
    {
        if (is_string($value)) {
            // Form value "ns|name" (the dashboard's dropdowns post this).
            $parts = explode('|', $value, 2);
            $value = count($parts) === 2 ? ['ns' => $parts[0], 'name' => $parts[1]] : null;
        }
        if (! is_array($value) || count($value) !== 2 || ! is_string($value['ns'] ?? null) || ! is_string($value['name'] ?? null)) {
            return null;
        }
        if (strlen($value['ns']) > 200 || preg_match(self::NS_PATTERN, $value['ns']) !== 1 || preg_match(self::QNAME_PATTERN, $value['name']) !== 1) {
            return null;
        }

        return ['ns' => $value['ns'], 'name' => $value['name']];
    }

    /**
     * Plain-language summary of settings, one part per setting so each translates on its own.
     * Each part is [label, value]: the value (a printer's own option name) is never translated, and it is null for most parts.
     *
     * @return list<array{0:string,1:?string}>
     */
    public static function summary(array $settings): array
    {
        $parts = [];
        $map = [
            'color' => ['color' => 'Colour', 'mono' => 'Black and white', 'grayscale' => 'Grayscale'],
            'duplex' => ['one_sided' => 'One-sided', 'long_edge' => 'Two-sided (long edge)', 'short_edge' => 'Two-sided (short edge)'],
            'orientation' => ['portrait' => 'Portrait', 'landscape' => 'Landscape'],
            'quality' => ['draft' => 'Draft quality', 'normal' => 'Normal quality', 'high' => 'High quality'],
        ];
        foreach (['color', 'duplex'] as $k) {
            if (isset($settings[$k])) {
                $parts[] = $map[$k][$settings[$k]] ?? $settings[$k];
            }
        }
        if (isset($settings['paper_size'])) {
            $parts[] = self::PAPER_LABELS[$settings['paper_size']] ?? $settings['paper_size'];
        }
        foreach (['orientation', 'quality'] as $k) {
            if (isset($settings[$k])) {
                $parts[] = $map[$k][$settings[$k]] ?? $settings[$k];
            }
        }
        if (isset($settings['pages_per_sheet']) && $settings['pages_per_sheet'] > 1) {
            $parts[] = $settings['pages_per_sheet'].' pages per sheet';
        }
        if (array_key_exists('collate', $settings)) {
            $parts[] = $settings['collate'] ? 'Collated' : 'Not collated';
        }
        if (isset($settings['input_bin'])) {
            $parts[] = ['Tray:', (string) $settings['input_bin']['name']];
        }
        if (isset($settings['media_type'])) {
            $parts[] = ['Paper type:', (string) $settings['media_type']['name']];
        }
        if (! empty($settings['vendor'])) {
            $parts[] = [count($settings['vendor']).' vendor option(s)', null];
        }

        return $parts === [] ? [['Printer defaults (nothing changed)', null]] : array_map(fn ($p) => is_array($p) ? $p : [(string) $p, null], $parts);
    }
}

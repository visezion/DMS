<?php

namespace App\Support;

use App\Domain\Remediation\ActionCatalog;
use Illuminate\Support\Str;

/**
 * Words for machine keys shown to an operator: "pending_approval" becomes "Pending Approval" and an action key such as
 * "restart_service" becomes the display name of the catalog ("Restart Service"). Each result is a phrase the Turkish dictionary
 * knows, so the page translates it as a whole.
 */
final class EnumLabel
{
    /** A snake_case key as words. A single lower-case word ("failed", "fleet") is kept: the dictionary has those as they are. */
    public static function words(?string $value, string $empty = ''): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return $empty;
        }

        return str_contains($value, '_') ? Str::headline($value) : $value;
    }

    /** The catalog display name of an action key, or the key as words when the catalog does not know it. */
    public static function action(?string $key, string $empty = ''): string
    {
        $key = trim((string) $key);
        if ($key === '') {
            return $empty;
        }
        $name = null;
        try {
            $name = app(ActionCatalog::class)->get($key)['display_name'] ?? null;
        } catch (\Throwable) {
            // the catalog table is not reachable: fall back to the key
        }

        return is_string($name) && $name !== '' ? $name : self::words($key);
    }
}

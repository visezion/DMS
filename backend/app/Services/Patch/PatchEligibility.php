<?php

namespace App\Services\Patch;

use App\Models\DeviceProtectionState;

/**
 * How a device is treated by a patch run, from the protection state DMS Freeze reports.
 *
 *  protected  (effective state protected or partial, engine installed): patched only in maintenance: thaw, install, verify, refreeze.
 *  thawed     (unprotected or maintenance): installs are kept; patched in place.
 *  plain      (no engine, or never reported): an ordinary PC; patched in place.
 *  unknown    (engine installed but the state is unknown or in error): not touched; the run skips it with a reason.
 */
final class PatchEligibility
{
    public const PROTECTED = 'protected';
    public const THAWED = 'thawed';
    public const PLAIN = 'plain';
    public const UNKNOWN = 'unknown';

    public static function classify(?DeviceProtectionState $state): string
    {
        if ($state === null || $state->engine_installed !== true) {
            return self::PLAIN;
        }

        return match ((string) $state->effective_state) {
            'protected', 'partial' => self::PROTECTED,
            'unprotected', 'maintenance' => self::THAWED,
            default => self::UNKNOWN,
        };
    }

    public static function isProtected(?DeviceProtectionState $state): bool
    {
        return self::classify($state) === self::PROTECTED;
    }
}

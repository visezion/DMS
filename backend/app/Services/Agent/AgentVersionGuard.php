<?php

namespace App\Services\Agent;

/**
 * Refuses to push an agent release that is OLDER than what a device already runs (finding E-lab-1).
 *
 * Why: from 1.7.0 the device request-signing key lives DPAPI-protected in Security\device-request-signing.sk.dpapi and the plaintext
 * file is deleted. An agent older than 1.7.0 cannot read that format, generates a new identity and every check-in fails with
 * invalid_signature. Downgrades below 1.7.0 are therefore unsupported; a downgrade is only queued when the operator forces it
 * (--allow-downgrade / "Allow downgrade").
 */
class AgentVersionGuard
{
    /** The first agent version with DPAPI-protected device keys. */
    public const FIRST_PROTECTED_KEY_VERSION = '1.7.0';

    /**
     * The agent version the agent source of this DMS release implements: at least the highest version any server feature requires
     * (printing, imaging, Group Policy, sign-out). The dashboard build always compiles this source, so a build numbered lower is
     * refused: TESTPC got an agent numbered 1.0.0 from the form's example and printing and imaging then refused the PC (2026-12-11).
     * AgentFeatureLevelTest keeps it at or above every MIN_AGENT_VERSION.
     */
    public const SOURCE_FEATURE_LEVEL = '1.15.12';

    /** The version the build form suggests: the feature level, or one patch above the highest release already registered. */
    public static function suggestedBuildVersion(iterable $releaseVersions): string
    {
        $suggested = self::SOURCE_FEATURE_LEVEL;
        foreach ($releaseVersions as $version) {
            $normalized = self::normalize((string) $version);
            if ($normalized === null) {
                continue;
            }
            $parts = array_map('intval', array_pad(array_slice(explode('.', $normalized), 0, 3), 3, '0'));
            $next = $parts[0].'.'.$parts[1].'.'.($parts[2] + 1);
            if (version_compare($next, $suggested, '>')) {
                $suggested = $next;
            }
        }

        return $suggested;
    }

    /** "1.7.1+abc123" -> "1.7.1"; null when there is no usable numeric version ("unknown", "", "dev"). */
    public static function normalize(?string $version): ?string
    {
        $text = trim((string) $version);
        $text = ltrim($text, 'vV');
        if (! preg_match('/^(\d+(?:\.\d+){0,3})/', $text, $m)) {
            return null;
        }

        return $m[1];
    }

    /** True when installing $target over $current is a downgrade. Unknown versions are not judged (never block on missing data). */
    public static function isDowngrade(?string $current, ?string $target): bool
    {
        $current = self::normalize($current);
        $target = self::normalize($target);
        if ($current === null || $target === null) {
            return false;
        }

        return version_compare($target, $current, '<');
    }

    /** True when the downgrade would cross below the first protected-key version (the device would be cut off). */
    public static function crossesKeyFormatBoundary(?string $current, ?string $target): bool
    {
        $current = self::normalize($current);
        $target = self::normalize($target);
        if ($current === null || $target === null) {
            return false;
        }

        return version_compare($current, self::FIRST_PROTECTED_KEY_VERSION, '>=')
            && version_compare($target, self::FIRST_PROTECTED_KEY_VERSION, '<');
    }

    public static function refusalMessage(string $deviceLabel, ?string $current, ?string $target): string
    {
        $text = "Refused: {$deviceLabel} runs agent {$current}; release {$target} is older (a downgrade).";
        if (self::crossesKeyFormatBoundary($current, $target)) {
            $text .= ' Agents older than '.self::FIRST_PROTECTED_KEY_VERSION.' cannot read the protected device key and would lose their identity (invalid_signature): this is unsupported.';
        }

        return $text.' Use --allow-downgrade (or "Allow downgrade") only if you accept that.';
    }
}

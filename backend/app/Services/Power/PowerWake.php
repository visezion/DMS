<?php

namespace App\Services\Power;

use App\Models\Device;
use App\Services\Agent\AgentVersionGuard;

/**
 * Wake-on-LAN readiness: the constants shared by the prepare / check / undo jobs, their ingestor and the pages.
 *
 * DMS wakes PCs with Wake-on-LAN only. The agent can make Windows ready for it (network card, Fast Startup) and, on Dell, HP and Lenovo business
 * PCs, switch it on in the BIOS through the vendor's own interface. Everything else needs Wake-on-LAN switched on in the BIOS once by hand.
 */
final class PowerWake
{
    /** First agent version that runs power_prepare. Must not exceed AgentVersionGuard::SOURCE_FEATURE_LEVEL. */
    public const MIN_AGENT_VERSION = '1.15.0';

    public const JOB_TYPE = 'power_prepare';
    public const PAYLOAD_SCHEMA = 'dms.power-prepare.v1';
    public const REPORT_SCHEMA = 'dms.power-readiness.v1';

    public const MODES = ['check', 'apply', 'undo'];

    public const NOTE_OLD_AGENT = 'Needs agent 1.15.0 or newer.';

    public static function isPrepareJobType(?string $type): bool
    {
        return strtolower(trim((string) $type)) === self::JOB_TYPE;
    }

    /** Preparing changes the PC and may use the BIOS password: a failed run is never repeated by itself. */
    public static function disablesAutoRetry(?string $type): bool
    {
        return self::isPrepareJobType($type);
    }

    /** The reason this PC cannot be checked or prepared, or null when it can. */
    public static function refusal(Device $device): ?string
    {
        $agent = AgentVersionGuard::normalize($device->agent_version);

        return $agent === null || version_compare($agent, self::MIN_AGENT_VERSION, '<') ? self::NOTE_OLD_AGENT : null;
    }
}

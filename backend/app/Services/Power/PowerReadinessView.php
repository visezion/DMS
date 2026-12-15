<?php

namespace App\Services\Power;

use App\Models\Device;
use App\Models\Power\PowerReadiness;

/**
 * Plain wording and badge tones for the readiness table and the device panel. Each method returns [label, tone]. The wording never claims more than
 * DMS knows: "Verified" only after a real Wake-on-LAN wake was seen.
 */
final class PowerReadinessView
{
    /** @return array{0:string,1:string} */
    public static function wol(?PowerReadiness $r, Device $device): array
    {
        if (PowerWake::refusal($device) !== null) {
            return [PowerWake::NOTE_OLD_AGENT, 'neutral'];
        }
        if ($r === null || $r->wol_from_off === null) {
            return ['Not checked yet', 'neutral'];
        }
        if ($r->verified_wake_at !== null && $r->last_wake_outcome === 'woke') {
            return ['Verified: it woke up by Wake-on-LAN', 'success'];
        }
        if ($r->last_wake_outcome === 'did_not_wake') {
            return ['Did not wake up at the last wake', 'danger'];
        }

        return match ($r->wol_from_off) {
            'ready' => ['Ready, not proven yet', 'info'],
            'needs_bios' => ['Needs Wake-on-LAN in the BIOS', 'warning'],
            'no_wired_nic' => ['No wired network card', 'danger'],
            default => ['Not sure: switch Wake-on-LAN on in the BIOS by hand', 'warning'],
        };
    }

    /** @return array{0:string,1:string} */
    public static function nic(?PowerReadiness $r): array
    {
        $nics = is_array($r?->report['nics'] ?? null) ? $r->report['nics'] : [];
        if ($r === null || $r->report === null) {
            return ['-', 'neutral'];
        }
        if ($nics === []) {
            return ['No wired card found', 'danger'];
        }
        foreach ($nics as $n) {
            if (! empty($n['wake_allowed']) && ! empty($n['wake_magic'])) {
                return ! empty($n['pending_restart']) ? ['Set, applies after a restart', 'info'] : ['Set', 'success'];
            }
        }

        return ['Not set', 'warning'];
    }

    /** @return array{0:string,1:string} */
    public static function fastStartup(?PowerReadiness $r): array
    {
        return match ($r?->report['fast_startup'] ?? null) {
            'off' => ['Off', 'success'],
            'on' => ['On', 'warning'],
            'forced_on_by_policy' => ['On, forced by a policy', 'warning'],
            null => ['-', 'neutral'],
            default => ['Unknown', 'neutral'],
        };
    }

    /** @return array{0:string,1:string} */
    public static function bios(?PowerReadiness $r): array
    {
        $b = is_array($r?->report['bios'] ?? null) ? $r->report['bios'] : null;
        if ($b === null) {
            return ['-', 'neutral'];
        }
        if (($b['status'] ?? '') === 'password_required') {
            return ['Needs the BIOS password', 'warning'];
        }
        if (($b['status'] ?? '') === 'failed') {
            return ['Could not be changed', 'danger'];
        }
        if (($b['status'] ?? '') === 'pending_restart') {
            return ['Changed, applies after a restart', 'info'];
        }
        if (($b['wol'] ?? '') === 'enabled') {
            return ['Wake-on-LAN is on', 'success'];
        }
        if (($b['wol'] ?? '') === 'disabled') {
            return ['Wake-on-LAN is off', 'warning'];
        }

        return empty($b['interface']) ? ['No interface DMS can use: set it by hand', 'warning'] : ['Unknown', 'neutral'];
    }
}

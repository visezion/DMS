<?php

namespace App\Support\Protection;

use App\Models\DeviceProtectionState;
use App\Services\Protection\NativeDriverFacts;

/**
 * Counts, from the stored reports, how many of a set of target devices cannot honour a native driver request that needs
 * a driver capability (DMS Freeze Phase 6): the system volume C:, a disk overlay, or a persistent space on a volume that
 * is frozen right now. Advisory only: the engine is the authority and refuses what it cannot do; the review step shows
 * these counts so the operator knows before sending.
 */
final class NativeTargetAdvisor
{
    /**
     * @param  list<string>|null  $deviceIds  null means every device that has a protection report
     * @return array{total:int,no_system_volume:int,system_not_ready:int,no_disk_overlay:int,frozen_hosts:int}
     */
    public static function assess(?array $deviceIds): array
    {
        $out = ['total' => 0, 'no_system_volume' => 0, 'system_not_ready' => 0, 'no_disk_overlay' => 0, 'frozen_hosts' => 0];

        $tally = function ($states) use (&$out): void {
            foreach ($states as $state) {
                $facts = NativeDriverFacts::summarize($state->active_provider, $state->providers, $state->volumes, null, null);
                $out['total']++;
                if (! $facts['has_system_volume_capability']) {
                    $out['no_system_volume']++;
                } elseif ($facts['readiness_problems'] !== []) {
                    $out['system_not_ready']++;
                }
                if (! $facts['has_disk_overlay_capability']) {
                    $out['no_disk_overlay']++;
                }
                foreach ($facts['volumes'] as $row) {
                    if ($row['session_mode'] === 'frozen' || $row['driver_state'] === 'protected') {
                        $out['frozen_hosts']++;
                        break;
                    }
                }
            }
        };

        $query = DeviceProtectionState::query()->select(['id', 'device_id', 'active_provider', 'providers', 'volumes']);
        if ($deviceIds === null) {
            $query->chunkById(500, $tally, 'id');
        } else {
            foreach (array_chunk($deviceIds, 500) as $chunk) {
                $tally((clone $query)->whereIn('device_id', $chunk)->get());
            }
        }

        return $out;
    }
}

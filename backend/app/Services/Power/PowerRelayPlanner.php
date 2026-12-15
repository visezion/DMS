<?php

namespace App\Services\Power;

use App\Models\Device;
use App\Services\Protection\ProtectionSettings;
use App\Services\Protection\WakeOnLanPlanner;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * "One relay per network segment". Wake-on-LAN needs a PC that is on in the same network to send the wake-up packet. When a schedule is about to turn
 * off every DMS PC that is online in a network segment (the IPAM subnet when DMS knows it, else the /24), it keeps ONE of its PCs on for that: a PC an
 * admin marked as "wake relay" first, else the target with the most recent check-in. A segment where something stays on anyway needs no relay.
 */
final class PowerRelayPlanner
{
    public function __construct(private readonly WakeOnLanPlanner $planner, private readonly ProtectionSettings $settings)
    {
    }

    /**
     * @param  array<string,Device>  $shutdown  the PCs that are about to be told to shut down (online, not busy)
     * @param  array<string,Device>  $targets  every PC of the schedule, including those already off (they need waking too); defaults to $shutdown
     * @return array<string,string> device id => segment label, for the PCs that must stay on as relay
     */
    public function choose(array $shutdown, ?CarbonInterface $now = null, array $targets = []): array
    {
        if ($shutdown === []) {
            return [];
        }
        $bySegment = [];
        foreach ($shutdown as $device) {
            $segment = $this->segmentOf($device);
            if ($segment !== null) {
                $bySegment[$segment][] = $device;
            }
        }
        $targetsPerSegment = $this->countPerSegment($targets !== [] ? $targets : $shutdown);
        $staying = $this->onlineOutside(array_keys($shutdown), array_keys($bySegment), $now);
        $keep = [];
        foreach ($bySegment as $segment => $devices) {
            if (isset($staying[$segment])) {
                continue; // something else stays on in this network: it can send the wake-up packets
            }
            if (($targetsPerSegment[$segment] ?? 0) < 2) {
                continue; // the schedule's only PC in this network: keeping it on would wake nobody, it would only cancel its shutdown
            }
            usort($devices, fn (Device $a, Device $b) => [(int) $b->wake_relay, (int) $b->last_seen_at?->getTimestamp()] <=> [(int) $a->wake_relay, (int) $a->last_seen_at?->getTimestamp()]);
            $keep[(string) $devices[0]->id] = $segment;
        }

        return $keep;
    }

    /**
     * The relay situation of a schedule's PCs per network segment, for the schedule page.
     *
     * @param  array<string,Device>  $targets  all PCs of the schedule
     * @return list<array{segment:string,pcs:int,relay:?string,kind:string}> kind: marked | recent | outside | none
     */
    public function overview(array $targets, bool $keepRelay, ?CarbonInterface $now = null): array
    {
        $bySegment = [];
        foreach ($targets as $device) {
            $segment = $this->segmentOf($device);
            if ($segment !== null) {
                $bySegment[$segment][] = $device;
            }
        }
        $outside = $this->onlineOutside(array_keys($targets), array_keys($bySegment), $now, true);
        $rows = [];
        ksort($bySegment);
        foreach ($bySegment as $segment => $devices) {
            $marked = array_values(array_filter($devices, fn (Device $d) => (bool) $d->wake_relay));
            $outsideDevice = $outside[$segment] ?? null;
            if ($outsideDevice !== null) {
                $rows[] = ['segment' => $segment, 'pcs' => count($devices), 'relay' => (string) $outsideDevice->hostname, 'kind' => (bool) $outsideDevice->wake_relay ? 'marked' : 'outside'];
            } elseif (count($devices) < 2) {
                // One PC alone in its network: it is shut down (a relay would only keep it on) and nothing is left to wake it.
                $rows[] = ['segment' => $segment, 'pcs' => count($devices), 'relay' => null, 'kind' => 'alone'];
            } elseif ($keepRelay) {
                $pick = $marked[0] ?? null;
                if ($pick === null) {
                    usort($devices, fn (Device $a, Device $b) => (int) $b->last_seen_at?->getTimestamp() <=> (int) $a->last_seen_at?->getTimestamp());
                    $pick = $devices[0];
                }
                $rows[] = ['segment' => $segment, 'pcs' => count($devices), 'relay' => (string) $pick->hostname, 'kind' => $marked !== [] ? 'marked' : 'recent'];
            } else {
                $rows[] = ['segment' => $segment, 'pcs' => count($devices), 'relay' => null, 'kind' => 'none'];
            }
        }

        return $rows;
    }

    private function segmentOf(Device $device): ?string
    {
        return $this->planner->segmentKey(is_array($device->tags) ? $device->tags : []);
    }

    /**
     * @param  array<string,Device>  $devices
     * @return array<string,int> segment => number of PCs
     */
    private function countPerSegment(array $devices): array
    {
        $count = [];
        foreach ($devices as $device) {
            if (($segment = $this->segmentOf($device)) !== null) {
                $count[$segment] = ($count[$segment] ?? 0) + 1;
            }
        }

        return $count;
    }

    /**
     * Segments (of the wanted ones) in which a DMS PC outside $excludeIds is online. With $asDevices the device is returned (a marked relay first).
     *
     * @param  list<string>  $excludeIds
     * @param  list<string>  $segments
     * @return array<string,mixed> segment => true (or the Device)
     */
    private function onlineOutside(array $excludeIds, array $segments, ?CarbonInterface $now, bool $asDevices = false): array
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $cutoff = $now->subMinutes(max(1, $this->settings->offlineAfterMinutes()));
        $exclude = array_flip($excludeIds);
        $wanted = array_flip($segments);
        $found = [];
        foreach (Device::query()->whereNotNull('last_seen_at')->where('last_seen_at', '>=', $cutoff)->select(['id', 'hostname', 'tags', 'wake_relay', 'last_seen_at'])->cursor() as $d) {
            if (isset($exclude[(string) $d->id])) {
                continue;
            }
            $segment = $this->planner->segmentKey(is_array($d->tags) ? $d->tags : []);
            if ($segment === null || ! isset($wanted[$segment])) {
                continue;
            }
            if (! $asDevices) {
                $found[$segment] = true;
            } elseif (! isset($found[$segment]) || ((bool) $d->wake_relay && ! (bool) $found[$segment]->wake_relay)) {
                $found[$segment] = $d;
            }
        }

        return $found;
    }
}

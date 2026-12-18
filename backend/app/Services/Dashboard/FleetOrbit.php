<?php

namespace App\Services\Dashboard;

/**
 * Layout of the Fleet orbit (modern Groups page, partials/modern-desk/fleet-orbit): DMS in the middle, one sector per device group, each group's PCs on rings
 * inside its sector, the group's name outside. Pure geometry: it takes the fleet dots the controller already read
 * (same permission, same 400-device limit) and returns coordinates for one SVG of WIDTH x HEIGHT.
 */
final class FleetOrbit
{
    public const WIDTH = 1000;

    public const HEIGHT = 820;

    public const CX = 500;

    public const CY = 410;

    /** Radius of the group hubs; the sector band sits just outside it. */
    public const HUB_R = 118;

    public const FIRST_RING = 182;

    public const RING_STEP = 19;

    /** Named groups shown on their own; the rest are drawn together as "Other groups". */
    public const MAX_GROUPS = 9;

    /** Group colors (no teal, amber or red: those mean online, waiting and quarantined). */
    public const PALETTE = ['#7dd3fc', '#c4b5fd', '#f9a8d4', '#bef264', '#fdba74', '#a5b4fc', '#e879f9', '#93c5fd', '#d9f99d', '#fecdd3'];

    /**
     * @param  list<array{id: string, name: string, state: string, group?: ?string, group_id?: ?string}>  $dots
     * @return array{groups: list<array<string, mixed>>, devices: list<array<string, mixed>>, dot: float, labelRadius: float, viewBox: string}
     */
    public static function layout(array $dots): array
    {
        if ($dots === []) {
            return ['groups' => [], 'devices' => [], 'dot' => 0.0, 'labelRadius' => 0.0, 'viewBox' => '0 0 '.self::WIDTH.' '.self::HEIGHT];
        }

        // Buckets: one per named group, then "Other groups" (beyond MAX_GROUPS), then the PCs in no group.
        $named = [];
        $none = [];
        foreach ($dots as $d) {
            $gid = $d['group_id'] ?? null;
            if ($gid === null || $gid === '') {
                $none[] = $d;
            } else {
                $named[$gid] ??= ['name' => (string) ($d['group'] ?? ''), 'devices' => []];
                $named[$gid]['devices'][] = $d;
            }
        }
        uasort($named, fn ($a, $b) => [count($b['devices']), mb_strtolower($a['name'])] <=> [count($a['devices']), mb_strtolower($b['name'])]);
        $buckets = [];
        $other = [];
        foreach ($named as $gid => $g) {
            if (count($buckets) < self::MAX_GROUPS) {
                $buckets[] = ['key' => (string) $gid, 'id' => (string) $gid, 'kind' => 'group', 'name' => $g['name'], 'devices' => $g['devices']];
            } else {
                array_push($other, ...$g['devices']);
            }
        }
        if ($other !== []) {
            $buckets[] = ['key' => 'other', 'id' => null, 'kind' => 'other', 'name' => null, 'devices' => $other];
        }
        if ($none !== []) {
            $buckets[] = ['key' => 'none', 'id' => null, 'kind' => 'none', 'name' => null, 'devices' => $none];
        }

        // Sectors: a share of the circle by size, with a floor so a small group is still easy to point at.
        $total = count($dots);
        $g = count($buckets);
        $gap = $g > 1 ? 0.07 : 0.0;
        $floor = max(1.0, $total * 0.05);
        $weights = array_map(fn ($b) => count($b['devices']) + $floor, $buckets);
        $sum = array_sum($weights);
        $available = 2 * M_PI - $g * $gap;
        $start = -M_PI / 2 + $gap / 2;
        foreach ($buckets as $i => $b) {
            $buckets[$i]['from'] = $start;
            $buckets[$i]['span'] = $available * $weights[$i] / $sum;
            $start += $buckets[$i]['span'] + $gap;
        }

        // One spacing for every sector so the dots look even: the widest that fits every group on the rings.
        $rings = 7;
        $spacing = 22.0;
        $fits = function (float $sp, int $rings) use ($buckets): bool {
            foreach ($buckets as $b) {
                $cap = 0;
                for ($r = 0; $r < $rings; $r++) {
                    $cap += max(1, (int) floor($b['span'] * (self::FIRST_RING + $r * self::RING_STEP) / $sp));
                }
                if ($cap < count($b['devices'])) {
                    return false;
                }
            }

            return true;
        };
        while (! $fits($spacing, $rings)) {
            if ($spacing > 7.0) {
                $spacing -= 0.5;
            } elseif ($rings < 12) {
                $rings++;
            } else {
                break;
            }
        }

        $devices = [];
        $groups = [];
        $outer = self::FIRST_RING;
        foreach ($buckets as $i => $b) {
            usort($b['devices'], fn ($x, $y) => strnatcasecmp($x['name'], $y['name']));
            $left = $b['devices'];
            $counts = ['on' => 0, 'off' => 0, 'pending' => 0, 'quarantined' => 0];
            for ($r = 0; $r < $rings && $left !== []; $r++) {
                $radius = self::FIRST_RING + $r * self::RING_STEP;
                $slots = max(1, (int) floor($b['span'] * $radius / $spacing));
                $take = array_splice($left, 0, $slots);
                $n = count($take);
                foreach ($take as $j => $d) {
                    $a = $b['from'] + ($j + 0.5) / $n * $b['span'];
                    $counts[$d['state']] = ($counts[$d['state']] ?? 0) + 1;
                    $devices[] = $d + [
                        'gk' => $b['key'],
                        'x' => round(self::CX + $radius * cos($a), 1),
                        'y' => round(self::CY + $radius * sin($a), 1),
                        // 0..1 around the circle from the top: the order the dots appear in when the view opens.
                        't' => round(fmod($a + M_PI / 2 + 2 * M_PI, 2 * M_PI) / (2 * M_PI), 3),
                    ];
                }
                $outer = max($outer, $radius);
            }
            foreach ($left as $d) {
                // Only reached past 12 rings, far beyond the 400-device limit: such a PC is still counted, not drawn.
                $counts[$d['state']] = ($counts[$d['state']] ?? 0) + 1;
            }
            $mid = $b['from'] + $b['span'] / 2;
            $groups[] = [
                'key' => $b['key'], 'id' => $b['id'], 'kind' => $b['kind'], 'name' => $b['name'],
                'color' => $b['kind'] === 'group' ? self::PALETTE[$i % count(self::PALETTE)] : '#cbd5e1',
                'count' => count($b['devices']), 'counts' => $counts,
                'hub' => ['x' => round(self::CX + self::HUB_R * cos($mid), 1), 'y' => round(self::CY + self::HUB_R * sin($mid), 1)],
                'mid' => $mid,
                'arc' => self::arc(self::HUB_R + 30, $b['from'], $b['span']),
            ];
        }
        $labelRadius = $outer + 30;
        foreach ($groups as $i => $grp) {
            $cos = cos($grp['mid']);
            $sin = sin($grp['mid']);
            // Two lines of text (name, then the online count): above the orbit they grow upward, below it downward.
            $groups[$i]['label'] = [
                'x' => round(self::CX + $labelRadius * $cos, 1),
                'y' => round(self::CY + $labelRadius * $sin + ($sin < -0.3 ? -14 : ($sin > 0.3 ? 10 : 0)), 1),
                'anchor' => $cos > 0.25 ? 'start' : ($cos < -0.25 ? 'end' : 'middle'),
            ];
            unset($groups[$i]['mid']);
        }

        // The drawing is cropped to what it uses (with room for the group names beside and above it), so it fills its panel.
        $padX = $labelRadius + 190;
        $padY = $labelRadius + 44;
        $viewBox = sprintf('%d %d %d %d', self::CX - $padX, self::CY - $padY, 2 * $padX, 2 * $padY);

        return ['groups' => $groups, 'devices' => $devices, 'dot' => round(min(6.0, max(2.6, $spacing * 0.3)), 1), 'labelRadius' => $labelRadius, 'viewBox' => $viewBox];
    }

    /** SVG path of a circular arc around the center. */
    private static function arc(float $r, float $from, float $span): string
    {
        $span = min($span, 2 * M_PI - 0.001);
        $x1 = self::CX + $r * cos($from);
        $y1 = self::CY + $r * sin($from);
        $x2 = self::CX + $r * cos($from + $span);
        $y2 = self::CY + $r * sin($from + $span);

        return sprintf('M%.1f %.1f A%.1f %.1f 0 %d 1 %.1f %.1f', $x1, $y1, $r, $r, $span > M_PI ? 1 : 0, $x2, $y2);
    }
}

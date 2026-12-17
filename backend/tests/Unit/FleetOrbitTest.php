<?php

namespace Tests\Unit;

use App\Services\Dashboard\FleetOrbit;
use PHPUnit\Framework\TestCase;

/** The Orbit view's layout: every PC drawn once, in its group's sector, nothing overlapping, the small groups merged. */
class FleetOrbitTest extends TestCase
{
    /** @return list<array{id: string, name: string, state: string, group: ?string, group_id: ?string}> */
    private function fleet(array $sizes, int $loose = 0): array
    {
        $dots = [];
        $states = ['on', 'on', 'on', 'off', 'pending', 'quarantined'];
        foreach ($sizes as $g => $n) {
            for ($i = 1; $i <= $n; $i++) {
                $dots[] = ['id' => "g{$g}-{$i}", 'name' => sprintf('PC-%02d-%03d', $g, $i), 'state' => $states[$i % 6], 'group' => "Group {$g}", 'group_id' => "gid-{$g}"];
            }
        }
        for ($i = 1; $i <= $loose; $i++) {
            $dots[] = ['id' => "x-{$i}", 'name' => "LOOSE-{$i}", 'state' => 'off', 'group' => null, 'group_id' => null];
        }

        return $dots;
    }

    public function test_an_empty_fleet_draws_nothing(): void
    {
        $o = FleetOrbit::layout([]);

        $this->assertSame([], $o['groups']);
        $this->assertSame([], $o['devices']);
    }

    public function test_every_pc_is_drawn_once_inside_its_groups_sector_without_overlapping(): void
    {
        $dots = $this->fleet([40, 25, 3, 1], 6);
        $o = FleetOrbit::layout($dots);

        $this->assertCount(count($dots), $o['devices']);
        $this->assertSame(array_column($dots, 'id'), array_values(array_intersect(array_column($dots, 'id'), array_column($o['devices'], 'id'))));
        $this->assertSame(['gid-0', 'gid-1', 'gid-2', 'gid-3', 'none'], array_column($o['groups'], 'key'), 'Biggest group first, the PCs in no group last.');
        $this->assertSame([40, 25, 3, 1, 6], array_column($o['groups'], 'count'));

        foreach ($o['devices'] as $i => $a) {
            foreach (array_slice($o['devices'], $i + 1) as $b) {
                $this->assertGreaterThan(2 * $o['dot'], hypot($a['x'] - $b['x'], $a['y'] - $b['y']), "{$a['id']} and {$b['id']} overlap.");
            }
            $r = hypot($a['x'] - FleetOrbit::CX, $a['y'] - FleetOrbit::CY);
            $this->assertGreaterThanOrEqual(FleetOrbit::FIRST_RING - 0.2, $r);
            $this->assertLessThan($o['labelRadius'], $r);
            $this->assertGreaterThanOrEqual(0, $a['t']);
            $this->assertLessThanOrEqual(1, $a['t']);
        }
    }

    public function test_counts_follow_the_states(): void
    {
        $o = FleetOrbit::layout($this->fleet([12]));

        $this->assertSame(['on' => 6, 'off' => 2, 'pending' => 2, 'quarantined' => 2], $o['groups'][0]['counts']);
    }

    public function test_groups_past_the_limit_are_drawn_together_as_other_groups(): void
    {
        $o = FleetOrbit::layout($this->fleet(array_fill(0, FleetOrbit::MAX_GROUPS + 3, 4)));

        $this->assertCount(FleetOrbit::MAX_GROUPS + 1, $o['groups']);
        $last = end($o['groups']);
        $this->assertSame('other', $last['kind']);
        $this->assertNull($last['id']);
        $this->assertSame(12, $last['count']);
        $this->assertCount((FleetOrbit::MAX_GROUPS + 3) * 4, $o['devices']);
    }

    public function test_four_hundred_pcs_in_one_group_still_fit(): void
    {
        $o = FleetOrbit::layout($this->fleet([400]));

        $this->assertCount(400, $o['devices']);
        $this->assertSame(400, array_sum($o['groups'][0]['counts']));
        $this->assertMatchesRegularExpression('/^-?\d+ -?\d+ \d+ \d+$/', $o['viewBox']);
    }
}

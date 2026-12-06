<?php

namespace Tests\Unit\GroupPolicy;

use App\Services\GroupPolicy\GpLinkParser;
use App\Services\GroupPolicy\GpoContainer;
use App\Services\GroupPolicy\OuTree;
use PHPUnit\Framework\TestCase;

/** The OU tree behind the Organisation page, and the GPO precedence it shows (as Group Policy Management does). */
class OuTreeTest extends TestCase
{
    private const BASE = 'DC=ciu,DC=local';

    private static function gplink(array $links): string
    {
        // [guid => options] in link order 1 first.
        return implode('', array_map(fn ($g, $o) => '[LDAP://cn={'.$g.'},cn=policies,cn=system,'.self::BASE.';'.$o.']', array_keys($links), $links));
    }

    private static function container(string $dn, string $type, array $links = [], bool $block = false, int $depth = 0): GpoContainer
    {
        $raw = self::gplink($links);

        return new GpoContainer($dn, $type === 'domain' ? 'ciu.local' : substr(explode(',', $dn)[0], 3), $type, $raw, GpLinkParser::parse($raw), $block, $depth);
    }

    private static function guid(string $c): string
    {
        return str_repeat($c, 8).'-'.str_repeat($c, 4).'-'.str_repeat($c, 4).'-'.str_repeat($c, 4).'-'.str_repeat($c, 12);
    }

    private function tree(bool $blockLab = false): OuTree
    {
        [$a, $b, $c, $d, $e] = array_map([self::class, 'guid'], ['A', 'B', 'C', 'D', 'E']);

        return new OuTree([
            self::container(self::BASE, 'domain', [$a => 0, $b => 2]),                                       // A normal, B enforced
            self::container('OU=Computer Laboratories,'.self::BASE, 'ou', [$c => 0], false, 1),
            self::container('OU=Engineering Lab,OU=Computer Laboratories,'.self::BASE, 'ou', [$d => 0, $e => 1], $blockLab, 2), // E turned off
            self::container('OU=Staff,'.self::BASE, 'ou', [], false, 1),
        ], [
            'ENG-PC01' => 'OU=Engineering Lab,OU=Computer Laboratories,'.self::BASE,
            'ENG-PC02' => 'OU=Engineering Lab,OU=Computer Laboratories,'.self::BASE,
            'NEW-PC09' => 'CN=Computers,'.self::BASE,
        ]);
    }

    private function names(array $effective): array
    {
        return array_map(fn ($e) => $e['link']->guid[1].($e['inherited'] ? '^' : ''), $effective);
    }

    public function test_tree_shape_counts_and_unplaced_computers(): void
    {
        $tree = $this->tree();
        $root = strtolower(self::BASE);
        $labs = strtolower('OU=Computer Laboratories,'.self::BASE);
        $eng = strtolower('OU=Engineering Lab,OU=Computer Laboratories,'.self::BASE);

        $this->assertSame([$labs, strtolower('OU=Staff,'.self::BASE)], $tree->children($root));
        $this->assertSame([$root, $labs, $eng, strtolower('OU=Staff,'.self::BASE)], $tree->ordered());
        $this->assertSame(['ENG-PC01', 'ENG-PC02'], $tree->computers($eng));
        $this->assertSame([2, 2, 2], [$tree->total($eng), $tree->total($labs), $tree->total($root)]);
        $this->assertSame(['CN=Computers,'.self::BASE => ['NEW-PC09']], $tree->unplaced());
        $this->assertTrue($tree->within($eng, $labs));
        $this->assertFalse($tree->within($labs, $eng));
        $this->assertSame(['ciu.local', 'Computer Laboratories', 'Engineering Lab'], array_map(fn ($c) => $c->name, $tree->path($eng)));
    }

    public function test_precedence_enforced_first_then_closest_ou_first_and_turned_off_links_left_out(): void
    {
        $eng = strtolower('OU=Engineering Lab,OU=Computer Laboratories,'.self::BASE);

        // Enforced B (domain), then D (the lab itself), C (its parent OU), A (domain). E is turned off.
        $this->assertSame(['B^', 'D', 'C^', 'A^'], $this->names($this->tree()->effectiveLinks($eng)));
        // Blocking inheritance on the lab keeps only the enforced link from above.
        $this->assertSame(['B^', 'D'], $this->names($this->tree(true)->effectiveLinks($eng)));
        $this->assertSame(['B', 'A'], $this->names($this->tree()->effectiveLinks(strtolower(self::BASE))));
    }

    public function test_parent_dn_respects_escaped_commas(): void
    {
        $this->assertSame('OU=Labs,DC=ciu,DC=local', OuTree::parentDn('OU=Smith\, John,OU=Labs, DC=ciu,DC=local'));
        $this->assertSame('', OuTree::parentDn('DC=local'));
    }
}

<?php

namespace Tests\Unit;

use App\Support\Branding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BrandingContrastTest extends TestCase
{
    /** @return array<string,array{string}> */
    public static function colours(): array
    {
        return [
            'stock sky blue' => ['#0EA5E9'], 'yellow' => ['#FFFF00'], 'white' => ['#FFFFFF'], 'black' => ['#000000'],
            'light grey' => ['#CCCCCC'], 'lime' => ['#32CD32'], 'navy' => ['#000080'], 'orange' => ['#F97316'], 'pink' => ['#FFC0CB'],
            'pure red' => ['#FF0000'], 'dark purple' => ['#2E0854'],
        ];
    }

    #[DataProvider('colours')]
    public function test_derived_colours_are_always_readable(string $primary): void
    {
        $d = Branding::derive($primary);

        // Light theme: strong colour as text and button background on white and on its own soft tint; label text on the button.
        $this->assertGreaterThanOrEqual(4.5, Branding::contrast($d['strong'], '#FFFFFF'), "strong text on white for $primary");
        $this->assertGreaterThanOrEqual(4.5, Branding::contrast($d['strong'], $d['soft_light']), "strong text on soft tint for $primary");
        $this->assertGreaterThanOrEqual(4.5, Branding::contrast($d['on_strong'], $d['strong']), "button label for $primary");

        // Dark theme.
        $this->assertGreaterThanOrEqual(4.5, Branding::contrast($d['on_dark'], '#111C2D'), "accent text on dark surface for $primary");
        $this->assertGreaterThanOrEqual(4.5, Branding::contrast($d['on_dark'], '#0F172A'), "accent text on dark bg for $primary");
        $this->assertGreaterThanOrEqual(4.5, Branding::contrast($d['on_dark'], $d['soft_dark']), "accent text on dark soft tint for $primary");
        $this->assertGreaterThanOrEqual(4.5, Branding::contrast($d['on_on_dark'], $d['on_dark']), "dark button label for $primary");
    }

    public function test_a_readable_colour_is_kept_and_an_unreadable_one_is_derived(): void
    {
        $this->assertSame('#0369A1', Branding::derive('#0369A1')['strong'], 'already readable: unchanged');
        $yellow = Branding::derive('#FFFF00');
        $this->assertNotSame('#FFFF00', $yellow['strong']);
        $this->assertSame('#FFFF00', $yellow['primary'], 'the configured colour itself is preserved for decorative use');
    }

    public function test_invalid_colour_falls_back_to_the_default(): void
    {
        $this->assertSame(Branding::DEFAULT_PRIMARY, Branding::derive('not-a-colour')['primary']);
    }
}

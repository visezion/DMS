<?php

namespace Tests\Unit;

use App\Support\UiTextLocalizer;
use Tests\TestCase;

/**
 * Date labels are collected on the day a page was written, so the Turkish dictionary only held "Dec #" and "Nov #". On 1 January
 * every chart label was English in Turkish. The other months are derived from the ones the dictionary has.
 */
class UiTextLocalizerMonthsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        UiTextLocalizer::fake([
            'Dec # #' => '# Ara #',
            'Dec # #: # successful, # failed' => '# Ara #: # başarılı, # başarısız',
            'Mar # search' => 'Arama # Mar',
        ]);
    }

    protected function tearDown(): void
    {
        UiTextLocalizer::fake(null);
        parent::tearDown();
    }

    private function tr(string $text): string
    {
        return app(UiTextLocalizer::class)->translatePlain($text, 'tr')['text'];
    }

    public function test_every_month_is_derived_from_a_known_one(): void
    {
        $this->assertSame('1 Oca 00:00: 0 başarılı, 0 başarısız', $this->tr('Jan 1 00:00: 0 successful, 0 failed'));
        $this->assertSame('15 Ağu 09:00', $this->tr('Aug 15 09:00'));
        $this->assertSame('29 Ara 14:00', $this->tr('Dec 29 14:00'));
    }

    public function test_only_the_month_word_changes_in_the_translation(): void
    {
        // "Arama" (search) holds "Ara" but is not the month; "Mar" is replaced only as a whole word.
        $this->assertSame('Arama 3 Nis', $this->tr('Apr 3 search'));
    }

    public function test_english_text_is_unchanged(): void
    {
        $this->assertSame('Jan 1 00:00', app(UiTextLocalizer::class)->translatePlain('Jan 1 00:00', 'en')['text']);
    }
}

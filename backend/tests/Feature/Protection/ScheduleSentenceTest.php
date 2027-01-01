<?php

namespace Tests\Feature\Protection;

use App\Support\Protection\ProtectionFormat;
use Tests\TestCase;

/**
 * The schedule sentence was assembled from English pieces around the day names and the time zone, so the Turkish page showed
 * it in English (production-readiness crawl, 2027-01-01). It is now one translated template per kind of schedule.
 */
class ScheduleSentenceTest extends TestCase
{
    private function weekly(?string $end = null): array
    {
        return [
            'recurrence' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [6, 7], 'start_date' => '2026-12-20', 'end_date' => $end],
            'local_start_time' => '23:30',
            'timezone' => 'Europe/Nicosia',
        ];
    }

    public function test_english_sentences_read_as_before(): void
    {
        app()->setLocale('en');
        $this->assertSame('Every week on Sat, Sun at 23:30 (Europe/Nicosia), from 2026-12-20', ProtectionFormat::recurrence($this->weekly()));
        $this->assertSame('Every week on Sat, Sun at 23:30 (Europe/Nicosia), from 2026-12-20 until 2027-03-01', ProtectionFormat::recurrence($this->weekly('2027-03-01')));
        $this->assertSame('Every 3 days at 06:00 (UTC), from 2026-12-01', ProtectionFormat::recurrence([
            'recurrence' => ['type' => 'daily', 'interval' => 3, 'start_date' => '2026-12-01'], 'local_start_time' => '06:00', 'timezone' => 'UTC',
        ]));
        $this->assertSame('Once on 2026-12-24 at 20:00 (UTC)', ProtectionFormat::recurrence([
            'recurrence' => ['type' => 'once', 'start_date' => '2026-12-24'], 'local_start_time' => '20:00', 'timezone' => 'UTC',
        ]));
        $this->assertSame('Every month on day 15 at 02:00 (UTC), from 2026-12-01', ProtectionFormat::recurrence([
            'recurrence' => ['type' => 'monthly', 'interval' => 1, 'day_of_month' => 15, 'start_date' => '2026-12-01'], 'local_start_time' => '02:00', 'timezone' => 'UTC',
        ]));
    }

    public function test_turkish_sentences_are_translated_with_the_data_kept(): void
    {
        app()->setLocale('tr');
        $this->assertSame('Her hafta Cmt, Paz günleri, saat 23:30 (Europe/Nicosia), 2026-12-20 tarihinden itibaren', ProtectionFormat::recurrence($this->weekly()));
        $this->assertSame('Her hafta Cmt, Paz günleri, saat 23:30 (Europe/Nicosia), 2026-12-20 ile 2027-03-01 arasında', ProtectionFormat::recurrence($this->weekly('2027-03-01')));
    }
}

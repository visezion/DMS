<?php

namespace Tests\Feature\Protection\Web;

use App\Support\Protection\UiOperations;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/** The bulk action review page must be fully Turkish on the Turkish UI (R4-14, R4-32). */
class ReviewPageTurkishTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    public function test_the_review_page_of_every_operation_has_no_english_left_in_turkish(): void
    {
        $user = $this->makeUser(['protection.view', 'protection.operate', 'protection.manage', 'protection.releases', 'protection.recovery']);
        $this->actingAs($user);
        $a = $this->deviceWithState('LAB-PC-001');
        $b = $this->deviceWithState('LAB-PC-002');
        $localizer = app(UiTextLocalizer::class);
        $left = [];
        $seen = 0;

        foreach (UiOperations::all() as $op) {
            $response = $this->from(route('admin.protection.devices'))->post(route('admin.protection.actions.start'), ['op' => $op->key, 'device_ids' => [$a->id, $b->id]]);
            $location = (string) $response->headers->get('Location');
            if (! preg_match('#/admin/protection/actions/review/[A-Za-z0-9]{40}$#', $location)) {
                continue;
            }
            $html = (string) $this->get($location)->getContent();
            $seen++;
            foreach ($localizer->untranslated($html, 'tr', ['DMS', 'PC', 'LAB-PC-001', 'LAB-PC-002', 'LAB', 'PC\'ler', 'UWF', 'RAM', 'MiB', 'GiB', 'MB', 'GB', 'DNS', 'IP', 'URL', 'HTTPS', 'HTTP', 'BIOS', 'UEFI', 'VHDX', 'devices', 'native_engine_outdated']) as $phrase) {
                // The confirm button is built from a translation key in the user's language (checked below), not from the dictionary.
                if (preg_match('/ on \d+ devices?$/', $phrase) === 1) {
                    continue;
                }
                $left[$phrase] = true;
            }
        }

        $this->assertGreaterThan(5, $seen);
        $this->assertSame([], array_keys($left));
    }

    public function test_the_turkish_review_page_names_the_count_and_the_action_in_turkish(): void
    {
        $user = $this->makeUser(['protection.view', 'protection.operate', 'protection.manage']);
        $this->actingAs($user);
        $a = $this->deviceWithState('LAB-PC-001');
        $b = $this->deviceWithState('LAB-PC-002');
        $response = $this->from(route('admin.protection.devices'))->post(route('admin.protection.actions.start'), ['op' => 'freeze_next', 'device_ids' => [$a->id, $b->id]]);
        $location = (string) $response->headers->get('Location');

        $tr = (string) $this->withSession(['locale' => 'tr'])->get($location)->getContent();
        $this->assertStringContainsString('Sonraki yeniden başlatmada dondur (2 cihaz)', $tr);
        $this->assertStringContainsString('Onaylamadan önce kontrol edin', $tr);
        $this->assertStringContainsString('Etkilenen cihazlar', $tr);
        $this->assertStringContainsString('Vazgeç, hiçbir şey gönderme', $tr);
        preg_match_all('/>([^<]*\bdevices\b[^<]*)</', (string) preg_replace('/<(script|style)\b.*?<\/\1>/s', '', $tr), $found);
        $this->assertSame([], $found[1], 'no English plural left in a text node');

        $en = (string) $this->withSession(['locale' => 'en'])->get($location)->getContent();
        $this->assertStringContainsString('Freeze on next restart on 2 devices', $en);
    }
}

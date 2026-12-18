<?php

namespace Tests\Feature\Web;

use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Records and help: the audit log as a timeline river with a filter capsule. */
class ModernDeskRecordsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_timeline_shows_events_and_keeps_the_filter_fields_and_the_table(): void
    {
        $user = $this->makeSuperAdmin();
        $this->actingAs($user);
        app(AuditLogger::class)->log('policy.create', 'device', 'abc-123', null, null, $user->id);
        app(AuditLogger::class)->log('gpo.create', 'device_group', 'g-9', null, ['x' => 1], $user->id);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.audit'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="records"', $html);
        $this->assertStringContainsString('mu-only mu-desk-records', $html);
        $this->assertStringContainsString('data-mu-records-river', $html);
        $this->assertStringContainsString('IntersectionObserver', $html);
        $this->assertSame(2, substr_count($html, 'data-mu-records-event>'));
        $this->assertStringContainsString('policy.create', $html);
        $this->assertStringContainsString('data-side="l"', $html);
        $this->assertStringContainsString('data-side="r"', $html);
        foreach (['name="action"', 'name="user"', 'name="from"', 'name="to"'] as $field) {
            $this->assertStringContainsString($field, $html);
        }
        $this->assertStringContainsString('data-mu-records-filter', $html);
        // The classic table, details and pagination area stay.
        $this->assertStringContainsString('data-audit-details=', $html);
        $this->assertStringContainsString('id="audit-table"', $html);
        $this->assertStringContainsString('prefers-reduced-motion', $html);
    }

    public function test_empty_log_filter_and_turkish_render(): void
    {
        $user = $this->makeSuperAdmin();
        $this->actingAs($user);
        app(AuditLogger::class)->log('policy.create', 'device', 'abc-123', null, null, $user->id);

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.audit', ['action' => 'zzz-nothing']))->assertOk()->getContent();
        $this->assertStringContainsString('Bu filtreyle eşleşen denetim kaydı yok', $html);

        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.audit'))->assertOk()->getContent();
        foreach (['Tam kayıt', 'olay günlükte', 'bu sayfada', 'Kayıt, en yeni en üstte', 'Denetim zaman çizelgesi'] as $tr) {
            $this->assertStringContainsString($tr, $html);
        }
    }
}

<?php

namespace Tests\Feature\Web;

use App\Models\Helpdesk\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, People and support: the ticket queue as an Inbox (mailboxes, conversation list, reading pane). */
class ModernDeskPeopleTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function ticket(int $n, string $subject, string $priority = 'high'): Ticket
    {
        return Ticket::query()->create([
            'id' => (string) Str::uuid(), 'number' => $n, 'type' => 'incident', 'priority' => $priority, 'status' => 'open',
            'subject' => $subject, 'description' => 'The printer on floor two jams.', 'requester_name' => 'Ayse Demir', 'source' => 'admin',
        ]);
    }

    public function test_empty_inbox_shows_the_animated_tray_and_the_mailboxes(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.helpdesk.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-mu-desk="people"', $html);
        $this->assertStringContainsString('mu-only mu-desk-people', $html);
        $this->assertStringContainsString('mu-people-tray', $html);
        $this->assertStringContainsString('Mailboxes', $html);
        $this->assertStringContainsString('Assigned to me', $html);
        $this->assertStringContainsString('New ticket', $html);
        $this->assertStringNotContainsString('data-mu-people-pick="', $html);
        // The classic filter form still holds the full filters.
        $this->assertStringContainsString('data-ticket-filter', $html);
    }

    public function test_inbox_with_tickets_lists_them_and_reads_the_first(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $a = $this->ticket(1, 'Printer jams on floor two', 'critical');
        $this->ticket(2, 'VPN is slow', 'low');
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.helpdesk.index'))->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'data-mu-people-pick='));
        $this->assertStringContainsString('data-mu-people-pane="0"', $html);
        $this->assertStringContainsString('Printer jams on floor two', $html);
        $this->assertStringContainsString('>AD<', $html);
        $this->assertStringContainsString(route('admin.helpdesk.show', ['ticketId' => $a->id]), $html);
        $this->assertStringContainsString('data-ticket-table', $html);
        $this->assertStringContainsString('prefers-reduced-motion', $html);
    }

    public function test_turkish_render(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->ticket(1, 'Printer jams');
        $html = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.helpdesk.index'))->assertOk()->getContent();

        foreach (['Posta kutuları', 'Bana atananlar', 'Tüm destek talepleri', 'Okuma bölmesi', 'Açılış'] as $tr) {
            $this->assertStringContainsString($tr, $html);
        }
        $this->assertStringNotContainsString('>Mailboxes<', $html);
    }
}

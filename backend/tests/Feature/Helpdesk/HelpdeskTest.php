<?php

namespace Tests\Feature\Helpdesk;

use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DeviceSecurityEvent;
use App\Models\Helpdesk\KbArticle;
use App\Models\Helpdesk\Ticket;
use App\Models\Helpdesk\TicketEvent;
use App\Models\Identity\DirectoryUser;
use App\Models\Patch\PatchRunDevice;
use App\Models\ProtectionEvent;
use App\Models\User;
use App\Services\Assets\Settings;
use App\Services\Helpdesk\EventTicketCreator;
use App\Services\Helpdesk\HelpdeskReports;
use App\Services\Helpdesk\KbRenderer;
use App\Services\Helpdesk\SlaService;
use App\Services\Helpdesk\TicketException;
use App\Services\Helpdesk\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class HelpdeskTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function svc(): TicketService
    {
        return app(TicketService::class);
    }

    private function ticket(array $over = [], ?User $actor = null): Ticket
    {
        return $this->svc()->create($over + ['subject' => 'Printer jams', 'type' => 'incident', 'priority' => 'high'], $actor);
    }

    public function test_sla_due_times_and_breach_flags(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->assertNull($this->ticket()->resolve_due_at, 'no targets configured means no due time');

        app(SlaService::class)->save(['high' => ['response_minutes' => 30, 'resolve_minutes' => 240], 'low' => ['resolve_minutes' => 4320]]);
        $t = $this->ticket();
        $this->assertTrue($t->response_due_at->equalTo(Carbon::parse('2026-12-01 09:30:00')));
        $this->assertTrue($t->resolve_due_at->equalTo(Carbon::parse('2026-12-01 13:00:00')));
        $this->assertFalse($t->response_breached);

        // 31 minutes later with no reply: the sweep flags the response breach, not yet the resolution.
        Carbon::setTestNow('2026-12-01 09:31:00');
        $this->assertSame(1, app(SlaService::class)->sweep());
        $t->refresh();
        $this->assertTrue($t->response_breached);
        $this->assertFalse($t->resolve_breached);

        // A public staff reply stops the response clock; resolving after the due time breaches resolution.
        $staff = $this->makeUser(['helpdesk.work']);
        $fresh = $this->ticket();
        Carbon::setTestNow('2026-12-01 09:40:00');
        $this->svc()->comment($fresh, 'On it', 'public', $staff);
        $this->assertFalse($fresh->refresh()->response_breached);
        Carbon::setTestNow('2026-12-01 14:00:00');
        $this->svc()->transition($fresh, 'open', $staff);
        $this->svc()->transition($fresh, 'resolved', $staff);
        $this->assertTrue($fresh->refresh()->resolve_breached);

        // Priority change recomputes due times from creation.
        $other = $this->ticket(['priority' => 'medium']);
        $this->assertNull($other->resolve_due_at);
        $this->svc()->setPriority($other, 'low', $staff);
        $this->assertTrue($other->refresh()->resolve_due_at->equalTo($other->created_at->copy()->addMinutes(4320)));
    }

    public function test_workflow_rules_and_history(): void
    {
        $staff = $this->makeUser(['helpdesk.work']);
        $t = $this->ticket();
        $this->assertSame('new', $t->status);
        $this->svc()->transition($t, 'open', $staff);
        $this->svc()->transition($t, 'resolved', $staff, 'fixed');
        $this->assertNotNull($t->refresh()->resolved_at);
        $this->svc()->transition($t, 'closed', $staff);
        $this->assertNotNull($t->refresh()->closed_at);
        try {
            $this->svc()->transition($t, 'resolved', $staff);
            $this->fail('closed -> resolved must be refused');
        } catch (TicketException) {
        }
        $this->svc()->transition($t, 'open', $staff); // reopen
        $this->assertNull($t->refresh()->resolved_at);

        $types = TicketEvent::query()->where('ticket_id', $t->id)->pluck('type')->all();
        $this->assertContains('created', $types);
        $this->assertGreaterThanOrEqual(4, count(array_keys($types, 'status')));

        $this->expectException(\LogicException::class);
        TicketEvent::query()->where('ticket_id', $t->id)->first()->delete();
    }

    public function test_ai_may_draft_but_never_close_or_approve(): void
    {
        $staff = $this->makeUser(['helpdesk.work', 'helpdesk.manage']);
        $t = $this->ticket();
        $draft = $this->svc()->addAiDraft($t, 'Suggested reply: restart the spooler.');
        $this->assertSame('internal', $draft->visibility);
        $this->assertTrue($draft->ai_draft);
        $this->assertNull($t->refresh()->first_response_at, 'a draft is not a response');

        foreach (['resolved', 'cancelled'] as $to) {
            try {
                $this->svc()->transition($t, $to, $staff, null, true);
                $this->fail('AI closed a ticket');
            } catch (TicketException) {
            }
        }
        try {
            $this->svc()->transition($t, 'open', null);
            $this->fail('no actor accepted');
        } catch (TicketException) {
        }
        $change = $this->ticket(['type' => 'change']);
        try {
            $this->svc()->decideChange($change, true, $staff, null, true);
            $this->fail('AI approved a change');
        } catch (TicketException) {
        }
        $this->assertSame('pending', $this->svc()->approvalStatus($change));

        // Only a person can publish the draft.
        $this->svc()->publishDraft($t, $draft, $staff);
        $this->assertSame('public', $draft->refresh()->visibility);
        $this->assertNotNull($t->refresh()->first_response_at);
    }

    public function test_change_ticket_needs_an_approval_the_requester_may_give_with_a_password(): void
    {
        $requester = $this->makeUser(['helpdesk.work', 'helpdesk.manage']);
        $approver = $this->makeUser(['helpdesk.work', 'helpdesk.manage']);
        $t = $this->svc()->create(['subject' => 'Replace core switch', 'type' => 'change', 'priority' => 'high'], $requester);
        $approval = ApprovalRequest::query()->findOrFail($t->approval_request_id);
        $this->assertSame('change_request', $approval->request_type);

        try {
            $this->svc()->transition($t, 'open', $requester);
            $this->fail('work started without approval');
        } catch (TicketException $e) {
            $this->assertStringContainsString('approval', $e->getMessage());
        }
        // No second-person rule: the requester may approve their own change, but only through the password-confirmed web action.
        $this->actingAs($requester);
        $url = route('admin.helpdesk.approval', ['ticketId' => $t->id]);
        $this->post($url, ['decision' => 'approve', 'confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('pending', $approval->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'helpdesk.change.approve.denied']);
        $this->post($url, ['decision' => 'approve'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('pending', $approval->refresh()->status);
        $this->post($url, ['decision' => 'approve', 'confirm_password' => 'password', 'note' => 'ok'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $approval->refresh()->status);
        $this->assertSame($requester->id, (int) $approval->decided_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'helpdesk.change.approve.confirmed']);
        $this->svc()->transition($t, 'open', $requester);
        $this->assertSame('open', $t->refresh()->status);

        $rejected = $this->svc()->create(['subject' => 'Bad idea', 'type' => 'change'], $requester);
        $this->svc()->decideChange($rejected, false, $approver, 'no');
        $this->assertSame('cancelled', $rejected->refresh()->status);
    }

    public function test_ticket_pages_and_permissions(): void
    {
        $viewer = $this->makeUser(['helpdesk.view']);
        $worker = $this->makeUser(['helpdesk.view', 'helpdesk.work']);
        $manager = $this->makeUser(['helpdesk.view', 'helpdesk.work', 'helpdesk.manage']);
        $nobody = $this->makeUser(['devices.read']);
        $t = $this->ticket(['subject' => 'Visible subject']);

        $this->actingAs($nobody)->get(route('admin.helpdesk.index'))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.helpdesk.index'))->assertOk()->assertSee('Visible subject');
        $this->actingAs($viewer)->get(route('admin.helpdesk.show', ['ticketId' => $t->id]))->assertOk();
        $this->actingAs($viewer)->get(route('admin.helpdesk.reports'))->assertOk();
        $this->actingAs($viewer)->get(route('admin.helpdesk.create'))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.helpdesk.comment', ['ticketId' => $t->id]), ['body' => 'x', 'visibility' => 'internal'])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.helpdesk.status', ['ticketId' => $t->id]), ['status' => 'open'])->assertForbidden();
        $this->actingAs($worker)->get(route('admin.helpdesk.settings'))->assertForbidden();

        $this->actingAs($worker)->post(route('admin.helpdesk.store'), ['subject' => 'From UI', 'type' => 'request', 'priority' => 'low'])->assertRedirect();
        $this->assertTrue(Ticket::query()->where('subject', 'From UI')->exists());
        $this->actingAs($worker)->post(route('admin.helpdesk.comment', ['ticketId' => $t->id]), ['body' => 'Looking', 'visibility' => 'public'])->assertRedirect();
        $this->actingAs($worker)->post(route('admin.helpdesk.status', ['ticketId' => $t->id]), ['status' => 'open'])->assertRedirect();
        $this->assertSame('open', $t->refresh()->status);
        $this->actingAs($worker)->get(route('admin.helpdesk.show', ['ticketId' => $t->id]))->assertOk()->assertSee('Looking');

        // Handing a ticket to somebody else needs manage; taking it yourself does not.
        $this->actingAs($worker)->post(route('admin.helpdesk.update', ['ticketId' => $t->id]), ['assignee_user_id' => $manager->id])->assertForbidden();
        $this->actingAs($worker)->post(route('admin.helpdesk.update', ['ticketId' => $t->id]), ['assignee_user_id' => $worker->id])->assertRedirect();
        $this->assertSame($worker->id, $t->refresh()->assignee_user_id);
        $this->actingAs($manager)->post(route('admin.helpdesk.update', ['ticketId' => $t->id]), ['assignee_user_id' => $manager->id, 'team' => 'Network'])->assertRedirect();
        $this->assertSame('Network', $t->refresh()->team);

        $this->actingAs($manager)->get(route('admin.helpdesk.settings'))->assertOk();
        $this->actingAs($manager)->post(route('admin.helpdesk.settings.sla'), ['sla' => ['critical' => ['response_minutes' => 15, 'resolve_minutes' => 120]]])->assertRedirect();
        $this->assertSame(120, app(SlaService::class)->policies()['critical']['resolve_minutes']);

        // Invalid status moves surface as an error, not a crash.
        $this->actingAs($worker)->from('/x')->post(route('admin.helpdesk.status', ['ticketId' => $t->id]), ['status' => 'closed'])->assertSessionHasErrors('ticket');
    }

    public function test_event_to_ticket_dedupes_while_open(): void
    {
        $device = $this->makeDevice(['hostname' => 'LAB-07']);
        $make = fn () => ProtectionEvent::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'engine_failure', 'severity' => 'critical',
            'message' => 'Engine stopped', 'occurred_at' => now(),
        ]);
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'noise', 'severity' => 'warning', 'occurred_at' => now()]);
        $this->assertSame(0, Ticket::query()->count(), 'warnings do not open tickets');

        $make();
        $make();
        $make();
        $this->assertSame(1, Ticket::query()->count());
        $t = Ticket::query()->firstOrFail();
        $this->assertSame('event', $t->source);
        $this->assertSame($device->id, $t->device_id);
        $this->assertSame(3, (int) $t->occurrences);
        $this->assertSame('incident', $t->type);
        $this->assertStringContainsString('LAB-07', $t->subject);

        // Resolved: the next occurrence opens a fresh ticket.
        $staff = $this->makeUser(['helpdesk.work']);
        $this->svc()->transition($t, 'open', $staff);
        $this->svc()->transition($t, 'resolved', $staff);
        $make();
        $this->assertSame(2, Ticket::query()->count());

        DeviceSecurityEvent::query()->create(['device_id' => $device->id, 'kind' => 'missed_checkin', 'severity' => 'critical', 'fingerprint' => 'a', 'occurred_at' => now()]);
        DeviceSecurityEvent::query()->create(['device_id' => $device->id, 'kind' => 'missed_checkin', 'severity' => 'critical', 'fingerprint' => 'b', 'occurred_at' => now()]);
        $this->assertSame(3, Ticket::query()->count());

        $rd = new PatchRunDevice(['run_id' => (string) Str::uuid(), 'device_id' => $device->id]);
        app(EventTicketCreator::class)->fromPatchFailure($rd);
        app(EventTicketCreator::class)->fromPatchFailure($rd);
        $this->assertSame(4, Ticket::query()->count());
    }

    public function test_automatic_tickets_can_be_switched_off(): void
    {
        Settings::put('helpdesk.auto_tickets', ['enabled' => false, 'protection' => true, 'security' => true, 'patch' => true, 'priority' => 'high']);
        $device = $this->makeDevice();
        ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'x', 'severity' => 'critical', 'occurred_at' => now()]);
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_self_service_form_security(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $manager = $this->makeUser(['helpdesk.view', 'helpdesk.manage']);
        DirectoryUser::query()->create(['id' => (string) Str::uuid(), 'username' => 'real', 'email' => 'real@example.com', 'display_name' => 'Real Person', 'state' => 'active', 'source' => 'local']);

        // Disabled / no token: 404 everywhere, identical for a made-up token.
        $this->get('/helpdesk/request/'.str_repeat('a', 40))->assertNotFound();

        $r = $this->actingAs($manager)->post(route('admin.helpdesk.settings.self'), ['enabled' => '1']);
        $link = session('self_service_link');
        $this->assertNotEmpty($link);
        $this->assertStringContainsString('/helpdesk/request/', $link);
        $token = basename($link);
        $this->assertStringNotContainsString($token, json_encode(\DB::table('control_plane_settings')->get()), 'token is stored hashed');
        auth()->logout();

        $this->get('/helpdesk/request/'.str_repeat('b', 40))->assertNotFound();
        $page = $this->get($link)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('name="website"', $page->getContent());

        $stamp = Crypt::encryptString((string) (time() - 30));
        $body = ['name' => 'Pat', 'email' => 'pat@example.com', 'subject' => 'Cannot print', 'description' => '<script>alert(1)</script> please help', 'stamp' => $stamp];

        // A wrong token never creates anything.
        $this->post('/helpdesk/request/'.str_repeat('b', 40), $body)->assertNotFound();
        $this->assertSame(0, Ticket::query()->count());

        // Honeypot filled: same response as success, nothing created.
        $honey = $this->post($link, $body + ['website' => 'http://spam'])->assertRedirect($link);
        $this->assertSame(0, Ticket::query()->count());
        // Too fast (bot): same response, nothing created.
        $this->post($link, array_merge($body, ['stamp' => Crypt::encryptString((string) time())]))->assertRedirect($link);
        $this->assertSame(0, Ticket::query()->count());
        // Tampered stamp.
        $this->post($link, array_merge($body, ['stamp' => 'garbage']))->assertRedirect($link);
        $this->assertSame(0, Ticket::query()->count());

        // Legitimate request, unknown requester then a directory requester: the responses are identical.
        $a = $this->post($link, $body);
        $b = $this->post($link, array_merge($body, ['email' => 'REAL@example.com', 'subject' => 'Another']));
        $this->assertSame($a->headers->get('Location'), $b->headers->get('Location'));
        $this->assertSame(2, Ticket::query()->count());
        $this->assertSame('self_service', Ticket::query()->first()->source);
        $linked = Ticket::query()->where('subject', 'Another')->firstOrFail();
        $this->assertNotNull($linked->requester_directory_user_id, 'silently linked to the directory person');
        $this->assertNull(Ticket::query()->where('subject', 'Cannot print')->value('requester_directory_user_id'));
        $follow = $this->get($link);
        $follow->assertSee('data-received', false)->assertDontSee('TKT-');

        // Validation does not leak either.
        $this->post($link, ['name' => '', 'email' => 'bad', 'subject' => '', 'description' => '', 'stamp' => $stamp])->assertSessionHasErrors();

        // Rotating kills the old link.
        $manager2 = $this->makeUser(['helpdesk.view', 'helpdesk.manage']);
        $this->actingAs($manager2)->post(route('admin.helpdesk.settings.self'), ['enabled' => '1', 'rotate' => '1']);
        $newLink = session('self_service_link');
        $this->assertNotEmpty($newLink);
        auth()->logout();
        $this->get($link)->assertNotFound();
        $this->get($newLink)->assertOk();
        // Disabling also closes it.
        $this->actingAs($manager2)->post(route('admin.helpdesk.settings.self'), []);
        auth()->logout();
        $this->get($newLink)->assertNotFound();
    }

    public function test_self_service_form_is_rate_limited(): void
    {
        Settings::put('helpdesk.self_service', ['enabled' => true, 'token_hash' => hash('sha256', 'rate'.str_repeat('x', 30)), 'token_hint' => 'rate...']);
        $url = '/helpdesk/request/rate'.str_repeat('x', 30);
        $codes = [];
        for ($i = 0; $i < 14; $i++) {
            $codes[] = $this->get($url)->getStatusCode();
        }
        $this->assertContains(429, $codes);
        $this->assertSame(200, $codes[0]);
    }

    public function test_attachments_are_private_and_type_checked(): void
    {
        $worker = $this->makeUser(['helpdesk.view', 'helpdesk.work']);
        $viewer = $this->makeUser(['helpdesk.view']);
        $nobody = $this->makeUser(['devices.read']);
        $t = $this->ticket();

        $this->actingAs($worker)->post(route('admin.helpdesk.attach', ['ticketId' => $t->id]), ['file' => UploadedFile::fake()->create('evil.html', 5, 'text/html')])->assertSessionHasErrors('file');
        $this->actingAs($worker)->post(route('admin.helpdesk.attach', ['ticketId' => $t->id]), ['file' => UploadedFile::fake()->createWithContent('notes.txt', 'hello log')])->assertRedirect();
        $att = $t->attachments()->firstOrFail();
        $this->assertStringEndsWith('.txt', $att->stored_name);
        $this->assertFileExists(storage_path('app/private/ticket-attachments/'.$att->stored_name));

        $r = $this->actingAs($viewer)->get(route('admin.helpdesk.attachment', ['ticketId' => $t->id, 'attachmentId' => $att->id]));
        $r->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment', $r->headers->get('Content-Disposition'));
        $this->actingAs($nobody)->get(route('admin.helpdesk.attachment', ['ticketId' => $t->id, 'attachmentId' => $att->id]))->assertForbidden();
        @unlink(storage_path('app/private/ticket-attachments/'.$att->stored_name));
    }

    public function test_knowledge_base_sanitises_and_links_to_tickets(): void
    {
        $r = app(KbRenderer::class)->render("# Fix\n\n<script>alert(1)</script>\n\n[bad](javascript:alert(1)) and [good](https://example.com)\n\n<img src=x onerror=alert(1)>");
        $this->assertStringNotContainsString('<script', $r);
        $this->assertStringNotContainsString('javascript:', $r);
        $this->assertStringNotContainsString('onerror', $r);
        $this->assertStringContainsString('https://example.com', $r);

        $kb = $this->makeUser(['helpdesk.view', 'kb.manage']);
        $viewer = $this->makeUser(['helpdesk.view']);
        $work = $this->makeUser(['helpdesk.view', 'helpdesk.work']);
        $this->actingAs($viewer)->get(route('admin.helpdesk.kb.create'))->assertForbidden();
        $this->actingAs($kb)->post(route('admin.helpdesk.kb.store'), ['title' => 'Reset printer', 'body_markdown' => "1. Turn off\n2. <script>x()</script>Turn on", 'status' => 'published'])->assertRedirect();
        $this->actingAs($kb)->post(route('admin.helpdesk.kb.store'), ['title' => 'Secret draft', 'body_markdown' => 'wip', 'status' => 'draft'])->assertRedirect();
        $article = KbArticle::query()->where('title', 'Reset printer')->firstOrFail();
        $draft = KbArticle::query()->where('title', 'Secret draft')->firstOrFail();

        $this->actingAs($viewer)->get(route('admin.helpdesk.kb.show', ['slug' => $article->slug]))->assertOk()->assertDontSee('<script>x()', false);
        $this->actingAs($viewer)->get(route('admin.helpdesk.kb.show', ['slug' => $draft->slug]))->assertNotFound();
        $this->actingAs($viewer)->get(route('admin.helpdesk.kb'))->assertOk()->assertDontSee('Secret draft');
        $this->actingAs($kb)->get(route('admin.helpdesk.kb'))->assertOk()->assertSee('Secret draft');

        $t = $this->ticket();
        $this->actingAs($work)->post(route('admin.helpdesk.article.link', ['ticketId' => $t->id]), ['article_id' => $article->id])->assertRedirect();
        $this->actingAs($work)->post(route('admin.helpdesk.article.link', ['ticketId' => $t->id]), ['article_id' => $draft->id])->assertNotFound();
        $this->actingAs($work)->get(route('admin.helpdesk.show', ['ticketId' => $t->id]))->assertOk()->assertSee('Reset printer');
    }

    public function test_device_linked_ticket_shows_health_actions_and_device_panel(): void
    {
        $device = $this->makeDevice(['hostname' => 'DESK-01', 'tags' => ['inventory' => ['device_identity' => ['model' => 'M1']]]]);
        $admin = $this->makeSuperAdmin();
        $t = $this->svc()->create(['subject' => 'Slow PC', 'device_id' => $device->id], $admin);
        $this->assertNotNull($t->asset_id, 'asset linked automatically through the device');

        $r = $this->actingAs($admin)->get(route('admin.helpdesk.show', ['ticketId' => $t->id]));
        $r->assertOk()->assertSee('DESK-01')->assertSee('Open device page')->assertSee('Workstation Protection');

        $this->actingAs($admin)->get(route('admin.devices.show', ['deviceId' => $device->id]))->assertOk()->assertSee('Slow PC')->assertSee('TKT-');
        $this->actingAs($admin)->get(route('admin.helpdesk.create', ['device' => $device->id]))->assertOk()->assertSee($device->id);
    }

    public function test_reports_compute_mttr_and_breaches_from_data(): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        app(SlaService::class)->save(['high' => ['resolve_minutes' => 60]]);
        $tech = $this->makeUser(['helpdesk.work']);
        $a = $this->ticket();
        $this->svc()->assign($a, $tech->id, null, $tech);
        Carbon::setTestNow('2026-12-01 08:30:00');
        $this->svc()->transition($a, 'resolved', $tech);
        $b = $this->ticket();
        $this->svc()->assign($b, $tech->id, null, $tech);
        Carbon::setTestNow('2026-12-01 10:30:00');
        $this->svc()->transition($b, 'resolved', $tech);
        $this->ticket(['priority' => 'low']);

        $s = app(HelpdeskReports::class)->summary(30);
        $this->assertSame(1, $s['open_total']);
        $this->assertSame(2, $s['resolved_in_period']);
        $this->assertEquals((30 + 120) / 2, $s['mttr_minutes']);
        $this->assertSame(1, $s['resolve_breaches']);
        $row = collect($s['by_technician'])->firstWhere('name', $tech->name);
        $this->assertSame(2, $row['resolved']);
        $this->assertSame('1.5 h', HelpdeskReports::duration(90));
        $this->assertSame('no data', HelpdeskReports::duration(null));

        $this->actingAs($this->makeUser(['helpdesk.view']))->get(route('admin.helpdesk.reports'))->assertOk()->assertSee('Mean time to resolve');
    }

    public function test_requester_directory_matching_and_sidebar_link(): void
    {
        $person = DirectoryUser::query()->create(['id' => (string) Str::uuid(), 'username' => 'kim', 'email' => 'kim@example.com', 'display_name' => 'Kim Teacher', 'state' => 'active', 'source' => 'local']);
        $worker = $this->makeUser(['helpdesk.view', 'helpdesk.work']);
        $this->actingAs($worker)->post(route('admin.helpdesk.store'), ['subject' => 'Needs monitor', 'type' => 'request', 'priority' => 'low', 'requester' => 'Kim Teacher'])->assertRedirect();
        $t = Ticket::query()->where('subject', 'Needs monitor')->firstOrFail();
        $this->assertSame($person->id, $t->requester_directory_user_id);
        $this->assertSame('kim@example.com', $t->requester_email);

        $this->actingAs($worker)->get(route('admin.helpdesk.index'))->assertOk()->assertSee('data-helpdesk-nav', false);
    }
}

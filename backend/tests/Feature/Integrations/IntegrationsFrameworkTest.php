<?php

namespace Tests\Feature\Integrations;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Connectors\Transport\SmtpGateway;
use App\Integrations\Connectors\Transport\SyslogTransport;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Outcome;
use App\Integrations\EventCatalog;
use App\Integrations\Support\SafeUrl;
use App\Models\ApprovalRequest;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceSecurityEvent;
use App\Models\IntegrationOutbox;
use App\Models\ProtectionEvent;
use App\Models\User;
use App\Services\Integrations\ConnectorManager;
use App\Services\Integrations\HealthMonitor;
use App\Services\Integrations\NotificationRouter;
use App\Services\Integrations\OutboxDispatcher;
use App\Services\AgentSecurity\AgentSecurityService;
use App\Services\Protection\ProtectionEventRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeConnector;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

class IntegrationsFrameworkTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakeConnector::reset();
        app(ConnectorRegistry::class)->register(FakeConnector::class);
    }

    protected function tearDown(): void
    {
        SafeUrl::useResolver(null);
        parent::tearDown();
    }

    private function manager(): ConnectorManager
    {
        return app(ConnectorManager::class);
    }

    private function fake(bool $enabled = true, array $input = []): ConnectorInstance
    {
        $instance = $this->manager()->create('fake', 'Fake one', $input + ['host' => 'h.example', 'token' => 'super-secret-token-123']);

        return $enabled ? $this->manager()->setEnabled($instance, true) : $instance;
    }

    private function device(): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC-'.Str::random(4), 'os_name' => 'Windows 11', 'agent_version' => '1.0', 'status' => 'online', 'tags' => []]);
    }

    // ---- secrets ---------------------------------------------------------------------------------

    public function test_secrets_are_encrypted_at_rest_hidden_from_serialisation_and_audit(): void
    {
        $instance = $this->fake(false);

        $raw = DB::table('connector_instances')->where('id', $instance->id)->first();
        $this->assertStringNotContainsString('super-secret-token-123', (string) $raw->secrets);
        $this->assertStringNotContainsString('super-secret-token-123', (string) $raw->config);
        $this->assertSame(['host' => 'h.example'], json_decode($raw->config, true));

        $this->assertStringNotContainsString('super-secret-token-123', json_encode($instance->fresh()->toArray()));
        $this->assertSame(['token' => true], $this->manager()->viewModel($instance->fresh())['secrets_set']);
        $this->assertStringNotContainsString('super-secret-token-123', json_encode($this->manager()->viewModel($instance->fresh())));

        $audit = DB::table('audit_logs')->where('entity_id', $instance->id)->get();
        $this->assertNotEmpty($audit);
        foreach ($audit as $row) {
            $this->assertStringNotContainsString('super-secret-token-123', json_encode($row));
        }
    }

    public function test_blank_secret_on_update_keeps_value_and_clear_removes_it(): void
    {
        $instance = $this->fake(false);
        $this->manager()->update($instance, 'Renamed', ['host' => 'h2.example', 'token' => '']);
        $this->assertSame('super-secret-token-123', $instance->fresh()->secrets['token']);
        $this->assertSame('h2.example', $instance->fresh()->config['host']);

        $this->manager()->update($instance->fresh(), 'Renamed', ['host' => 'h2.example', 'token' => 'new-token-456'], null);
        $this->assertSame('new-token-456', $instance->fresh()->secrets['token']);

        $this->expectException(ValidationException::class); // token is required, clearing it makes the config invalid
        $this->manager()->update($instance->fresh(), 'Renamed', ['host' => 'h2.example'], null, ['token']);
    }

    public function test_invalid_config_is_rejected_and_cannot_be_enabled_when_unconfigured(): void
    {
        try {
            $this->manager()->create('fake', 'Bad', ['host' => str_repeat('x', 80), 'port' => '99999', 'token' => 'abcdefgh']);
            $this->fail('Expected validation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('host', $e->errors());
            $this->assertArrayHasKey('port', $e->errors());
        }
        $this->assertSame(0, ConnectorInstance::query()->count());
    }

    // ---- health state machine --------------------------------------------------------------------

    public function test_health_states_and_circuit_breaker(): void
    {
        $instance = $this->fake(false);
        $this->assertSame('disabled', $instance->state);

        $instance = $this->manager()->setEnabled($instance, true);
        $this->assertSame('enabled', $instance->state);

        FakeConnector::$healths = [Health::failed('down'), Health::failed('down'), Health::failed('down')];
        $this->manager()->checkHealth($instance);
        $this->assertSame('degraded', $instance->fresh()->state);
        $this->assertSame('down', $instance->fresh()->last_error);
        $this->assertFalse($instance->fresh()->circuitOpen());

        $this->manager()->checkHealth($instance->fresh());
        $this->manager()->checkHealth($instance->fresh());
        $fresh = $instance->fresh();
        $this->assertSame(3, $fresh->consecutive_failures);
        $this->assertTrue($fresh->circuitOpen());
        $this->assertTrue($fresh->next_check_at->isFuture());

        // recovery closes the circuit
        FakeConnector::$healths = [Health::ok()];
        $this->manager()->checkHealth($fresh);
        $recovered = $instance->fresh();
        $this->assertSame('enabled', $recovered->state);
        $this->assertFalse($recovered->circuitOpen());
        $this->assertNull($recovered->last_error);

        $disabled = $this->manager()->setEnabled($recovered, false);
        $this->assertSame('disabled', $disabled->state);
    }

    public function test_backoff_grows_and_is_capped(): void
    {
        $this->assertSame(5, HealthMonitor::backoffMinutes(1));
        $this->assertSame(10, HealthMonitor::backoffMinutes(2));
        $this->assertSame(20, HealthMonitor::backoffMinutes(3));
        $this->assertSame(60, HealthMonitor::backoffMinutes(10));
    }

    public function test_due_probes_skip_disabled_and_not_yet_due_instances(): void
    {
        $due = $this->fake(true);
        $this->fake(false, []);
        $this->assertCount(1, app(HealthMonitor::class)->due()); // enabled, never probed
        $this->manager()->checkHealth($due);
        $this->assertCount(0, app(HealthMonitor::class)->due()); // next probe in 5 min
    }

    public function test_enable_disable_keeps_data_and_queued_items(): void
    {
        $instance = $this->fake(true);
        app(NotificationRouter::class)->setRoutes(EventCatalog::SECURITY_EVENT, [$instance->id]);
        app(NotificationRouter::class)->publish(EventCatalog::SECURITY_EVENT, 'critical', 'T', 'B', [], 'k1');
        $this->assertSame(1, IntegrationOutbox::query()->count());

        $this->manager()->setEnabled($instance, false);
        $this->assertSame(1, IntegrationOutbox::query()->count());
        $this->assertSame('super-secret-token-123', $instance->fresh()->secrets['token']);

        // disabled: nothing delivered, row untouched (no attempt burned)
        $stats = app(OutboxDispatcher::class)->deliverDue();
        $this->assertSame(1, $stats['skipped']);
        $this->assertSame(0, IntegrationOutbox::query()->first()->attempts);
        $this->assertCount(0, FakeConnector::$delivered);
    }

    // ---- outbox ----------------------------------------------------------------------------------

    public function test_outbox_delivers_and_is_idempotent_per_event_key(): void
    {
        $instance = $this->fake(true);
        $router = app(NotificationRouter::class);
        $router->setRoutes(EventCatalog::SECURITY_EVENT, [$instance->id]);

        $this->assertSame(1, $router->publish(EventCatalog::SECURITY_EVENT, 'critical', 'T', 'B', ['x' => 1], 'same-key'));
        $this->assertSame(0, $router->publish(EventCatalog::SECURITY_EVENT, 'critical', 'T', 'B', ['x' => 1], 'same-key'));

        $stats = app(OutboxDispatcher::class)->deliverDue();
        $this->assertSame(1, $stats['delivered']);
        $this->assertSame('delivered', IntegrationOutbox::query()->first()->status);
        $this->assertSame('super-secret-token-123', FakeConnector::$delivered[0]['token']);
        $this->assertSame('security.event', FakeConnector::$delivered[0]['event']->type);
        $this->assertStringNotContainsString('super-secret', json_encode(IntegrationOutbox::query()->first()->payload));
    }

    public function test_outbox_retries_with_backoff_then_dead_letters_and_can_be_retried(): void
    {
        $instance = $this->fake(true);
        app(NotificationRouter::class)->setRoutes(EventCatalog::SECURITY_EVENT, [$instance->id]);
        app(NotificationRouter::class)->publish(EventCatalog::SECURITY_EVENT, 'critical', 'T', 'B', [], 'k');
        $dispatcher = app(OutboxDispatcher::class);

        FakeConnector::$outcomes = [Outcome::failed('boom token super-secret-token-123')];
        $stats = $dispatcher->deliverDue();
        $this->assertSame(1, $stats['failed']);
        $row = IntegrationOutbox::query()->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertTrue($row->next_attempt_at->isFuture());
        $this->assertStringNotContainsString('super-secret-token-123', (string) $row->last_error); // scrubbed
        $this->assertSame('degraded', $instance->fresh()->state);

        // not due yet: nothing happens
        $this->assertSame(0, $dispatcher->deliverDue()['failed']);

        // exhaust attempts
        for ($i = 0; $i < OutboxDispatcher::MAX_ATTEMPTS - 1; $i++) {
            $instance->fresh()->forceFill(['circuit_open_until' => null])->save();
            IntegrationOutbox::query()->update(['next_attempt_at' => now()->subSecond()]);
            FakeConnector::$outcomes = [Outcome::failed('still down')];
            $dispatcher->deliverDue();
        }
        $row = IntegrationOutbox::query()->first();
        $this->assertSame('dead', $row->status);
        $this->assertNull($row->next_attempt_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'integration.outbox.dead', 'entity_id' => $row->id]);

        $dispatcher->retry($row);
        $instance->fresh()->forceFill(['circuit_open_until' => null])->save();
        $dispatcher->deliverDue();
        $this->assertSame('delivered', $row->fresh()->status);
    }

    public function test_non_retryable_failure_goes_straight_to_dead_letter(): void
    {
        $instance = $this->fake(true);
        app(NotificationRouter::class)->setRoutes(EventCatalog::SECURITY_EVENT, [$instance->id]);
        app(NotificationRouter::class)->publish(EventCatalog::SECURITY_EVENT, 'critical', 'T', 'B', [], 'k');
        FakeConnector::$outcomes = [Outcome::failed('HTTP 400', false)];
        $this->assertSame(1, app(OutboxDispatcher::class)->deliverDue()['dead']);
    }

    public function test_open_circuit_pauses_delivery_without_burning_attempts(): void
    {
        $instance = $this->fake(true);
        app(NotificationRouter::class)->setRoutes(EventCatalog::SECURITY_EVENT, [$instance->id]);
        app(NotificationRouter::class)->publish(EventCatalog::SECURITY_EVENT, 'critical', 'T', 'B', [], 'k');
        $instance->forceFill(['circuit_open_until' => now()->addMinutes(10), 'consecutive_failures' => 3, 'state' => 'degraded'])->save();

        $stats = app(OutboxDispatcher::class)->deliverDue();
        $this->assertSame(1, $stats['skipped']);
        $this->assertSame(0, IntegrationOutbox::query()->first()->attempts);
    }

    // ---- routing + domain events -----------------------------------------------------------------

    public function test_events_only_reach_connectors_routed_for_that_type_and_enabled(): void
    {
        $a = $this->fake(true);
        $b = $this->manager()->setEnabled($this->manager()->create('fake', 'B', ['host' => 'b.example', 'token' => 'tokentoken']), true);
        $off = $this->manager()->create('fake', 'Off', ['host' => 'o.example', 'token' => 'tokentoken']);
        $router = app(NotificationRouter::class);
        $router->setRoutes(EventCatalog::PROTECTION_ALERT, [$a->id, $off->id]);
        $router->setRoutes(EventCatalog::SECURITY_EVENT, [$b->id]);

        $router->publish(EventCatalog::PROTECTION_ALERT, 'critical', 'T', 'B', [], 'p1');
        $this->assertSame(1, IntegrationOutbox::query()->count());
        $this->assertSame($a->id, IntegrationOutbox::query()->first()->connector_instance_id);

        $router->setRoutes(EventCatalog::PROTECTION_ALERT, []);
        $this->assertFalse($router->hasRoutes(EventCatalog::PROTECTION_ALERT));
    }

    public function test_three_domain_events_write_outbox_rows_in_their_own_transaction(): void
    {
        $instance = $this->fake(true);
        $router = app(NotificationRouter::class);
        foreach (array_keys(EventCatalog::all()) as $type) {
            $router->setRoutes($type, [$instance->id]);
        }
        $device = $this->device();

        // 1. protection alert (critical) - info events are not routed
        app(ProtectionEventRecorder::class)->record($device, 'boot_configuration_tampered', 'critical', 'Boot config changed');
        app(ProtectionEventRecorder::class)->record($device, 'status_report', 'info', 'fine');
        $this->assertSame(1, IntegrationOutbox::query()->where('event_type', EventCatalog::PROTECTION_ALERT)->count());

        // 2. security event (checkin_missed, warning)
        app(AgentSecurityService::class)->recordEvent($device, 'checkin_missed', 'No check-in for 30 minutes', now(), 'server');
        $row = IntegrationOutbox::query()->where('event_type', EventCatalog::SECURITY_EVENT)->first();
        $this->assertNotNull($row);
        $this->assertSame($device->hostname, $row->payload['data']['device']);

        // 3. approval request
        ApprovalRequest::query()->create([
            'id' => (string) Str::uuid(), 'request_type' => 'protection_batch', 'request_ref_id' => (string) Str::uuid(), 'risk_level' => 'critical',
            'reason' => 'Uninstall requested', 'required_role' => 'protection.manage', 'status' => 'pending', 'expires_at' => now()->addDay(),
        ]);
        $this->assertSame(1, IntegrationOutbox::query()->where('event_type', EventCatalog::APPROVAL_REQUESTED)->count());

        // Rolled back domain event => no outbox row (same transaction).
        $before = IntegrationOutbox::query()->count();
        try {
            DB::transaction(function () use ($device): void {
                app(AgentSecurityService::class)->recordEvent($device, 'checkin_missed_24h', 'rolled back', now(), 'server');
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame($before, IntegrationOutbox::query()->count());
    }

    public function test_domain_events_do_nothing_and_never_fail_when_no_integration_is_configured(): void
    {
        $device = $this->device();
        app(AgentSecurityService::class)->recordEvent($device, 'checkin_missed', 'x', now(), 'server');
        $this->assertSame(1, DeviceSecurityEvent::query()->count());
        $this->assertSame(0, IntegrationOutbox::query()->count());
        $this->assertSame(0, ProtectionEvent::query()->count());
    }

    // ---- connectors with fakes -------------------------------------------------------------------

    public function test_webhook_signs_body_pins_address_and_never_follows_private_targets(): void
    {
        SafeUrl::useResolver(fn (string $host) => $host === 'hooks.example.org' ? ['93.184.216.34'] : ['10.0.0.9']);
        Http::fake(['*' => Http::response('ok', 200)]);

        $instance = $this->manager()->create('webhook', 'Hook', ['url' => 'https://hooks.example.org/dms', 'signing_secret' => 'a-long-signing-secret']);
        $instance = $this->manager()->setEnabled($instance, true);
        $outcome = $this->manager()->test($instance);
        $this->assertTrue($outcome->ok, (string) $outcome->message);

        Http::assertSent(function ($request) {
            $ts = $request->header('X-DMS-Timestamp')[0] ?? '';
            $sig = $request->header('X-DMS-Signature')[0] ?? '';

            return $request->url() === 'https://hooks.example.org/dms'
                && $sig === 'sha256='.hash_hmac('sha256', $ts.'.'.$request->body(), 'a-long-signing-secret')
                && ($request->header('X-DMS-Event')[0] ?? '') === 'integration.test';
        });

        $internal = $this->manager()->create('webhook', 'Internal', ['url' => 'https://internal.example/x']);
        $blocked = $this->manager()->test($internal);
        $this->assertFalse($blocked->ok);
        $this->assertFalse($blocked->retryable);
        $this->assertStringContainsString('Private network', (string) $blocked->message);
    }

    public function test_webhook_4xx_is_dead_letter_and_5xx_is_retried(): void
    {
        SafeUrl::useResolver(fn () => ['93.184.216.34']);
        $instance = $this->manager()->setEnabled($this->manager()->create('webhook', 'Hook', ['url' => 'https://hooks.example.org/dms']), true);
        $router = app(NotificationRouter::class);
        $router->setRoutes(EventCatalog::SECURITY_EVENT, [$instance->id]);
        $router->publish(EventCatalog::SECURITY_EVENT, 'critical', 'T', 'B', [], 'a');
        Http::fake(['*' => Http::sequence()->push('', 503)->push('', 404)]);

        $d = app(OutboxDispatcher::class);
        $this->assertSame(1, $d->deliverDue()['failed']);
        IntegrationOutbox::query()->update(['next_attempt_at' => now()->subSecond()]);
        $instance->fresh()->forceFill(['circuit_open_until' => null])->save();
        $this->assertSame(1, $d->deliverDue()['dead']);
    }

    public function test_smtp_connector_uses_gateway_and_reports_failure(): void
    {
        $gateway = new class implements SmtpGateway {
            public array $sent = [];
            public bool $fail = false;
            public function ping(array $settings): void { if ($this->fail) { throw new \RuntimeException('refused'); } }
            public function send(array $settings, array $recipients, string $subject, string $body, ?string $html = null): void
            {
                if ($this->fail) { throw new \RuntimeException('refused'); }
                $this->sent[] = compact('settings', 'recipients', 'subject', 'body', 'html');
            }
        };
        $this->app->instance(SmtpGateway::class, $gateway);

        $instance = $this->manager()->create('smtp', 'Mail', [
            'host' => 'mail.example.org', 'port' => '587', 'encryption' => 'starttls', 'username' => 'u', 'password' => 'smtp-pass-1',
            'from_address' => 'dms@example.org', 'recipients' => 'a@example.org, b@example.org',
        ]);
        $this->assertTrue($this->manager()->test($instance)->ok);
        $this->assertSame(['a@example.org', 'b@example.org'], $gateway->sent[0]['recipients']);
        $this->assertSame('smtp-pass-1', $gateway->sent[0]['settings']['password']);
        $this->assertStringContainsString('DMS test message', $gateway->sent[0]['subject']);

        $gateway->fail = true;
        $this->assertFalse($this->manager()->checkHealth($instance->fresh())->ok);
        $result = $this->manager()->test($instance->fresh());
        $this->assertFalse($result->ok);
    }

    public function test_syslog_connector_frames_messages_per_protocol(): void
    {
        $transport = new class implements SyslogTransport {
            public array $frames = [];
            public function probe(string $protocol, string $host, int $port, bool $verifyPeer): void {}
            public function send(string $protocol, string $host, int $port, string $frame, bool $verifyPeer): void
            {
                $this->frames[] = [$protocol, $host, $port, $frame];
            }
        };
        $this->app->instance(SyslogTransport::class, $transport);

        $udp = $this->manager()->create('syslog', 'SIEM udp', ['host' => 'siem.example.org', 'port' => '514', 'protocol' => 'udp', 'facility' => '16', 'app_name' => 'dms']);
        $tcp = $this->manager()->create('syslog', 'SIEM tcp', ['host' => 'siem.example.org', 'port' => '6514', 'protocol' => 'tls', 'facility' => '16', 'app_name' => 'dms', 'tls_verify' => '1']);
        $this->assertTrue($this->manager()->test($udp)->ok);
        $this->assertTrue($this->manager()->test($tcp)->ok);

        $this->assertStringStartsWith('<134>1 ', $transport->frames[0][3]);   // 16*8 + info(6)
        [$len, $rest] = explode(' ', $transport->frames[1][3], 2);
        $this->assertSame((int) $len, strlen($rest));                          // RFC 6587 octet counting
        $this->assertSame('tls', $transport->frames[1][0]);
    }

    public function test_registry_discovers_builtin_connectors(): void
    {
        $ids = array_keys(app(ConnectorRegistry::class)->manifests());
        $this->assertContains('smtp', $ids);
        $this->assertContains('webhook', $ids);
        $this->assertContains('syslog', $ids);
        foreach (app(ConnectorRegistry::class)->manifests() as $m) {
            $this->assertNotSame('', $m->description);
            $this->assertNotEmpty($m->capabilities);
        }
    }

    // ---- pages -----------------------------------------------------------------------------------

    public function test_integrations_pages_render_and_enforce_permissions(): void
    {
        $this->get(route('admin.integrations.index'))->assertRedirect(); // guest

        $plain = $this->grantTenantPermissions(User::factory()->create(), ['devices.read']);
        $this->actingAs($plain)->get(route('admin.integrations.index'))->assertForbidden();

        $admin = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($admin)->get(route('admin.integrations.index'))->assertOk()->assertSee('Email (SMTP)')->assertSee('Notification routing')->assertSee('Delivery log');
        $this->actingAs($admin)->get(route('admin.integrations.create', 'webhook'))->assertOk()->assertSee('Webhook URL')->assertSee('Signing secret');
        $this->actingAs($admin)->get(route('admin.integrations.create', 'nope'))->assertNotFound();
    }

    public function test_page_flow_create_never_echoes_secret_enable_route_and_audit(): void
    {
        $admin = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($admin);

        $this->post(route('admin.integrations.store', 'fake'), ['name' => 'Page fake', 'config' => ['host' => 'p.example', 'token' => 'page-secret-777']])->assertRedirect(route('admin.integrations.index'));
        $instance = ConnectorInstance::query()->firstOrFail();
        $this->assertFalse($instance->enabled);

        $this->get(route('admin.integrations.edit', $instance->id))->assertOk()->assertDontSee('page-secret-777')->assertSee('Saved - leave blank to keep');
        $this->get(route('admin.integrations.index'))->assertOk()->assertDontSee('page-secret-777')->assertSee('Page fake');

        // Switched on only after a passing test (GUI test: a broken SSO provider could be enabled).
        $this->post(route('admin.integrations.enable', $instance->id))->assertSessionHasErrors('enable');
        FakeConnector::$outcomes = [Outcome::failed('relay said no')];
        $this->post(route('admin.integrations.test', $instance->id))->assertSessionHasErrors('test');
        $this->post(route('admin.integrations.enable', $instance->id))->assertSessionHasErrors('enable');
        $this->assertFalse($instance->fresh()->enabled);

        $this->post(route('admin.integrations.test', $instance->id))->assertRedirect();
        $this->post(route('admin.integrations.enable', $instance->id))->assertRedirect();
        $this->assertSame('enabled', $instance->fresh()->state);

        $this->post(route('admin.integrations.routing'), ['routes' => [EventCatalog::APPROVAL_REQUESTED => [$instance->id]]])->assertRedirect();
        $this->assertDatabaseHas('integration_routes', ['event_type' => 'approval.requested', 'connector_instance_id' => $instance->id]);

        FakeConnector::$outcomes = [Outcome::failed('relay said no')];
        $this->post(route('admin.integrations.test', $instance->id))->assertRedirect()->assertSessionHasErrors('test');
        $this->get(route('admin.integrations.index'))->assertSee('relay said no');

        $this->post(route('admin.integrations.delete', $instance->id))->assertSessionHasErrors('delete'); // must disable first
        $this->post(route('admin.integrations.disable', $instance->id))->assertRedirect();
        $this->post(route('admin.integrations.delete', $instance->id))->assertRedirect();
        $this->assertSame(0, ConnectorInstance::query()->count());

        foreach (['integration.created', 'integration.tested', 'integration.enabled', 'integration.routing.updated', 'integration.disabled', 'integration.deleted'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action]);
        }
        foreach (DB::table('audit_logs')->get() as $row) {
            $this->assertStringNotContainsString('page-secret-777', json_encode($row));
        }
    }

    public function test_validation_errors_show_on_the_form_page(): void
    {
        $admin = $this->grantSuperAdmin(User::factory()->create());
        $this->actingAs($admin)->from(route('admin.integrations.create', 'webhook'))
            ->post(route('admin.integrations.store', 'webhook'), ['name' => 'X', 'config' => ['url' => 'http://insecure.example']])
            ->assertRedirect(route('admin.integrations.create', 'webhook'))->assertSessionHasErrors('url');
    }

    public function test_organization_settings_view_edit_permissions_and_audit(): void
    {
        $manager = $this->grantTenantPermissions(User::factory()->create(), ['settings.manage']);
        $this->actingAs($manager)->get(route('admin.settings.organization'))->assertOk()->assertSee('needs the platform administrator permission');
        $this->actingAs($manager)->post(route('admin.settings.organization.update'), ['org_name' => 'Nope'])->assertForbidden();

        $admin = $this->grantSuperAdmin(User::factory()->create());
        $platform = \App\Models\Permission::query()->firstOrCreate(['slug' => 'platform.admin'], ['name' => 'platform.admin']);
        \App\Models\Role::query()->where('slug', 'super-admin')->first()->permissions()->syncWithoutDetaching([$platform->id]);
        $this->actingAs($admin)->post(route('admin.settings.organization.update'), [
            'org_name' => 'Riverside School', 'org_support_contact' => 'help@riverside.example', 'org_timezone' => 'Africa/Lagos', 'org_locale' => 'en',
            'preset_dns_primary' => '192.0.2.53', 'preset_gateway' => '192.0.2.1',
        ])->assertRedirect(route('admin.settings.organization'));

        $settings = app(\App\Services\Settings\SettingsService::class);
        $this->assertSame('Riverside School', $settings->get('org.name'));
        $this->assertSame('Africa/Lagos', $settings->get('org.timezone'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.organization.updated']);
        $this->actingAs($admin)->get(route('admin.settings.organization'))->assertOk()->assertSee('Riverside School')->assertSee('192.0.2.53');

        $this->actingAs($admin)->post(route('admin.settings.organization.update'), ['org_timezone' => 'Mars/Base'])->assertSessionHasErrors('org_timezone');
        $this->actingAs($admin)->post(route('admin.settings.organization.update'), ['preset_gateway' => 'not-an-ip'])->assertSessionHasErrors('preset_gateway');
    }
}

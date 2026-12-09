<?php

namespace Tests\Feature\Printing;

use App\Integrations\Connectors\PaperCut\PaperCutApi;
use App\Integrations\ConnectorRegistry;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Support\SafeUrl;
use App\Models\ConnectorInstance;
use App\Services\Integrations\ConnectorManager;
use App\Services\Printing\PaperCutStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class PaperCutConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'xr-token-SECRET-1';
    private const KEY = 'health-key-SECRET-2';

    protected function setUp(): void
    {
        parent::setUp();
        SafeUrl::useResolver(fn (string $host): array => ['10.1.1.10']);
    }

    protected function tearDown(): void
    {
        SafeUrl::useResolver(null);
        parent::tearDown();
    }

    /** @param array<string,mixed> $config */
    private function ctx(array $config = [], array $secrets = ['xmlrpc_token' => self::TOKEN, 'health_key' => self::KEY]): ConnectorContext
    {
        return new ConnectorContext('i1', null, $config + ['server_host' => 'pc.example.org', 'api_port' => 9192, 'allow_private_network' => true, 'licence_confirmed' => true], $secrets);
    }

    private function makeInstance(): ConnectorInstance
    {
        $i = new ConnectorInstance(['connector' => 'papercut', 'name' => 'PaperCut', 'config' => ['server_host' => 'pc.example.org', 'allow_private_network' => true, 'licence_confirmed' => true], 'secrets' => ['xmlrpc_token' => self::TOKEN, 'health_key' => self::KEY], 'enabled' => true, 'scope' => 'platform']);
        $i->state = ConnectorInstance::STATE_ENABLED;
        $i->save();

        return $i;
    }

    private static function xml(string $valueXml): string
    {
        return '<?xml version="1.0"?><methodResponse><params><param><value>'.$valueXml.'</value></param></params></methodResponse>';
    }

    public function test_manifest_has_secret_fields_and_requires_licence(): void
    {
        $m = app(ConnectorRegistry::class)->manifest('papercut');
        $this->assertSame(['xmlrpc_token', 'health_key'], $m->secretFields());
        $this->assertContains('licence_confirmed', $m->requiredFields());
        $errors = (new \App\Integrations\Support\SchemaValidator)->validate($m->schema, ['server_host' => 'pc.example.org', 'licence_confirmed' => false]);
        $this->assertArrayHasKey('licence_confirmed', $errors);
        $this->assertSame([], (new \App\Integrations\Support\SchemaValidator)->validate($m->schema, ['server_host' => 'pc.example.org', 'licence_confirmed' => true]));
    }

    public function test_second_papercut_instance_is_refused(): void
    {
        $manager = app(ConnectorManager::class);
        $input = ['server_host' => 'pc.example.org', 'licence_confirmed' => '1'];
        $manager->create('papercut', 'One', $input);
        $this->expectException(ValidationException::class);
        $manager->create('papercut', 'Two', $input);
    }

    public function test_health_uses_header_key_and_body_token_never_url(): void
    {
        Http::fake([
            '*/api/health/application-server/status' => Http::response(['status' => 'ok'], 200),
            '*/rpc/api/xmlrpc' => Http::response(self::xml('<int>42</int>'), 200),
        ]);
        $health = app(ConnectorManager::class)->checkHealth($this->makeInstance());
        $this->assertTrue($health->ok, (string) $health->message);
        $this->assertStringContainsString('42', (string) $health->message);
        Http::assertSent(function (Request $r) {
            $this->assertStringNotContainsString(self::TOKEN, $r->url());
            $this->assertStringNotContainsString(self::KEY, $r->url());
            if (str_contains($r->url(), '/api/health/')) {
                return $r->hasHeader('Authorization', self::KEY);
            }

            return str_contains($r->body(), self::TOKEN) && str_contains($r->body(), 'api.getTotalUsers') && ! $r->hasHeader('Authorization');
        });
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://pc.example.org:9192/'));
    }

    public function test_errors_never_contain_secrets(): void
    {
        Http::fake(['*' => Http::response('boom '.self::TOKEN.' '.self::KEY, 500)]);
        $i = $this->makeInstance();
        $health = app(ConnectorManager::class)->checkHealth($i);
        $this->assertFalse($health->ok);
        $this->assertStringNotContainsString(self::TOKEN, (string) $health->message);
        $this->assertStringNotContainsString(self::KEY, (string) $health->message);
        $s = app(PaperCutStatus::class)->refresh($i);
        $this->assertFalse($s['ok']);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($s));
        $this->assertStringNotContainsString(self::KEY, json_encode($s));
    }

    public function test_redirect_is_refused(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://evil.example.org/'])]);
        $this->expectExceptionMessage('redirect');
        (new PaperCutApi)->call($this->ctx(), 'api.getTotalUsers');
    }

    public function test_doctype_is_refused(): void
    {
        Http::fake(['*' => Http::response('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]><methodResponse><params><param><value><string>&a;</string></value></param></params></methodResponse>', 200)]);
        $this->expectExceptionMessage('DOCTYPE');
        (new PaperCutApi)->call($this->ctx(), 'api.getTotalUsers');
    }

    public function test_private_address_refused_when_not_allowed(): void
    {
        Http::fake();
        try {
            (new PaperCutApi)->call($this->ctx(['allow_private_network' => false]), 'api.getTotalUsers');
            $this->fail('expected refusal');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Private network', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_non_https_host_value_is_refused(): void
    {
        Http::fake();
        $this->expectException(RuntimeException::class);
        (new PaperCutApi)->call($this->ctx(['server_host' => 'http://pc.example.org']), 'api.getTotalUsers');
    }

    public function test_method_allowlist_is_enforced(): void
    {
        Http::fake();
        foreach (['api.addNewUser', 'api.setUserProperty', 'system.listMethods'] as $m) {
            try {
                (new PaperCutApi)->call($this->ctx(), $m);
                $this->fail($m);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('not allowed', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('not allowed');
        (new PaperCutApi)->health($this->ctx(), '/api/health/other');
    }

    public function test_xml_fault_is_handled(): void
    {
        Http::fake(['*' => Http::response('<?xml version="1.0"?><methodResponse><fault><value><struct><member><name>faultCode</name><value><int>1</int></value></member><member><name>faultString</name><value><string>Bad token</string></value></member></struct></value></fault></methodResponse>', 200)]);
        $this->expectExceptionMessage('Bad token');
        (new PaperCutApi)->call($this->ctx(), 'api.getTotalUsers');
    }

    public function test_decoder_handles_types(): void
    {
        $this->assertSame(true, PaperCutApi::decodeResponse(self::xml('<boolean>1</boolean>')));
        $this->assertSame(7, PaperCutApi::decodeResponse(self::xml('<i4>7</i4>')));
        $this->assertSame('x', PaperCutApi::decodeResponse(self::xml('<string>x</string>')));
        $this->assertSame([1, 'a'], PaperCutApi::decodeResponse(self::xml('<array><data><value><int>1</int></value><value>a</value></data></array>')));
        $this->assertSame(['k' => 3], PaperCutApi::decodeResponse(self::xml('<struct><member><name>k</name><value><int>3</int></value></member></struct>')));
    }

    public function test_request_encoder_escapes(): void
    {
        $x = PaperCutApi::encodeCall('api.isUserExists', ['t<&>', 5]);
        $this->assertStringContainsString('t&lt;&amp;&gt;', $x);
        $this->assertStringContainsString('<int>5</int>', $x);
    }

    public function test_status_refresh_caches_and_username_check(): void
    {
        Http::fake([
            '*/api/health/application-server/status' => Http::response(['status' => 'ok'], 200),
            '*/api/health/printers' => Http::response(['printers' => ['total' => 5, 'inError' => 1]], 200),
            '*/rpc/api/xmlrpc' => function (Request $r) {
                return str_contains($r->body(), 'isUserExists') ? Http::response(self::xml('<boolean>1</boolean>'), 200) : Http::response(self::xml('<int>9</int>'), 200);
            },
        ]);
        $i = $this->makeInstance();
        $svc = app(PaperCutStatus::class);
        $s = $svc->refresh($i);
        $this->assertTrue($s['ok']);
        $this->assertSame([9, 5, 1], [$s['total_users'], $s['printers_total'], $s['printers_in_error']]);
        $this->assertSame($s, $svc->get($i->tenant_id));
        $this->assertTrue($svc->usernameCheck('alice', $i));
        $this->assertFalse($svc->usernameCheck('bad name;', $i));
    }
}

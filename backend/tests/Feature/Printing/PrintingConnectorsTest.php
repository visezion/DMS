<?php

namespace Tests\Feature\Printing;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Connectors\CupsConnector;
use App\Integrations\Connectors\SmbPrintServerConnector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Support\SafeUrl;
use App\Integrations\Support\SchemaValidator;
use App\Services\Integrations\ConnectorManager;
use App\Services\Printing\Server\PrintServerSsh;
use App\Services\Printing\Server\TcpProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The cups and smb_print_server connectors: manifests, secrets, validation, health. */
class PrintingConnectorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Discovery globs the registry's own directory; registering explicitly keeps the test independent of where the code is checked out.
        $registry = app(ConnectorRegistry::class);
        $registry->register(CupsConnector::class);
        $registry->register(SmbPrintServerConnector::class);
    }

    protected function tearDown(): void
    {
        SafeUrl::useResolver(null);
        TcpProbe::useConnector(null);
        parent::tearDown();
    }

    private function ctx(array $config, array $secrets = []): ConnectorContext
    {
        return new ConnectorContext('id', null, $config, $secrets);
    }

    public function test_both_connectors_are_registered_with_the_ssh_block(): void
    {
        $registry = app(ConnectorRegistry::class);
        foreach (['cups', 'smb_print_server'] as $id) {
            $m = $registry->manifest($id);
            $this->assertSame($id, $m->id);
            $this->assertTrue($m->can('print_server'));
            $props = $m->schema['properties'];
            foreach (array_keys(PrintServerSsh::schemaFields()) as $field) {
                $this->assertArrayHasKey($field, $props, "$id has $field");
            }
            $this->assertSame(['host'], $m->requiredFields());
            $this->assertFalse($m->schema['additionalProperties']);
        }
    }

    public function test_only_the_ssh_key_and_passphrase_are_secret(): void
    {
        $this->assertSame(['ssh_private_key', 'ssh_private_key_passphrase'], PrintServerSsh::secretFields());
        $this->assertSame(['ssh_private_key', 'ssh_private_key_passphrase'], CupsConnector::manifest()->secretFields());
        // The SMB print server also has the optional account password for listing shared printers.
        $this->assertSame(['smb_password', 'ssh_private_key', 'ssh_private_key_passphrase'], SmbPrintServerConnector::manifest()->secretFields());
    }

    public function test_manifest_defaults_match_the_contract(): void
    {
        $c = CupsConnector::manifest()->schema['properties'];
        $this->assertSame(631, $c['ipp_port']['default']);
        $this->assertTrue($c['use_tls']['default']);
        $this->assertTrue($c['allow_private_network']['default']);
        $this->assertFalse($c['ssh_enabled']['default']);
        $this->assertSame(22, $c['ssh_port']['default']);
        $s = SmbPrintServerConnector::manifest()->schema['properties'];
        $this->assertTrue($s['cups_backend']['default']);
        $this->assertTrue($s['allow_private_network']['default']);
    }

    public function test_config_validation_refuses_bad_values(): void
    {
        $schema = CupsConnector::manifest()->schema;
        $validator = new SchemaValidator;
        $this->assertSame([], $validator->validate($schema, ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true, 'ssh_enabled' => false]));
        foreach ([
            ['host' => 'u@evil'], ['host' => 'a b'], ['host' => ''], ['host' => 'h', 'ipp_port' => 0], ['host' => 'h', 'ipp_port' => 70000], ['host' => 'h', 'unknown' => 1],
            ['host' => 'h', 'ssh_port' => 0], ['host' => 'h', 'ssh_user' => 'Root User'], ['host' => 'h', 'ssh_host' => 'a b'],
        ] as $bad) {
            $this->assertNotSame([], $validator->validate($schema, $bad), json_encode($bad));
        }
    }

    public function test_manager_stores_the_ssh_key_encrypted_and_never_in_the_view(): void
    {
        $manager = app(ConnectorManager::class);
        $instance = $manager->create('cups', 'CUPS', ['host' => 'print.example.org', 'ssh_enabled' => true, 'ssh_user' => 'dms-print', 'ssh_host_key_sha256' => str_repeat('a', 64), 'ssh_private_key' => 'PRIVATE-KEY-MATERIAL-1234']);
        $this->assertSame('PRIVATE-KEY-MATERIAL-1234', $instance->fresh()->secrets['ssh_private_key']);
        $this->assertArrayNotHasKey('ssh_private_key', (array) $instance->fresh()->config);
        $raw = (string) DB::table('connector_instances')->where('id', $instance->id)->value('secrets');
        $this->assertStringNotContainsString('PRIVATE-KEY-MATERIAL', $raw);
        $view = $manager->viewModel($instance->fresh());
        $this->assertTrue($view['secrets_set']['ssh_private_key']);
        $this->assertStringNotContainsString('PRIVATE-KEY-MATERIAL', json_encode($view));
        $this->assertStringNotContainsString('PRIVATE-KEY-MATERIAL', json_encode($instance->fresh()->toArray()));
    }

    public function test_cups_health_reaches_the_ipp_port_after_the_ssrf_checks(): void
    {
        SafeUrl::useResolver(fn (string $h) => ['10.0.0.9']);
        $seen = [];
        TcpProbe::useConnector(function (string $ip, int $port, float $t) use (&$seen) {
            $seen[] = [$ip, $port];

            return true;
        });
        $c = new CupsConnector;
        $this->assertTrue($c->health($this->ctx(['host' => 'print.example.org', 'ipp_port' => 8631]))->ok);
        $this->assertSame([['10.0.0.9', 8631]], $seen);
        $this->assertTrue($c->test($this->ctx(['host' => 'print.example.org']))->ok);

        // Private addresses are refused when not allowed, and nothing is connected.
        $seen = [];
        $this->assertFalse($c->health($this->ctx(['host' => 'print.example.org', 'allow_private_network' => false]))->ok);
        $this->assertSame([], $seen);

        // Loopback and metadata addresses are always refused.
        foreach (['127.0.0.1', '169.254.169.254'] as $ip) {
            SafeUrl::useResolver(fn () => [$ip]);
            $this->assertFalse($c->health($this->ctx(['host' => 'print.example.org']))->ok, $ip);
        }
        $this->assertSame([], $seen);

        // Unreachable, and an invalid host is refused before any lookup.
        SafeUrl::useResolver(fn () => ['10.0.0.9']);
        TcpProbe::useConnector(fn () => false);
        $this->assertFalse($c->health($this->ctx(['host' => 'print.example.org']))->ok);
        $this->assertFalse($c->test($this->ctx(['host' => 'print.example.org']))->ok);
        $this->assertFalse($c->health($this->ctx(['host' => 'u@evil']))->ok);
    }

    public function test_ssh_enabled_without_pin_user_or_key_is_reported(): void
    {
        SafeUrl::useResolver(fn () => ['10.0.0.9']);
        TcpProbe::useConnector(fn () => true);
        $cups = new CupsConnector;
        $base = ['host' => 'print.example.org', 'ssh_enabled' => true];
        $this->assertFalse($cups->health($this->ctx($base))->ok);
        $this->assertStringContainsString('SSH user', (string) $cups->health($this->ctx($base))->message);
        $this->assertStringContainsString('fingerprint', (string) $cups->health($this->ctx($base + ['ssh_user' => 'dms']))->message);
        $this->assertStringContainsString('private key', (string) $cups->health($this->ctx($base + ['ssh_user' => 'dms', 'ssh_host_key_sha256' => 'SHA256:x']))->message);
        $this->assertTrue($cups->health($this->ctx($base + ['ssh_user' => 'dms', 'ssh_host_key_sha256' => 'SHA256:x'], ['ssh_private_key' => 'k']))->ok);
        $this->assertSame([], PrintServerSsh::problems($this->ctx(['host' => 'h'])));
        $this->assertSame('print.example.org', PrintServerSsh::host($this->ctx(['host' => 'print.example.org'])));
        $this->assertSame('ssh.example.org', PrintServerSsh::host($this->ctx(['host' => 'print.example.org', 'ssh_host' => 'ssh.example.org'])));
        $this->assertSame(22, PrintServerSsh::port($this->ctx([])));
        $this->assertSame(2222, PrintServerSsh::port($this->ctx(['ssh_port' => 2222])));
    }

    public function test_smb_health_uses_port_445_and_refuses_ssh_on_a_windows_server(): void
    {
        SafeUrl::useResolver(fn () => ['10.0.0.9']);
        $seen = [];
        TcpProbe::useConnector(function (string $ip, int $port) use (&$seen) {
            $seen[] = $port;

            return true;
        });
        $smb = new SmbPrintServerConnector;
        $this->assertTrue($smb->health($this->ctx(['host' => 'print.example.org']))->ok);
        $this->assertSame([445], $seen);
        $this->assertFalse($smb->health($this->ctx(['host' => 'print.example.org', 'cups_backend' => false, 'ssh_enabled' => true]))->ok);
        $this->assertTrue($smb->health($this->ctx(['host' => 'print.example.org', 'cups_backend' => false]))->ok);
    }
}

<?php

namespace Tests\Unit\Integrations;

use App\Integrations\Connectors\SmtpConnector;
use App\Integrations\Connectors\SyslogConnector;
use App\Integrations\Connectors\WebhookConnector;
use App\Integrations\Support\SafeUrl;
use App\Integrations\Support\SchemaValidator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SchemaAndSafeUrlTest extends TestCase
{
    protected function tearDown(): void
    {
        SafeUrl::useResolver(null);
        parent::tearDown();
    }

    public function test_schema_validation_reports_required_types_ranges_enums_and_unknown_fields(): void
    {
        $schema = SmtpConnector::manifest()->schema;
        $v = new SchemaValidator();

        $errors = $v->validate($schema, ['host' => 'not a host!', 'port' => 70000, 'encryption' => 'rot13', 'from_address' => 'nope', 'bogus' => 1]);
        $this->assertArrayHasKey('host', $errors);
        $this->assertArrayHasKey('port', $errors);
        $this->assertArrayHasKey('encryption', $errors);
        $this->assertArrayHasKey('from_address', $errors);
        $this->assertArrayHasKey('recipients', $errors); // required, missing
        $this->assertSame('Unknown field.', $errors['bogus']);

        $ok = ['host' => 'mail.example.org', 'port' => 587, 'encryption' => 'starttls', 'from_address' => 'dms@example.org', 'recipients' => 'a@example.org'];
        $this->assertSame([], $v->validate($schema, $ok));
    }

    public function test_coerce_casts_form_strings_and_keeps_only_declared_fields(): void
    {
        $v = new SchemaValidator();
        $out = $v->coerce(WebhookConnector::manifest()->schema, ['url' => ' https://x.example/hook ', 'timeout_seconds' => '15', 'evil' => 'x']);
        $this->assertSame('https://x.example/hook', $out['url']);
        $this->assertSame(15, $out['timeout_seconds']);
        $this->assertFalse($out['allow_private_network']); // unchecked checkbox
        $this->assertArrayNotHasKey('evil', $out);
        $this->assertSame([], $v->validate(WebhookConnector::manifest()->schema, $out));
    }

    public function test_webhook_url_must_be_https(): void
    {
        $errors = (new SchemaValidator())->validate(WebhookConnector::manifest()->schema, ['url' => 'http://hooks.example.org/x']);
        $this->assertArrayHasKey('url', $errors);
    }

    public function test_safe_url_blocks_loopback_metadata_private_and_non_https(): void
    {
        SafeUrl::useResolver(fn (string $host) => match ($host) {
            'public.example' => ['93.184.216.34'],
            'internal.example' => ['10.1.2.3'],
            'rebind.example' => ['93.184.216.34', '127.0.0.1'],
            default => [],
        });

        $this->assertSame('93.184.216.34', SafeUrl::vet('https://public.example/hook')['ip']);

        foreach (['http://public.example/', 'https://127.0.0.1/', 'https://169.254.169.254/latest/meta-data', 'https://[::1]/', 'https://10.0.0.5/', 'https://internal.example/', 'https://rebind.example/', 'https://nxdomain.example/', 'https://user:pw@public.example/', 'ftp://public.example/'] as $url) {
            try {
                SafeUrl::vet($url);
                $this->fail("Expected [{$url}] to be refused.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_private_targets_need_explicit_opt_in_but_loopback_never_allowed(): void
    {
        SafeUrl::useResolver(fn () => ['10.1.2.3']);
        $this->assertSame('10.1.2.3', SafeUrl::vet('https://siem.internal/hook', true)['ip']);

        $this->expectException(InvalidArgumentException::class);
        SafeUrl::vet('https://127.0.0.1/', true);
    }

    public function test_webhook_signature_format(): void
    {
        $this->assertSame('sha256='.hash_hmac('sha256', '123.{"a":1}', 'topsecret-topsecret'), WebhookConnector::sign('topsecret-topsecret', '123', '{"a":1}'));
    }

    public function test_syslog_message_is_rfc5424(): void
    {
        $event = new \App\Integrations\Contracts\ConnectorEvent('e1', 'security.event', 'critical', 'Tamper', "line one\nline two", [], '2026-12-01T10:00:00Z');
        $msg = SyslogConnector::format($event, 16, 'dms', 'host 1');
        // <PRI>1 TIMESTAMP HOSTNAME APP-NAME PROCID MSGID SD MSG ; local0(16)*8 + critical(2) = 130
        $this->assertMatchesRegularExpression('/^<130>1 2026-12-01T10:00:00\.000Z host_1 dms - security\.event \[dms@32473 eventType="security\.event" eventId="e1" severity="critical"\] Tamper: line one line two$/', $msg);
    }

    public function test_smtp_recipient_parsing_drops_invalid_addresses(): void
    {
        $this->assertSame(['a@example.org', 'b@example.org'], SmtpConnector::parseRecipients('a@example.org, b@example.org; nonsense, a@example.org'));
    }
}

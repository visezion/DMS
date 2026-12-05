<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Transport\SyslogTransport;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\ConnectorEvent;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Contracts\SiemSink;
use Throwable;

/**
 * RFC 5424 syslog for SIEMs and log collectors (rsyslog, syslog-ng, Wazuh, Graylog, Splunk, Elastic, ...), over UDP,
 * TCP or TLS. TCP/TLS use RFC 6587 octet-counting framing.
 */
final class SyslogConnector implements Connector, SiemSink
{
    private const SEVERITY = ['critical' => 2, 'high' => 3, 'error' => 3, 'warning' => 4, 'medium' => 4, 'info' => 6, 'low' => 6];

    public function __construct(private readonly SyslogTransport $transport)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'syslog',
            name: 'Syslog (SIEM)',
            description: 'Forwards security events to your SIEM or log collector using standard syslog (RFC 5424).',
            category: 'siem',
            capabilities: ['siem_sink'],
            schema: [
                'type' => 'object',
                'required' => ['host', 'port', 'protocol'],
                'additionalProperties' => false,
                'properties' => [
                    'host' => ['type' => 'string', 'title' => 'Collector host', 'format' => 'hostname', 'x-placeholder' => 'siem.example.org', 'x-order' => 1],
                    'port' => ['type' => 'integer', 'title' => 'Port', 'minimum' => 1, 'maximum' => 65535, 'default' => 514, 'x-order' => 2],
                    'protocol' => ['type' => 'string', 'title' => 'Protocol', 'enum' => ['udp', 'tcp', 'tls'], 'default' => 'tcp', 'x-help' => 'TLS is recommended; UDP can silently lose messages.', 'x-order' => 3],
                    'tls_verify' => ['type' => 'boolean', 'title' => 'Verify the collector certificate (TLS)', 'default' => true, 'x-order' => 4],
                    'facility' => ['type' => 'integer', 'title' => 'Facility (0-23)', 'minimum' => 0, 'maximum' => 23, 'default' => 16, 'x-help' => '16 = local0.', 'x-order' => 5],
                    'app_name' => ['type' => 'string', 'title' => 'Application name', 'pattern' => '^[A-Za-z0-9._-]{1,48}$', 'x-pattern-message' => 'Letters, digits, dot, dash, underscore (max 48).', 'default' => 'dms', 'x-order' => 6],
                ],
            ],
        );
    }

    public static function severityCode(string $severity): int
    {
        return self::SEVERITY[strtolower($severity)] ?? 6;
    }

    /**
     * Build one RFC 5424 message (without transport framing).
     */
    public static function format(ConnectorEvent $event, int $facility, string $appName, string $hostname): string
    {
        $pri = ($facility * 8) + self::severityCode($event->severity);
        $time = $event->occurredAt !== null ? \Illuminate\Support\Carbon::parse($event->occurredAt)->utc() : now()->utc();
        $nil = static fn (string $v): string => $v === '' ? '-' : preg_replace('/[^\x21-\x7E]/', '_', $v);
        $escape = static fn (string $v): string => str_replace(['\\', '"', ']'], ['\\\\', '\\"', '\\]'], $v);

        $sd = sprintf('[dms@32473 eventType="%s" eventId="%s" severity="%s"]', $escape($event->type), $escape($event->id), $escape($event->severity));
        $text = trim(preg_replace('/[\r\n]+/', ' ', $event->title.': '.$event->body) ?? '');
        $message = sprintf('<%d>1 %s %s %s - %s %s %s', $pri, $time->format('Y-m-d\TH:i:s.v\Z'), $nil($hostname), $nil($appName), $nil($event->type), $sd, $text);

        return strlen($message) > 2048 ? mb_strcut($message, 0, 2048, 'UTF-8') : $message;
    }

    public function health(ConnectorContext $context): Health
    {
        $started = microtime(true);
        try {
            $this->transport->probe($this->protocol($context), (string) $context->config('host'), (int) $context->config('port', 514), $this->verify($context));
        } catch (Throwable $e) {
            return Health::failed('Collector not reachable: '.$e->getMessage());
        }
        $note = $this->protocol($context) === 'udp' ? 'Host resolves (UDP cannot confirm delivery).' : 'Connected to the collector.';

        return Health::ok($note, (int) round((microtime(true) - $started) * 1000));
    }

    public function test(ConnectorContext $context): Outcome
    {
        return $this->emit($context, new ConnectorEvent('test-'.bin2hex(random_bytes(4)), 'integration.test', 'info', 'DMS test event', 'Syslog connector test message.', [], now()->toIso8601String()));
    }

    public function emit(ConnectorContext $context, ConnectorEvent $event): Outcome
    {
        $protocol = $this->protocol($context);
        $message = self::format($event, (int) $context->config('facility', 16), (string) $context->config('app_name', 'dms'), gethostname() ?: '-');
        $frame = $protocol === 'udp' ? $message : strlen($message).' '.$message;

        try {
            $this->transport->send($protocol, (string) $context->config('host'), (int) $context->config('port', 514), $frame, $this->verify($context));
        } catch (Throwable $e) {
            return Outcome::failed('Syslog send failed: '.$e->getMessage());
        }

        return Outcome::delivered('Sent via '.strtoupper($protocol).'.');
    }

    private function protocol(ConnectorContext $context): string
    {
        $p = (string) $context->config('protocol', 'tcp');

        return in_array($p, ['udp', 'tcp', 'tls'], true) ? $p : 'tcp';
    }

    private function verify(ConnectorContext $context): bool
    {
        return (bool) $context->config('tls_verify', true);
    }
}

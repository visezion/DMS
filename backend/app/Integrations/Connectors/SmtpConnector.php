<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Transport\SmtpGateway;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\ConnectorEvent;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Notifier;
use App\Integrations\Contracts\Outcome;
use Throwable;

/**
 * Email through any SMTP relay the administrator names. The transport is built per instance, so it does not depend on
 * the application's own MAIL_* settings. Free: works with a campus relay, Postfix, or any provider's SMTP endpoint.
 */
final class SmtpConnector implements Connector, Notifier
{
    public function __construct(private readonly SmtpGateway $gateway)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'smtp',
            name: 'Email (SMTP)',
            description: 'Sends alert and approval emails through your own mail server. No paid service is needed.',
            category: 'notification',
            capabilities: ['notifier'],
            schema: [
                'type' => 'object',
                'required' => ['host', 'port', 'encryption', 'from_address', 'recipients'],
                'additionalProperties' => false,
                'properties' => [
                    'host' => ['type' => 'string', 'title' => 'SMTP server', 'format' => 'hostname', 'x-placeholder' => 'mail.example.org', 'x-order' => 1],
                    'port' => ['type' => 'integer', 'title' => 'Port', 'minimum' => 1, 'maximum' => 65535, 'default' => 587, 'x-order' => 2],
                    'encryption' => ['type' => 'string', 'title' => 'Encryption', 'enum' => ['starttls', 'ssl', 'none'], 'default' => 'starttls', 'x-help' => 'STARTTLS (port 587) or SSL/TLS (port 465). "none" is only for a trusted internal relay.', 'x-order' => 3],
                    'username' => ['type' => 'string', 'title' => 'Username (optional)', 'maxLength' => 255, 'x-order' => 4],
                    'password' => ['type' => 'string', 'title' => 'Password (optional)', 'x-secret' => true, 'maxLength' => 500, 'x-order' => 5],
                    'from_address' => ['type' => 'string', 'title' => 'From address', 'format' => 'email', 'x-placeholder' => 'dms@example.org', 'x-order' => 6],
                    'from_name' => ['type' => 'string', 'title' => 'From name (optional)', 'maxLength' => 100, 'x-order' => 7],
                    'recipients' => ['type' => 'string', 'title' => 'Recipients', 'format' => 'email-list', 'maxLength' => 1000, 'x-help' => 'One or more email addresses, separated by commas.', 'x-placeholder' => 'it-team@example.org, oncall@example.org', 'x-order' => 8],
                ],
            ],
        );
    }

    /**
     * @return array<int,string>
     */
    public static function parseRecipients(string $raw): array
    {
        $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;\s]+/', $raw) ?: []))));

        return array_values(array_filter($list, fn (string $a): bool => filter_var($a, FILTER_VALIDATE_EMAIL) !== false));
    }

    public function health(ConnectorContext $context): Health
    {
        $started = microtime(true);
        try {
            $this->gateway->ping($this->settings($context));
        } catch (Throwable $e) {
            return Health::failed('SMTP server not reachable: '.$e->getMessage());
        }

        return Health::ok('SMTP server reachable.', (int) round((microtime(true) - $started) * 1000));
    }

    public function test(ConnectorContext $context): Outcome
    {
        return $this->notify($context, new ConnectorEvent(
            'test-'.bin2hex(random_bytes(4)),
            'integration.test',
            'info',
            \App\Support\Branding::get()['name'].' test message',
            'This is a test message from '.\App\Support\Branding::get()['name'].'. If you can read it, the email connector works.',
        ));
    }

    public function notify(ConnectorContext $context, ConnectorEvent $event): Outcome
    {
        $recipients = self::parseRecipients((string) $context->config('recipients', ''));
        if ($recipients === []) {
            return Outcome::failed('No valid recipient address is configured.', false);
        }

        $brandName = \App\Support\Branding::get()['name'];
        $subject = '['.$brandName.'] '.strtoupper($event->severity).': '.$event->title;
        $facts = "Event: {$event->type}\nSeverity: {$event->severity}\nTime: ".($event->occurredAt ?? now()->toIso8601String())."\nID: {$event->id}";
        // Plain text stays the primary body; the HTML part is the branded alternative.
        $body = $event->body."\n\n---\n".$facts."\n\n-- \nSent by ".$brandName."\n";
        try {
            $html = view('emails.notification', ['subject' => $subject, 'title' => $event->title, 'body' => $event->body, 'facts' => $facts])->render();
        } catch (Throwable) {
            $html = null; // the plain-text message is still sent
        }

        try {
            $this->gateway->send($this->settings($context), $recipients, preg_replace('/[\r\n]+/', ' ', $subject), $body, $html);
        } catch (Throwable $e) {
            return Outcome::failed('Email not sent: '.$e->getMessage());
        }

        return Outcome::delivered('Sent to '.count($recipients).' recipient(s).');
    }

    /**
     * @return array<string,mixed>
     */
    private function settings(ConnectorContext $context): array
    {
        return [
            'host' => (string) $context->config('host'),
            'port' => (int) $context->config('port', 587),
            'encryption' => (string) $context->config('encryption', 'starttls'),
            'username' => (string) $context->config('username', ''),
            'password' => (string) $context->secret('password', ''),
            'from_address' => (string) $context->config('from_address'),
            'from_name' => (string) $context->config('from_name', '') ?: \App\Support\Branding::get()['name'],
        ];
    }
}

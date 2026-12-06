<?php

namespace App\Integrations\Connectors\Transport;

use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Per-instance SMTP using Symfony Mailer directly (the component Laravel's own mailer is built on).
 */
final class SymfonySmtpGateway implements SmtpGateway
{
    public function ping(array $settings): void
    {
        $transport = $this->transport($settings);
        $transport->start();
        $transport->stop();
    }

    public function send(array $settings, array $recipients, string $subject, string $body, ?string $html = null): void
    {
        $transport = $this->transport($settings);
        $email = (new Email())
            ->from(new Address((string) $settings['from_address'], (string) ($settings['from_name'] ?? '')))
            ->to(...array_map(fn (string $a) => new Address($a), $recipients))
            ->subject($subject)
            ->text($body);
        if ($html !== null && $html !== '') {
            $email->html($html);
        }
        (new Mailer($transport))->send($email);
    }

    /**
     * @param  array<string,mixed>  $settings
     */
    private function transport(array $settings): EsmtpTransport
    {
        $encryption = (string) ($settings['encryption'] ?? 'starttls');
        $transport = new EsmtpTransport((string) $settings['host'], (int) $settings['port'], $encryption === 'ssl');
        if ($encryption === 'none') {
            $transport->setAutoTls(false);
        }
        if (($settings['username'] ?? '') !== '') {
            $transport->setUsername((string) $settings['username']);
            $transport->setPassword((string) ($settings['password'] ?? ''));
        }
        $transport->getStream()->setTimeout(10);

        return $transport;
    }
}

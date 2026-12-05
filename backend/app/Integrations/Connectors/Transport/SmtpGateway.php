<?php

namespace App\Integrations\Connectors\Transport;

/**
 * Seam between the SMTP connector and the network, so tests (and alternative mailers) can replace it.
 */
interface SmtpGateway
{
    /**
     * @param  array<string,mixed>  $settings
     *
     * @throws \Throwable when the server cannot be reached or refuses authentication
     */
    public function ping(array $settings): void;

    /**
     * @param  array<string,mixed>  $settings
     * @param  array<int,string>  $recipients
     * @param  string|null  $html  branded HTML alternative; $body stays the plain-text part
     *
     * @throws \Throwable
     */
    public function send(array $settings, array $recipients, string $subject, string $body, ?string $html = null): void;
}

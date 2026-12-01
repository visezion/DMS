<?php

namespace App\Integrations\Contracts;

/**
 * An optional integration with an external system. Connectors are never a dependency of a core flow: core code
 * publishes events to the outbox and a worker hands them to the capability interface (Notifier, SiemSink, WebhookSink).
 */
interface Connector
{
    public static function manifest(): Manifest;

    /**
     * Cheap, side-effect-free-as-possible probe used by the scheduled check and the "Test" button.
     */
    public function health(ConnectorContext $context): Health;

    /**
     * Send a harmless test message through the connector (the "Test" button). Must not throw for expected failures.
     */
    public function test(ConnectorContext $context): Outcome;
}

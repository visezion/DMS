<?php

namespace App\Integrations\Contracts;

/** Capability "webhook_sink": signed HTTP callbacks to a system the administrator names. */
interface WebhookSink
{
    public function post(ConnectorContext $context, ConnectorEvent $event): Outcome;
}

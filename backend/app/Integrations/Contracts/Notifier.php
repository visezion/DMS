<?php

namespace App\Integrations\Contracts;

/** Capability "notifier": human-facing messages (email, chat). */
interface Notifier
{
    public function notify(ConnectorContext $context, ConnectorEvent $event): Outcome;
}

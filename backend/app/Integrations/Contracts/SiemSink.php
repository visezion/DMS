<?php

namespace App\Integrations\Contracts;

/** Capability "siem_sink": machine-readable security events for a SIEM/log collector. */
interface SiemSink
{
    public function emit(ConnectorContext $context, ConnectorEvent $event): Outcome;
}

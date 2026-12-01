<?php

namespace App\Integrations\Connectors\Remote;

/**
 * One request over MeshCentral's control WebSocket (wss://server/control.ashx). A seam so tests need no network.
 */
interface MeshControl
{
    /**
     * @param  array<string,string>  $headers
     * @param  array<string,mixed>  $request  JSON message to send once connected (carries its own "responseid")
     * @return array<string,mixed> the first server message whose "action" equals $expectAction (and matching responseid when present)
     *
     * @throws \RuntimeException
     */
    public function request(string $wssUrl, array $headers, array $request, string $expectAction, bool $allowPrivate, int $timeoutSeconds = 15): array;
}

<?php

namespace App\Integrations\Contracts;

/**
 * Capability: a remote-support tool DMS can hand a technician to (MeshCentral, Guacamole, a bring-your-own RustDesk server).
 * DMS never bundles or redistributes these tools; the customer installs and runs them.
 *
 * Implementations throw RuntimeException with a plain-language message when the tool cannot be reached or refuses the call.
 */
interface RemoteProvider
{
    /**
     * Connection methods this tool offers: key => label (for example 'desktop' => 'Remote desktop').
     *
     * @return array<string,string>
     */
    public function methods(): array;

    /**
     * Devices the tool knows, for matching to DMS devices.
     *
     * @return array<int,array{id:string,name:string,host:?string,ip:?string,mac:?string,serial:?string,online:?bool,group:?string}>
     */
    public function listDevices(ConnectorContext $context): array;

    /**
     * Prepare one time-limited session. 'url' is null when the tool has no link (RustDesk shows instructions).
     * 'cleanup' holds non-secret facts needed by endSession().
     *
     * @param  array<string,mixed>  $link  the confirmed device link: external_id, external_name, settings
     * @return array{url:?string,expires_at:?string,instructions:?string,cleanup:array<string,mixed>}
     */
    public function issueSession(ConnectorContext $context, array $link, string $method, int $minutes, string $label): array;

    /**
     * Remove what issueSession() created (temporary Guacamole user). Must not throw for "already gone".
     *
     * @param  array<string,mixed>  $cleanup
     */
    public function endSession(ConnectorContext $context, array $cleanup): void;
}

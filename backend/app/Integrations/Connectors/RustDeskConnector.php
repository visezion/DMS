<?php

namespace App\Integrations\Connectors;

use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Contracts\RemoteProvider;
use RuntimeException;

/**
 * RustDesk, bring your own server. RustDesk is AGPL-3.0, so no RustDesk code, binary or installer is bundled or redistributed
 * by DMS. This connector only records the customer's own self-hosted server and public key, maps each DMS device to its
 * RustDesk ID, and shows plain instructions. It makes no network calls.
 */
final class RustDeskConnector implements Connector, RemoteProvider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'rustdesk',
            name: 'RustDesk (your own server)',
            description: 'For organizations that already run their own RustDesk server. DMS only remembers the server and key, links each computer to its RustDesk ID and shows technicians what to enter. DMS does not include or install RustDesk, and nothing here connects to RustDesk\'s public servers.',
            category: 'remote',
            capabilities: ['remote_provider'],
            schema: [
                'type' => 'object',
                'required' => ['id_server'],
                'additionalProperties' => false,
                'properties' => [
                    'id_server' => ['type' => 'string', 'title' => 'ID server (hbbs)', 'format' => 'hostname', 'maxLength' => 253, 'x-order' => 1, 'x-placeholder' => 'rustdesk.example.org'],
                    'relay_server' => ['type' => 'string', 'title' => 'Relay server (hbbr, optional)', 'format' => 'hostname', 'maxLength' => 253, 'x-order' => 2],
                    'public_key' => ['type' => 'string', 'title' => 'Server public key', 'maxLength' => 200, 'x-secret' => true, 'x-order' => 3, 'x-help' => 'The contents of id_ed25519.pub on your server. Stored encrypted; shown to technicians only inside a session, never on this page.'],
                ],
            ],
        );
    }

    public function methods(): array
    {
        return ['rustdesk' => 'RustDesk (your own server)'];
    }

    public function health(ConnectorContext $context): Health
    {
        return trim((string) $context->config('id_server')) === '' ? Health::failed('No ID server is set.') : Health::ok('Settings saved. DMS does not contact a RustDesk server.');
    }

    public function test(ConnectorContext $context): Outcome
    {
        $h = $this->health($context);

        return $h->ok ? Outcome::delivered($h->message) : Outcome::failed((string) $h->message, false);
    }

    public function listDevices(ConnectorContext $context): array
    {
        return [];
    }

    public function issueSession(ConnectorContext $context, array $link, string $method, int $minutes, string $label): array
    {
        $id = trim((string) ($link['external_id'] ?? ''));
        if ($id === '' || ! preg_match('/^[A-Za-z0-9_-]{4,40}$/', $id)) {
            throw new RuntimeException('This computer has no RustDesk ID. Enter it on the device page first.');
        }
        $text = 'Open RustDesk on your own computer, make sure it uses ID server "'.$context->config('id_server').'"'
            .($context->config('relay_server') ? ', relay "'.$context->config('relay_server').'"' : '')
            .($context->secret('public_key') ? ' and key '.$context->secret('public_key') : ' and the key from your administrator').', then connect to ID '.$id.'. The person at the PC must accept the request. This access is allowed until '.date('H:i', time() + max(1, $minutes) * 60).'; DMS cannot enforce the end time inside RustDesk.';

        return ['url' => null, 'expires_at' => date('c', time() + max(1, $minutes) * 60), 'instructions' => $text, 'cleanup' => []];
    }

    public function endSession(ConnectorContext $context, array $cleanup): void
    {
    }
}

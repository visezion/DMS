<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Remote\MeshControl;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Contracts\RemoteProvider;
use RuntimeException;
use Throwable;

/**
 * MeshCentral (Apache-2.0, run by the customer). DMS talks to its documented control WebSocket (/control.ashx, the same
 * channel meshctrl uses) and only makes these calls: "nodes"/"meshes" (list devices), "createDeviceShareLink" (a time-limited
 * link to ONE device and ONE protocol; the technician needs no MeshCentral account) and "createInviteLink" (optional agent install link).
 *
 * Sign-in is either a login key (created on the MeshCentral server with "node meshcentral --logintokenkey"; DMS builds a short-lived
 * login cookie from it exactly as meshctrl --loginkey does, so MFA on that account is not in the way) or a user name and password.
 * Accounts that use MFA should use the login key. DMS does not ship MeshCentral.
 */
final class MeshCentralConnector implements Connector, RemoteProvider
{
    /** protocol numbers of createDeviceShareLink: 1 terminal, 2 desktop, 3 files */
    private const PROTOCOL = ['terminal' => 1, 'desktop' => 2, 'files' => 3];

    public function __construct(private readonly MeshControl $control)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'meshcentral',
            name: 'MeshCentral (remote desktop, terminal, files)',
            description: 'Lets technicians open a time-limited remote desktop, terminal or file session from a DMS device page. You install and run MeshCentral yourself (free, Apache-2.0); DMS does not ship it. Needs the MeshCentral agent on each computer.',
            category: 'remote',
            capabilities: ['remote_provider'],
            schema: [
                'type' => 'object',
                'required' => ['server_url', 'username'],
                'additionalProperties' => false,
                'properties' => [
                    'server_url' => ['type' => 'string', 'title' => 'MeshCentral address', 'format' => 'https-uri', 'maxLength' => 300, 'x-order' => 1, 'x-placeholder' => 'https://mesh.example.org', 'x-help' => 'The address technicians use to open MeshCentral. Must be https.'],
                    'auth_mode' => ['type' => 'string', 'title' => 'How DMS signs in', 'enum' => ['login_key', 'password'], 'default' => 'login_key', 'x-order' => 2, 'x-help' => 'login_key (recommended): a key created on the MeshCentral server, works with accounts that use MFA. password: the account user name and password (accounts with MFA cannot be used).'],
                    'username' => ['type' => 'string', 'title' => 'MeshCentral account name', 'maxLength' => 128, 'x-order' => 3, 'x-help' => 'A dedicated account that has rights on the device groups DMS should reach. Use the account name, not the display name.'],
                    'domain' => ['type' => 'string', 'title' => 'MeshCentral domain (leave empty for the default)', 'maxLength' => 64, 'x-order' => 4],
                    'login_key' => ['type' => 'string', 'title' => 'Login key (hex)', 'maxLength' => 400, 'x-secret' => true, 'x-order' => 5, 'x-help' => 'Run "node meshcentral --logintokenkey" on the MeshCentral server and paste the result. Stored encrypted, never shown again.'],
                    'password' => ['type' => 'string', 'title' => 'Account password (password mode only)', 'maxLength' => 300, 'x-secret' => true, 'x-order' => 6],
                    'viewonly_default' => ['type' => 'boolean', 'title' => 'Remote desktop opens view-only', 'default' => false, 'x-order' => 7],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'MeshCentral is on a private network address', 'default' => true, 'x-order' => 8, 'x-help' => 'Most organizations run MeshCentral inside the network. Loopback and cloud metadata addresses are always refused.'],
                ],
            ],
        );
    }

    public function methods(): array
    {
        return ['desktop' => 'Remote desktop', 'terminal' => 'Terminal (command line)', 'files' => 'File transfer'];
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        try {
            $this->nodes($context);

            return Health::ok('Signed in to MeshCentral and listed devices.', (int) round((microtime(true) - $start) * 1000));
        } catch (Throwable $e) {
            return Health::failed($e->getMessage());
        }
    }

    public function test(ConnectorContext $context): Outcome
    {
        $health = $this->health($context);

        return $health->ok ? Outcome::delivered($health->message) : Outcome::failed((string) $health->message, false);
    }

    public function listDevices(ConnectorContext $context): array
    {
        $names = [];
        try {
            $reply = $this->call($context, ['action' => 'meshes', 'responseid' => 'dms-meshes'], 'meshes');
            foreach ((array) ($reply['meshes'] ?? []) as $mesh) {
                if (is_array($mesh) && isset($mesh['_id'])) {
                    $names[(string) $mesh['_id']] = (string) ($mesh['name'] ?? '');
                }
            }
        } catch (Throwable) {
            // group names are a nicety
        }
        $devices = [];
        foreach ($this->nodes($context) as $meshId => $list) {
            foreach ((array) $list as $node) {
                if (! is_array($node) || empty($node['_id'])) {
                    continue;
                }
                $mac = $node['mac'] ?? ($node['macs'][0] ?? null);
                $devices[] = [
                    'id' => (string) $node['_id'],
                    'name' => (string) ($node['name'] ?? ''),
                    'host' => isset($node['host']) ? (string) $node['host'] : null,
                    'ip' => isset($node['ip']) ? (string) $node['ip'] : null,
                    'mac' => is_string($mac) ? $mac : null,
                    'serial' => isset($node['serial']) ? (string) $node['serial'] : null,
                    'online' => isset($node['conn']) ? (((int) $node['conn']) & 1) === 1 : null,
                    'group' => $names[(string) $meshId] ?? null,
                ];
            }
        }

        return $devices;
    }

    public function issueSession(ConnectorContext $context, array $link, string $method, int $minutes, string $label): array
    {
        if (! isset(self::PROTOCOL[$method])) {
            throw new RuntimeException('MeshCentral does not offer the method "'.$method.'".');
        }
        $nodeId = (string) ($link['external_id'] ?? '');
        if ($nodeId === '' || ! str_starts_with($nodeId, 'node/')) {
            throw new RuntimeException('This computer is not linked to a MeshCentral device.');
        }
        $minutes = max(1, min($minutes, 1440));
        $start = time();
        $request = [
            'action' => 'createDeviceShareLink', 'nodeid' => $nodeId, 'guestname' => mb_substr($label, 0, 60),
            'p' => self::PROTOCOL[$method], 'consent' => 0, 'start' => $start, 'end' => $start + $minutes * 60,
            'viewOnly' => $method === 'desktop' && (bool) $context->config('viewonly_default', false),
            'responseid' => 'dms-share',
        ];
        $reply = $this->call($context, $request, 'createDeviceShareLink');

        return ['url' => $this->sameOrigin($context, (string) ($reply['url'] ?? '')), 'expires_at' => date('c', $start + $minutes * 60), 'instructions' => null, 'cleanup' => []];
    }

    public function endSession(ConnectorContext $context, array $cleanup): void
    {
        // Device share links expire by themselves (the end time is part of the link). Nothing to remove.
    }

    /**
     * Optional: an install link for the MeshCentral agent of one device group (flags 2 = agent only).
     */
    public function agentInstallLink(ConnectorContext $context, string $meshId, int $hours = 24): string
    {
        $reply = $this->call($context, ['action' => 'createInviteLink', 'meshid' => $meshId, 'expire' => max(1, min($hours, 720)), 'flags' => 2, 'responseid' => 'dms-invite'], 'createInviteLink');

        return $this->sameOrigin($context, (string) ($reply['url'] ?? ''));
    }

    /**
     * @return array<string,mixed> meshid => list of nodes
     */
    private function nodes(ConnectorContext $context): array
    {
        $reply = $this->call($context, ['action' => 'nodes', 'responseid' => 'dms-nodes'], 'nodes');

        return (array) ($reply['nodes'] ?? []);
    }

    /**
     * @param  array<string,mixed>  $request
     * @return array<string,mixed>
     */
    private function call(ConnectorContext $context, array $request, string $expect): array
    {
        [$url, $headers] = $this->connection($context);
        $reply = $this->control->request($url, $headers, $request, $expect, (bool) $context->config('allow_private_network', true));
        if (isset($reply['result']) && is_string($reply['result']) && $reply['result'] !== 'ok' && ! isset($reply['url']) && ! isset($reply['nodes']) && ! isset($reply['meshes'])) {
            throw new RuntimeException('MeshCentral refused the request: '.mb_substr(preg_replace('/[^\x20-\x7E]/', '', $reply['result']) ?? '', 0, 200));
        }

        return $reply;
    }

    /**
     * @return array{0:string,1:array<string,string>}
     */
    private function connection(ConnectorContext $context): array
    {
        $base = rtrim((string) $context->config('server_url'), '/');
        $ws = preg_replace('#^https://#i', 'wss://', $base).'/control.ashx';
        $user = (string) $context->config('username');
        if ((string) $context->config('auth_mode', 'login_key') === 'password') {
            $password = (string) $context->secret('password', '');
            if ($password === '') {
                throw new RuntimeException('No account password is saved.');
            }

            return [$ws, ['x-meshauth' => base64_encode($user).','.base64_encode($password)]];
        }
        $key = (string) $context->secret('login_key', '');
        if ($key === '' || ! ctype_xdigit($key) || strlen($key) < 64) {
            throw new RuntimeException('No valid login key is saved (it is the hex text printed by "node meshcentral --logintokenkey").');
        }

        return [$ws.'?auth='.rawurlencode(self::loginCookie($key, $user, (string) $context->config('domain', ''))), []];
    }

    /**
     * The cookie MeshCentral's own encodeCookie() produces: AES-256-GCM over {userid,domainid,time}, layout iv(12) | tag(16) | ciphertext,
     * base64 with + as @ and / as $. Only the first 32 bytes of the login key are the AES key.
     */
    public static function loginCookie(string $hexKey, string $username, string $domain, ?int $now = null): string
    {
        $key = substr((string) hex2bin($hexKey), 0, 32);
        $payload = json_encode(['userid' => 'user/'.$domain.'/'.$username, 'domainid' => $domain, 'time' => $now ?? time()], JSON_UNESCAPED_SLASHES);
        $iv = random_bytes(12);
        $tag = '';
        $crypted = openssl_encrypt((string) $payload, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($crypted === false) {
            throw new RuntimeException('The login key could not be used.');
        }

        return strtr(base64_encode($iv.$tag.$crypted), ['+' => '@', '/' => '$']);
    }

    /**
     * A link from the server is only handed on when it points at the configured MeshCentral origin.
     */
    private function sameOrigin(ConnectorContext $context, string $url): string
    {
        $base = parse_url((string) $context->config('server_url'));
        if ($url !== '' && $url[0] === '/') {
            $url = rtrim((string) $context->config('server_url'), '/').$url;
        }
        $got = parse_url($url);
        $ok = is_array($got) && is_array($base) && ($got['scheme'] ?? '') === 'https'
            && strtolower((string) ($got['host'] ?? '')) === strtolower((string) ($base['host'] ?? ''))
            && (int) ($got['port'] ?? 443) === (int) ($base['port'] ?? 443);
        if (! $ok) {
            throw new RuntimeException('MeshCentral did not return a usable session link.');
        }

        return $url;
    }
}

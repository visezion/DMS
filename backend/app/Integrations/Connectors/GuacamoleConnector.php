<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Remote\GuacHttp;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Contracts\RemoteProvider;
use RuntimeException;
use Throwable;

/**
 * Apache Guacamole (Apache-2.0, run by the customer) for RDP, SSH and VNC in the browser, through its REST API:
 * POST /api/tokens, POST|PUT /api/session/data/{source}/connections, POST /users, PATCH /users/{user}/permissions, DELETE /users/{user}.
 *
 * For every session DMS creates a temporary Guacamole user that can read only that one connection and gives the technician
 * that user's token, never the service account's. The temporary user is removed when the session ends or expires.
 * DMS does not ship Guacamole or guacd (guacd's VNC support links GPL code); the customer installs them.
 */
final class GuacamoleConnector implements Connector, RemoteProvider
{
    private const PORTS = ['rdp' => 3389, 'ssh' => 22, 'vnc' => 5900];

    public function __construct(private readonly GuacHttp $http)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'guacamole',
            name: 'Apache Guacamole (RDP, SSH, VNC in the browser)',
            description: 'Opens a time-limited browser session to a computer over RDP, SSH or VNC without installing anything on it. You install Guacamole yourself (free, Apache-2.0); DMS does not ship it. Works for computers reachable from the Guacamole server.',
            category: 'remote',
            capabilities: ['remote_provider'],
            schema: [
                'type' => 'object',
                'required' => ['server_url', 'username'],
                'additionalProperties' => false,
                'properties' => [
                    'server_url' => ['type' => 'string', 'title' => 'Guacamole address', 'format' => 'https-uri', 'maxLength' => 300, 'x-order' => 1, 'x-placeholder' => 'https://guac.example.org/guacamole', 'x-help' => 'Include the path (usually /guacamole). Must be https.'],
                    'username' => ['type' => 'string', 'title' => 'Service account', 'maxLength' => 128, 'x-order' => 2, 'x-help' => 'A Guacamole account allowed to create connections and users. Technicians never receive its login.'],
                    'password' => ['type' => 'string', 'title' => 'Service account password', 'maxLength' => 300, 'x-secret' => true, 'x-order' => 3],
                    'data_source' => ['type' => 'string', 'title' => 'Data source (leave empty to use the account\'s default)', 'maxLength' => 64, 'x-order' => 4, 'x-placeholder' => 'mysql'],
                    'rdp_security' => ['type' => 'string', 'title' => 'RDP security mode', 'enum' => ['any', 'nla', 'tls', 'rdp'], 'default' => 'any', 'x-order' => 5],
                    'rdp_ignore_cert' => ['type' => 'boolean', 'title' => 'Accept the computer\'s own RDP certificate without checking', 'default' => false, 'x-order' => 6, 'x-help' => 'Windows PCs use self-signed RDP certificates. Turning this on is common in labs but removes protection against an impostor on the network.'],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'Guacamole is on a private network address', 'default' => true, 'x-order' => 7],
                ],
            ],
        );
    }

    public function methods(): array
    {
        return ['rdp' => 'Remote Desktop (RDP) in the browser', 'ssh' => 'SSH terminal in the browser', 'vnc' => 'VNC in the browser'];
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        try {
            [$token] = $this->adminToken($context);
            $this->dropToken($context, $token);

            return Health::ok('Signed in to Guacamole.', (int) round((microtime(true) - $start) * 1000));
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
        return []; // connections are created by DMS per device; nothing to match
    }

    public function issueSession(ConnectorContext $context, array $link, string $method, int $minutes, string $label): array
    {
        if (! isset(self::PORTS[$method])) {
            throw new RuntimeException('Guacamole does not offer the method "'.$method.'".');
        }
        $settings = (array) ($link['settings'] ?? []);
        $host = trim((string) ($settings['host'] ?? ''));
        if ($host === '' || ! preg_match('/^[A-Za-z0-9.:_-]{1,253}$/', $host)) {
            throw new RuntimeException('Set the computer\'s address (name or IP) for the Guacamole link first.');
        }
        $port = (int) ($settings['port'] ?? self::PORTS[$method]);
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('The port is not valid.');
        }
        [$token, $ds] = $this->adminToken($context);
        $tempUser = '';
        try {
            $connectionId = $this->ensureConnection($context, $token, $ds, (string) ($link['external_id'] ?? ''), $method, $host, $port, (string) ($link['external_name'] ?? $host));
            $tempUser = 'dms-'.bin2hex(random_bytes(8));
            $tempPass = bin2hex(random_bytes(24));
            $this->ok($this->api($context, 'POST', $this->path($context, $ds, '/users'), $token, ['username' => $tempUser, 'password' => $tempPass, 'attributes' => (object) []]), 'create the temporary user');
            $this->ok($this->api($context, 'PATCH', $this->path($context, $ds, '/users/'.rawurlencode($tempUser).'/permissions'), $token, [['op' => 'add', 'path' => '/connectionPermissions/'.$connectionId, 'value' => 'READ']]), 'limit the temporary user to this connection');
            $login = $this->http->send('POST', $this->base($context).'/api/tokens', [], null, ['username' => $tempUser, 'password' => $tempPass], $this->allowPrivate($context));
            $userToken = (string) ($login['body']['authToken'] ?? '');
            if ($login['status'] !== 200 || $userToken === '') {
                throw new RuntimeException('Guacamole did not give the temporary user a session.');
            }
        } catch (Throwable $e) {
            if ($tempUser !== '') {
                $this->deleteUser($context, $token, $ds, $tempUser);
            }
            $this->dropToken($context, $token);
            throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage());
        }
        $this->dropToken($context, $token);

        return [
            'url' => $this->base($context).'/#/client/'.self::clientId($connectionId, $ds).'?token='.rawurlencode($userToken),
            'expires_at' => date('c', time() + max(1, $minutes) * 60),
            'instructions' => 'You will be asked for the computer\'s user name and password in the session. DMS does not store or know them.',
            'cleanup' => ['connection_id' => $connectionId, 'temp_user' => $tempUser, 'data_source' => $ds],
        ];
    }

    public function endSession(ConnectorContext $context, array $cleanup): void
    {
        $user = (string) ($cleanup['temp_user'] ?? '');
        if ($user === '') {
            return;
        }
        try {
            [$token, $ds] = $this->adminToken($context);
            $ds = (string) ($cleanup['data_source'] ?? $ds);
            // Close what the temporary user still has open, then remove the user. Both are best effort ("already gone" is fine).
            $active = $this->api($context, 'GET', $this->path($context, $ds, '/activeConnections'), $token, null);
            $ops = [];
            foreach ((array) ($active['body'] ?? []) as $id => $row) {
                if (is_array($row) && ($row['username'] ?? null) === $user) {
                    $ops[] = ['op' => 'remove', 'path' => '/'.$id];
                }
            }
            if ($ops !== []) {
                $this->api($context, 'PATCH', $this->path($context, $ds, '/activeConnections'), $token, $ops);
            }
            $this->deleteUser($context, $token, $ds, $user);
            $this->dropToken($context, $token);
        } catch (Throwable) {
            // the scheduled sweep tries again for sessions that are still marked as needing clean-up
            throw new RuntimeException('Guacamole could not be reached to remove the temporary user.');
        }
    }

    /** Guacamole's client identifier: base64(id NUL "c" NUL data source), without padding. */
    public static function clientId(string $connectionId, string $dataSource): string
    {
        return rtrim(base64_encode($connectionId."\0c\0".$dataSource), '=');
    }

    /**
     * @return array{0:string,1:string} token, data source
     */
    private function adminToken(ConnectorContext $context): array
    {
        $password = (string) $context->secret('password', '');
        if ($password === '') {
            throw new RuntimeException('No service account password is saved.');
        }
        $r = $this->http->send('POST', $this->base($context).'/api/tokens', [], null, ['username' => (string) $context->config('username'), 'password' => $password], $this->allowPrivate($context));
        $token = (string) ($r['body']['authToken'] ?? '');
        if ($r['status'] !== 200 || $token === '') {
            throw new RuntimeException($r['status'] === 403 ? 'Guacamole refused the service account (check the name and password).' : 'Guacamole did not accept the sign-in (HTTP '.$r['status'].').');
        }
        $ds = (string) ($context->config('data_source') ?: ($r['body']['dataSource'] ?? ''));
        if ($ds === '' || ! preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $ds)) {
            throw new RuntimeException('Guacamole did not name a data source; enter it in the settings.');
        }

        return [$token, $ds];
    }

    private function dropToken(ConnectorContext $context, string $token): void
    {
        try {
            $this->http->send('DELETE', $this->base($context).'/api/tokens/'.rawurlencode($token), [], null, null, $this->allowPrivate($context));
        } catch (Throwable) {
        }
    }

    private function deleteUser(ConnectorContext $context, string $token, string $ds, string $user): void
    {
        try {
            $this->api($context, 'DELETE', $this->path($context, $ds, '/users/'.rawurlencode($user)), $token, null);
        } catch (Throwable) {
        }
    }

    private function ensureConnection(ConnectorContext $context, string $token, string $ds, string $existingId, string $method, string $host, int $port, string $name): string
    {
        $parameters = ['hostname' => $host, 'port' => (string) $port];
        if ($method === 'rdp') {
            $parameters += ['security' => (string) $context->config('rdp_security', 'any'), 'ignore-cert' => $context->config('rdp_ignore_cert', false) ? 'true' : 'false', 'resize-method' => 'display-update'];
        }
        $body = [
            'parentIdentifier' => 'ROOT', 'name' => mb_substr('DMS '.$name.' ('.$method.')', 0, 120), 'protocol' => $method,
            'parameters' => $parameters, 'attributes' => ['max-connections' => '1', 'max-connections-per-user' => '1'],
        ];
        if ($existingId !== '') {
            $r = $this->api($context, 'PUT', $this->path($context, $ds, '/connections/'.rawurlencode($existingId)), $token, $body);
            if ($r['status'] >= 200 && $r['status'] < 300) {
                return $existingId;
            }
            if ($r['status'] !== 404) {
                $this->ok($r, 'update the connection');
            }
        }
        $r = $this->api($context, 'POST', $this->path($context, $ds, '/connections'), $token, $body);
        $this->ok($r, 'create the connection');
        $id = (string) ($r['body']['identifier'] ?? '');
        if ($id === '' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            throw new RuntimeException('Guacamole did not return the new connection.');
        }

        return $id;
    }

    /**
     * @param  array<mixed>|null  $json
     * @return array{status:int,body:array<mixed>|null}
     */
    private function api(ConnectorContext $context, string $method, string $url, string $token, ?array $json): array
    {
        return $this->http->send($method, $url, ['Guacamole-Token' => $token], $json, null, $this->allowPrivate($context));
    }

    /**
     * @param  array{status:int,body:array<mixed>|null}  $r
     */
    private function ok(array $r, string $what): void
    {
        if ($r['status'] < 200 || $r['status'] >= 300) {
            throw new RuntimeException('Guacamole could not '.$what.' (HTTP '.$r['status'].'). The service account may lack the right to administer connections and users.');
        }
    }

    private function path(ConnectorContext $context, string $ds, string $tail): string
    {
        return $this->base($context).'/api/session/data/'.rawurlencode($ds).$tail;
    }

    private function base(ConnectorContext $context): string
    {
        return rtrim((string) $context->config('server_url'), '/');
    }

    private function allowPrivate(ConnectorContext $context): bool
    {
        return (bool) $context->config('allow_private_network', true);
    }
}

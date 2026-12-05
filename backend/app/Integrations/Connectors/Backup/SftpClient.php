<?php

namespace App\Integrations\Connectors\Backup;

use App\Integrations\Contracts\ConnectorContext;
use RuntimeException;

/** Seam for SFTP so tests need no server and the optional phpseclib dependency stays optional. */
class SftpClient
{
    public function available(): bool
    {
        return class_exists(\phpseclib3\Net\SFTP::class);
    }

    /** @return object phpseclib3\Net\SFTP */
    private function connect(ConnectorContext $c): object
    {
        if (! $this->available()) {
            throw new RuntimeException('The phpseclib library is not installed on the DMS server.');
        }
        $sftp = new \phpseclib3\Net\SFTP((string) $c->config('host'), (int) $c->config('port', 22), 15);
        $want = strtolower(preg_replace('/[^0-9a-f]/i', '', (string) $c->config('host_key_sha256')) ?? '');
        $blob = base64_decode(explode(' ', (string) $sftp->getServerPublicHostKey())[1] ?? '', true) ?: '';
        if ($want === '' || ! hash_equals($want, hash('sha256', $blob))) {
            throw new RuntimeException('The SFTP server host key does not match the pinned fingerprint.');
        }
        $key = (string) $c->secret('private_key', '');
        $auth = $key !== '' ? \phpseclib3\Crypt\PublicKeyLoader::load($key) : (string) $c->secret('password', '');
        if (! $sftp->login((string) $c->config('username'), $auth)) {
            throw new RuntimeException('SFTP login failed.');
        }

        return $sftp;
    }

    /** @return array<string,int> */
    public function list(ConnectorContext $c): array
    {
        $sftp = $this->connect($c);
        $out = [];
        foreach ((array) $sftp->rawlist(rtrim((string) $c->config('directory'), '/')) as $name => $attrs) {
            if (is_array($attrs) && ($attrs['type'] ?? 1) === 1) {
                $out[(string) $name] = (int) ($attrs['size'] ?? 0);
            }
        }

        return $out;
    }

    public function put(ConnectorContext $c, string $localPath, string $remoteName): void
    {
        $sftp = $this->connect($c);
        $dir = rtrim((string) $c->config('directory'), '/');
        if (! $sftp->put($dir.'/'.$remoteName.'.part', $localPath, \phpseclib3\Net\SFTP::SOURCE_LOCAL_FILE) || ! $sftp->rename($dir.'/'.$remoteName.'.part', $dir.'/'.$remoteName)) {
            throw new RuntimeException('SFTP upload failed.');
        }
    }

    public function delete(ConnectorContext $c, string $remoteName): void
    {
        $sftp = $this->connect($c);
        if (! $sftp->delete(rtrim((string) $c->config('directory'), '/').'/'.$remoteName, false)) {
            throw new RuntimeException('SFTP delete failed.');
        }
    }
}

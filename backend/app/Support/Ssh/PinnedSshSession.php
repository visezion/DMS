<?php

namespace App\Support\Ssh;

use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Net\SFTP;
use Throwable;

/**
 * Connects over SSH only to a host whose key matches a pinned SHA-256 fingerprint, logs in with a key (or password) and
 * returns the phpseclib session. Shared by the samba-tool runner and the print server runner.
 */
final class PinnedSshSession
{
    public const PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    public static function connect(PinnedSshTarget $target): SFTP
    {
        if (! class_exists(SFTP::class)) {
            throw new SshSessionException('The SSH library (phpseclib) is not installed on this server.');
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,253}$/', $target->host) !== 1 || preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/i', $target->user) !== 1) {
            throw new SshSessionException('Set the SSH host and user of '.$target->label.'.');
        }
        $pin = self::normalizePin($target->hostKeySha256);
        if (strlen($pin) !== 64) {
            throw new SshSessionException('Set the SSH host key fingerprint (SHA-256) of '.$target->label.', so DMS knows it talks to the right host.');
        }
        try {
            $ssh = new SFTP($target->host, $target->port, 15);
            $presented = $ssh->getServerPublicHostKey();
        } catch (Throwable $e) {
            throw new SshSessionException('Could not reach '.$target->host.' by SSH: '.$e->getMessage());
        }
        if (! is_string($presented) || ! hash_equals($pin, self::fingerprint($presented))) {
            $ssh->disconnect();
            $got = is_string($presented) ? 'SHA256:'.rtrim(base64_encode((string) hex2bin(self::fingerprint($presented))), '=') : 'none';
            throw new SshSessionException('The SSH host key of '.$target->host.' does not match the pinned fingerprint. The host presented '.$got.'. Check it on the host (ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub) before pinning it.');
        }
        try {
            $credential = $target->privateKey() !== ''
                ? ($target->passphrase() !== '' ? PublicKeyLoader::load($target->privateKey(), $target->passphrase()) : PublicKeyLoader::load($target->privateKey()))
                : $target->password();
        } catch (Throwable) {
            $ssh->disconnect();
            throw new SshSessionException('The SSH private key of '.$target->label.' could not be read (OpenSSH or PEM format'.($target->passphrase() === '' ? ', without a passphrase' : ', check the passphrase').').');
        }
        try {
            $loggedIn = $credential !== '' && $ssh->login($target->user, $credential);
        } catch (Throwable) {
            $loggedIn = false;
        }
        if (! $loggedIn) {
            $ssh->disconnect();
            throw new SshSessionException('The SSH host refused the login of '.$target->user.'.');
        }
        $ssh->enableQuietMode();

        return $ssh;
    }

    /** The host key fingerprint a host presents, as OpenSSH shows it ("SHA256:…"), without logging in. */
    public static function presentedFingerprint(string $host, int $port): string
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,253}$/', $host) !== 1) {
            throw new SshSessionException('Set the SSH host first.');
        }
        try {
            $ssh = new SFTP($host, $port, 15);
            $key = $ssh->getServerPublicHostKey();
            $ssh->disconnect();
        } catch (Throwable $e) {
            throw new SshSessionException('Could not reach '.$host.' by SSH: '.$e->getMessage());
        }
        if (! is_string($key)) {
            throw new SshSessionException('The SSH host did not present a host key.');
        }

        return 'SHA256:'.rtrim(base64_encode((string) hex2bin(self::fingerprint($key))), '=');
    }

    /** SHA-256 of a host key blob, hex. */
    public static function fingerprint(string $publicKeyLine): string
    {
        $parts = explode(' ', trim($publicKeyLine));

        return hash('sha256', (string) base64_decode($parts[1] ?? '', true));
    }

    /** Accepts a pin as hex or as OpenSSH's "SHA256:base64"; returns lower-case hex ('' when unreadable). */
    public static function normalizePin(string $pin): string
    {
        $pin = trim($pin);
        if (stripos($pin, 'SHA256:') === 0) {
            $raw = base64_decode(substr($pin, 7).str_repeat('=', (4 - strlen(substr($pin, 7)) % 4) % 4), true);

            return $raw === false ? '' : bin2hex($raw);
        }

        return strtolower((string) preg_replace('/[^0-9A-Fa-f]/', '', $pin));
    }

    /** One POSIX shell word. */
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}

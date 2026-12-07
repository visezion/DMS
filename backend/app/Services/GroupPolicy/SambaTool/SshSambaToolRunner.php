<?php

namespace App\Services\GroupPolicy\SambaTool;

use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Exception\TimeoutException;
use phpseclib4\Net\SFTP;
use Throwable;

/**
 * Runs samba-tool on a Linux host reached by SSH (usually a domain controller), as a low-privilege user: no root or sudo is
 * needed, because samba-tool talks to the DC over LDAP/SMB with the Group Policy admin account. The host key is pinned
 * (SHA-256). The authentication file, smb.conf and JSON content are uploaded over SFTP into a private temporary folder
 * (mktemp, umask 077) and never appear on a command line; samba-tool runs with an empty environment; the folder is removed
 * in every case.
 */
final class SshSambaToolRunner implements SambaToolRunner
{
    private const PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    public function run(SambaToolTarget $target, SambaToolInvocation $invocation): SambaToolResult
    {
        SambaToolScript::check($target);
        $ssh = $this->connect($target);
        $dir = null;
        try {
            $dir = trim((string) $ssh->exec('umask 077 && mktemp -d /tmp/dms-gpo.XXXXXXXXXX'));
            if (preg_match('#^/tmp/dms-gpo\.[A-Za-z0-9]{10}$#', $dir) !== 1) {
                $dir = null;
                throw new SambaToolException('The SSH host could not create a private working folder.');
            }
            // phpseclib 4 throws on SFTP failures instead of returning false.
            try {
                $ssh->mkdir($dir.'/state', 0700);
            } catch (Throwable) {
                throw new SambaToolException('The SSH host could not create a private working folder.');
            }
            foreach (SambaToolScript::files($target, $invocation, $dir, '/') as $name => $content) {
                try {
                    $ssh->put($dir.'/'.$name, $content);
                    $ssh->chmod($dir.'/'.$name, 0600);
                } catch (Throwable) {
                    throw new SambaToolException('The SSH host refused a private file for samba-tool.');
                }
            }
            $tmpDir = null;
            $location = null;
            if ($invocation->tmpDir !== null) {
                $home = trim((string) $ssh->exec('printf %s "$HOME"'));
                $tmpDir = rtrim($home, '/').'/dms-gpo-backups/'.preg_replace('/[^A-Za-z0-9._-]/', '', basename($invocation->tmpDir));
                $ssh->exec('umask 077 && mkdir -p -- '.self::quote($tmpDir));
                $location = 'ssh://'.$target->sshUser.'@'.$target->sshHost.$tmpDir;
            }
            $command = 'env -i HOME='.self::quote($dir).' TMPDIR='.self::quote($dir).' LANG=C.UTF-8 PATH='.self::PATH.' '
                .implode(' ', array_map([self::class, 'quote'], SambaToolScript::argv($target, $invocation, $dir, '/', $tmpDir)));
            $ssh->setTimeout($target->timeout);
            $started = hrtime(true);
            // phpseclib 4 either returns early with isTimeout() set or throws; the exit status is then unknown, never success.
            try {
                $stdout = (string) $ssh->exec($command);
                $timedOut = $ssh->isTimeout();
            } catch (TimeoutException) {
                $timedOut = true;
            }
            if ($timedOut) {
                throw new SambaToolException("samba-tool did not finish within {$target->timeout} seconds.");
            }
            $ssh->setTimeout(30);
            $result = new SambaToolResult(
                $ssh->getExitStatus() ?? -1,
                SambaToolScript::scrub($stdout, $target, $dir),
                SambaToolScript::scrub((string) $ssh->getStdError(), $target, $dir),
                (int) round((hrtime(true) - $started) / 1e6),
                $location,
            );
            if ($result->exitCode !== 0) {
                throw SambaToolScript::failure($invocation, $result);
            }

            return $result;
        } finally {
            if ($dir !== null) {
                $this->removeFolder($target, $ssh, $dir);
            }
            try {
                $ssh->disconnect();
            } catch (Throwable) {
            }
        }
    }

    /** The folder holds the authentication file. phpseclib closes the connection on a timeout, so reconnect if needed. */
    private function removeFolder(SambaToolTarget $target, SFTP $ssh, string $dir): void
    {
        $command = 'rm -rf -- '.self::quote($dir);
        try {
            $ssh->setTimeout(30);
            $ssh->exec($command);

            return;
        } catch (Throwable) {
        }
        try {
            $fresh = $this->connect($target);
            $fresh->setTimeout(30);
            $fresh->exec($command);
            $fresh->disconnect();
        } catch (Throwable) {
        }
    }

    public function version(SambaToolTarget $target): ?string
    {
        $ssh = $this->connect($target);
        try {
            $ssh->setTimeout(20);
            $out = (string) $ssh->exec('env -i PATH='.self::PATH.' '.self::quote($target->toolPath).' --version');

            return $ssh->getExitStatus() === 0 && ! $ssh->isTimeout() ? SambaToolScript::version($out) : null;
        } finally {
            $ssh->disconnect();
        }
    }

    /** The host key fingerprint a host presents, as OpenSSH shows it ("SHA256:…"), without logging in. */
    public static function presentedFingerprint(string $host, int $port): string
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,253}$/', $host) !== 1) {
            throw new SambaToolException('Set the SSH host first.');
        }
        try {
            $ssh = new SFTP($host, $port, 15);
            $key = $ssh->getServerPublicHostKey();
            $ssh->disconnect();
        } catch (Throwable $e) {
            throw new SambaToolException('Could not reach '.$host.' by SSH: '.$e->getMessage());
        }
        if (! is_string($key)) {
            throw new SambaToolException('The SSH host did not present a host key.');
        }

        return 'SHA256:'.rtrim(base64_encode((string) hex2bin(self::fingerprint($key))), '=');
    }

    /** SHA-256 of a host key blob, hex. Accepts a pin as hex or as OpenSSH's "SHA256:base64". */
    public static function fingerprint(string $publicKeyLine): string
    {
        $parts = explode(' ', trim($publicKeyLine));

        return hash('sha256', (string) base64_decode($parts[1] ?? '', true));
    }

    public static function normalizePin(string $pin): string
    {
        $pin = trim($pin);
        if (stripos($pin, 'SHA256:') === 0) {
            $raw = base64_decode(substr($pin, 7).str_repeat('=', (4 - strlen(substr($pin, 7)) % 4) % 4), true);

            return $raw === false ? '' : bin2hex($raw);
        }

        return strtolower((string) preg_replace('/[^0-9A-Fa-f]/', '', $pin));
    }

    private function connect(SambaToolTarget $target): SFTP
    {
        if (! class_exists(SFTP::class)) {
            throw new SambaToolException('The SSH library (phpseclib) is not installed on this server.');
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,253}$/', $target->sshHost) !== 1 || preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/i', $target->sshUser) !== 1) {
            throw new SambaToolException('Set the SSH host and user of the Group Policy connection.');
        }
        $pin = self::normalizePin($target->sshHostKeySha256);
        if (strlen($pin) !== 64) {
            throw new SambaToolException('Set the SSH host key fingerprint (SHA-256) of the Group Policy connection, so DMS knows it talks to the right host.');
        }
        try {
            $ssh = new SFTP($target->sshHost, $target->sshPort, 15);
            $presented = $ssh->getServerPublicHostKey();
        } catch (Throwable $e) {
            throw new SambaToolException('Could not reach '.$target->sshHost.' by SSH: '.$e->getMessage());
        }
        if (! is_string($presented) || ! hash_equals($pin, self::fingerprint($presented))) {
            $ssh->disconnect();
            $got = is_string($presented) ? 'SHA256:'.rtrim(base64_encode((string) hex2bin(self::fingerprint($presented))), '=') : 'none';
            throw new SambaToolException('The SSH host key of '.$target->sshHost.' does not match the pinned fingerprint. The host presented '.$got.'. Check it on the host (ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub) before pinning it.');
        }
        try {
            $credential = $target->sshPrivateKey() !== '' ? PublicKeyLoader::load($target->sshPrivateKey()) : $target->sshPassword();
        } catch (Throwable) {
            $ssh->disconnect();
            throw new SambaToolException('The SSH private key of the Group Policy connection could not be read (OpenSSH or PEM format, without a passphrase).');
        }
        try {
            $loggedIn = $credential !== '' && $ssh->login($target->sshUser, $credential);
        } catch (Throwable) {
            $loggedIn = false;
        }
        if (! $loggedIn) {
            $ssh->disconnect();
            throw new SambaToolException('The SSH host refused the login of '.$target->sshUser.'.');
        }
        $ssh->enableQuietMode();

        return $ssh;
    }

    /** One POSIX shell word. */
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}

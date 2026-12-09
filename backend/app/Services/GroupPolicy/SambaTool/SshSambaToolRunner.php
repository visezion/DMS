<?php

namespace App\Services\GroupPolicy\SambaTool;

use App\Support\Ssh\PinnedSshSession;
use App\Support\Ssh\PinnedSshTarget;
use App\Support\Ssh\SshSessionException;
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
    private const PATH = PinnedSshSession::PATH;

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
        try {
            return PinnedSshSession::presentedFingerprint($host, $port);
        } catch (SshSessionException $e) {
            throw new SambaToolException($e->getMessage());
        }
    }

    /** SHA-256 of a host key blob, hex. Accepts a pin as hex or as OpenSSH's "SHA256:base64". */
    public static function fingerprint(string $publicKeyLine): string
    {
        return PinnedSshSession::fingerprint($publicKeyLine);
    }

    public static function normalizePin(string $pin): string
    {
        return PinnedSshSession::normalizePin($pin);
    }

    private function connect(SambaToolTarget $target): SFTP
    {
        try {
            return PinnedSshSession::connect(new PinnedSshTarget(
                $target->sshHost, $target->sshPort, $target->sshUser, $target->sshHostKeySha256,
                $target->sshPrivateKey(), $target->sshPassword(), '', 'the Group Policy connection',
            ));
        } catch (SshSessionException $e) {
            throw new SambaToolException($e->getMessage());
        }
    }

    /** One POSIX shell word. */
    public static function quote(string $value): string
    {
        return PinnedSshSession::quote($value);
    }
}

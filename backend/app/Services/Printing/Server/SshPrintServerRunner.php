<?php

namespace App\Services\Printing\Server;

use App\Support\Ssh\PinnedSshSession;
use App\Support\Ssh\PinnedSshTarget;
use App\Support\Ssh\SshSessionException;
use phpseclib4\Exception\TimeoutException;
use Throwable;

/**
 * Runs an allowlisted CUPS command on a print server over a pinned SSH session: empty environment (env -i), fixed PATH,
 * every argument quoted as one shell word. Output and errors are scrubbed of the target's secrets and of credentials in
 * URIs.
 */
final class SshPrintServerRunner implements PrintServerRunner
{
    private const TIMEOUT = 30;

    public function run(PinnedSshTarget $target, PrintServerInvocation $invocation): PrintServerResult
    {
        if (! LpadminCommands::isAllowed($invocation->argv)) {
            throw new PrintServerException('That command is not allowed on a print server.');
        }
        try {
            $ssh = PinnedSshSession::connect($target);
        } catch (SshSessionException $e) {
            throw new PrintServerException(self::plainSshError($e->getMessage()));
        }
        try {
            $command = 'env -i HOME=/tmp LANG=C.UTF-8 PATH='.PinnedSshSession::PATH.' '
                .implode(' ', array_map([PinnedSshSession::class, 'quote'], $invocation->argv));
            $ssh->setTimeout(self::TIMEOUT);
            $started = hrtime(true);
            try {
                $stdout = (string) $ssh->exec($command);
                $timedOut = $ssh->isTimeout();
            } catch (TimeoutException) {
                $timedOut = true;
            }
            if ($timedOut) {
                throw new PrintServerException('The print server did not answer in time.');
            }

            return new PrintServerResult(
                $ssh->getExitStatus() ?? -1,
                self::scrub($stdout, $target),
                self::scrub((string) $ssh->getStdError(), $target),
                (int) round((hrtime(true) - $started) / 1e6),
            );
        } finally {
            try {
                $ssh->disconnect();
            } catch (Throwable) {
            }
        }
    }

    /**
     * One plain sentence per SSH connection failure, with no host name, fingerprint or library text in it (each sentence is a
     * whole phrase the page translator knows, and nothing secret can leak through it).
     */
    public static function plainSshError(string $message): string
    {
        return match (true) {
            str_contains($message, 'does not match the pinned fingerprint') => 'The SSH host key of the print server does not match the pinned fingerprint. Check it on the server before pinning it.',
            str_contains($message, 'host key fingerprint') => 'Pin the SSH host key fingerprint of the print server first, so DMS knows it talks to the right server.',
            str_contains($message, 'Could not reach') => 'DMS could not reach the print server by SSH. Check the address, the SSH port and the firewall.',
            str_contains($message, 'private key') => 'The SSH private key of the print server could not be read. Use an OpenSSH or PEM key.',
            str_contains($message, 'refused the login') => 'The print server refused the SSH login. Check the SSH user and the key.',
            str_contains($message, 'SSH host and user') => 'Set the SSH host and the SSH user of the print server.',
            default => 'DMS could not connect to the print server by SSH.',
        };
    }

    /**
     * `lpstat -v` output ("device for <queue>: <uri>") as [queue => device-uri], credentials in URIs redacted.
     *
     * @return array<string,string>
     */
    public static function parseDevices(string $output): array
    {
        $devices = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^device for ([^:\s]+):\s*(\S+)\s*$/', $line, $m) !== 1 || ! PrintServerValidation::queue($m[1])) {
                continue;
            }
            $devices[$m[1]] = self::redactUri($m[2]);
        }

        return $devices;
    }

    /** Replace "user:password@" in any URI of a text with "***@". */
    public static function redactUri(string $text): string
    {
        return (string) preg_replace('~([A-Za-z][A-Za-z0-9+.-]*://)[^/@\s]*@~', '$1***@', $text);
    }

    /** Remove the target's secrets and URI credentials, control characters and excess length from remote output. */
    public static function scrub(string $text, PinnedSshTarget $target): string
    {
        foreach ($target->secrets() as $secret) {
            $text = str_replace($secret, '***', $text);
        }
        $text = self::redactUri($text);
        $text = (string) preg_replace('/[^\P{C}\t\r\n]/u', '', $text);

        return mb_substr($text, 0, 4000);
    }
}

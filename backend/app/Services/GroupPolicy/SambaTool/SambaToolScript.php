<?php

namespace App\Services\GroupPolicy\SambaTool;

/**
 * What every samba-tool call needs, wherever it runs: the checked connection values, the files of its private working folder
 * (authentication file, minimal smb.conf, JSON content) and the argument list. Shared by the local and the SSH runner so both
 * run samba-tool the same way (verified against a Samba 4.19 DC).
 */
final class SambaToolScript
{
    public const OUTPUT_LIMIT = 16384; // an offline domain join blob is a few KB of base64

    public static function check(SambaToolTarget $target): void
    {
        foreach (['netbios' => '/^[A-Za-z0-9-]{1,15}$/', 'realm' => '/^[A-Za-z0-9.-]{1,253}$/', 'host' => '/^[A-Za-z0-9._-]{1,253}$/', 'user' => '/^[A-Za-z0-9._$-]{1,104}$/'] as $field => $pattern) {
            if (preg_match($pattern, $target->{$field}) !== 1) {
                throw new SambaToolException('The Samba AD connection has an invalid '.$field.'.');
            }
        }
        if (preg_match('/[\x00\r\n]/', $target->password()) === 1) {
            throw new SambaToolException('The Group Policy admin password contains a line break, which samba-tool cannot read.');
        }
    }

    /** @return array<string,string> file name => content, written owner-only into the working folder */
    public static function files(SambaToolTarget $target, SambaToolInvocation $invocation, string $dir, string $sep): array
    {
        $state = $dir.$sep.'state';
        $files = [
            'auth' => "username = {$target->user}\npassword = {$target->password()}\ndomain = {$target->netbios}\n",
            'smb.conf' => implode("\n", [
                '[global]',
                "workgroup = {$target->netbios}",
                'realm = '.strtoupper($target->realm),
                'client min protocol = SMB2_02',
                'client ldap sasl wrapping = seal',
                "cache directory = {$state}",
                "state directory = {$state}",
                "lock directory = {$state}",
                "private dir = {$state}",
                "ncalrpc dir = {$state}",
                '',
            ]),
        ];
        if ($invocation->content !== null) {
            $files['content.json'] = json_encode($invocation->content, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return $files;
    }

    /** @return list<string> samba-tool and its arguments; positional values always after "--" */
    public static function argv(SambaToolTarget $target, SambaToolInvocation $invocation, string $dir, string $sep, ?string $tmpDir = null): array
    {
        if ($invocation->program === 'net') {
            // "net offlinejoin provision key=value ...": its arguments are key=value words (validated by SambaToolCommands), and it
            // takes the same authentication file and minimal smb.conf as samba-tool. net lives next to samba-tool.
            $net = str_contains($target->toolPath, '/') ? dirname($target->toolPath).'/net' : 'net';

            return [$net, ...$invocation->prefix, $invocation->sub, ...$invocation->positionals, ...$invocation->options,
                '-S', $target->host, '-A', $dir.$sep.'auth', '-s', $dir.$sep.'smb.conf', '-W', $target->netbios, '--use-kerberos=off'];
        }

        $argv = [$target->toolPath, ...$invocation->prefix, $invocation->sub, '-H', 'ldap://'.$target->host, '-A', $dir.$sep.'auth', '-s', $dir.$sep.'smb.conf', '-W', $target->netbios, '--use-kerberos=off'];
        array_push($argv, ...$invocation->options);
        if ($invocation->content !== null) {
            $argv[] = '--content='.$dir.$sep.'content.json';
        }
        if ($tmpDir !== null) {
            $argv[] = '--tmpdir='.$tmpDir;
        }
        $argv[] = '--';
        array_push($argv, ...$invocation->positionals);

        return $argv;
    }

    /** The version number from "samba-tool --version" output (some builds print a usage line first), or null. */
    public static function version(string $output): ?string
    {
        return preg_match('/(\d+\.\d+\.\d+[^\s]*)/', $output, $m) === 1 ? $m[1] : null;
    }

    public static function scrub(string $text, SambaToolTarget $target, string $dir): string
    {
        foreach ($target->secrets() as $secret) {
            $text = str_replace($secret, '********', $text);
        }
        $text = str_replace($dir, '<workdir>', $text);

        return strlen($text) > self::OUTPUT_LIMIT ? substr($text, 0, self::OUTPUT_LIMIT).'…' : $text;
    }

    public static function failure(SambaToolInvocation $invocation, SambaToolResult $result): SambaToolException
    {
        $detail = trim($result->stderr) !== '' ? $result->stderr : $result->stdout;

        return new SambaToolException('samba-tool '.implode(' ', $invocation->prefix).' '.$invocation->sub.' failed: '.(trim($detail) !== '' ? trim($detail) : 'exit code '.$result->exitCode));
    }
}

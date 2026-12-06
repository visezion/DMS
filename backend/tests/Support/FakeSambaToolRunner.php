<?php

namespace Tests\Support;

use App\Services\GroupPolicy\SambaTool\SambaToolException;
use App\Services\GroupPolicy\SambaTool\SambaToolInvocation;
use App\Services\GroupPolicy\SambaTool\SambaToolResult;
use App\Services\GroupPolicy\SambaTool\SambaToolRunner;
use App\Services\GroupPolicy\SambaTool\SambaToolTarget;

/** Records samba-tool calls instead of running them. Scripted output per sub-command; "show" returns the current fake settings. */
final class FakeSambaToolRunner implements SambaToolRunner
{
    /** @var list<array{sub:string,options:list<string>,positionals:list<string>,content:?array,target:array}> */
    public static array $calls = [];
    /** @var array<string,string> stdout by sub-command */
    public static array $stdout = [];
    /** Sub-command => message: that call fails. */
    public static array $fail = [];
    /** Registry settings "show" returns, by GPO GUID; load/remove change them like the real DC. */
    public static array $settings = [];
    public static ?string $version = 'Version 4.19.5-Ubuntu';
    public static ?string $versionError = null;

    public static function reset(): void
    {
        self::$calls = [];
        self::$stdout = [];
        self::$fail = [];
        self::$settings = [];
        self::$version = 'Version 4.19.5-Ubuntu';
        self::$versionError = null;
    }

    /** @return list<string> */
    public static function subs(): array
    {
        return array_map(fn ($c) => $c['sub'], self::$calls);
    }

    public function run(SambaToolTarget $target, SambaToolInvocation $invocation): SambaToolResult
    {
        self::$calls[] = [
            'sub' => $invocation->sub, 'prefix' => $invocation->prefix, 'options' => $invocation->options, 'positionals' => $invocation->positionals, 'content' => $invocation->content,
            'target' => ['host' => $target->host, 'user' => $target->user, 'realm' => $target->realm, 'netbios' => $target->netbios],
            'channel' => $target->channel,
        ];
        if (isset(self::$fail[$invocation->sub])) {
            throw new SambaToolException(self::$fail[$invocation->sub]);
        }
        $guid = $invocation->positionals[0] ?? '';
        switch ($invocation->sub) {
            case 'show':
                return new SambaToolResult(0, "GPO          : {$guid}\ndisplay name : Test\nversion      : 0\nflags        : NONE\nACL          : <hidden>\nPolicies     :\n".json_encode(array_values(self::$settings[$guid] ?? []), JSON_PRETTY_PRINT)."\n", '', 5);
            case 'load':
                foreach ((array) $invocation->content as $entry) {
                    self::$settings[$guid][$entry['class'].'|'.strtolower($entry['keyname']).'|'.strtolower($entry['valuename'])] = $entry;
                }
                break;
            case 'remove':
                foreach ((array) $invocation->content as $entry) {
                    unset(self::$settings[$guid][$entry['class'].'|'.strtolower($entry['keyname']).'|'.strtolower($entry['valuename'])]);
                }
                break;
        }

        return new SambaToolResult(0, self::$stdout[$invocation->sub] ?? '', '', 5, $invocation->tmpDir);
    }

    public function version(SambaToolTarget $target): ?string
    {
        if (self::$versionError !== null) {
            throw new SambaToolException(self::$versionError);
        }

        return self::$version;
    }
}

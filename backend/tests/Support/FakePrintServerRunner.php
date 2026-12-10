<?php

namespace Tests\Support;

use App\Services\Printing\Server\PrintServerException;
use App\Services\Printing\Server\PrintServerInvocation;
use App\Services\Printing\Server\PrintServerResult;
use App\Services\Printing\Server\PrintServerRunner;
use App\Support\Ssh\PinnedSshTarget;

/** Records print server commands instead of running them. */
final class FakePrintServerRunner implements PrintServerRunner
{
    /** @var list<array{action:string,argv:list<string>,host:string,user:string}> */
    public static array $calls = [];
    /** @var array<string,string> stdout by action */
    public static array $stdout = [];
    /** @var array<string,string> action => stderr: the command exits 1 */
    public static array $stderrFail = [];
    /** Action => message: the call throws. */
    public static array $fail = [];

    public static function reset(): void
    {
        self::$calls = [];
        self::$stdout = [];
        self::$stderrFail = [];
        self::$fail = [];
    }

    public function run(PinnedSshTarget $target, PrintServerInvocation $invocation): PrintServerResult
    {
        self::$calls[] = ['action' => $invocation->action, 'argv' => $invocation->argv, 'host' => $target->host, 'user' => $target->user];
        if (isset(self::$fail[$invocation->action])) {
            throw new PrintServerException(self::$fail[$invocation->action]);
        }
        if (isset(self::$stderrFail[$invocation->action])) {
            return new PrintServerResult(1, '', self::$stderrFail[$invocation->action]);
        }

        return new PrintServerResult(0, self::$stdout[$invocation->action] ?? '');
    }
}

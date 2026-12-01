<?php

namespace Tests\Support;

use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;
use App\Services\Automation\Actions\BaseAction;

/** Scriptable action: counts real executions, can fail N times, wait, or report device failures. */
final class FakeAutomationAction extends BaseAction
{
    public static int $executed = 0;
    public static int $simulated = 0;
    public static int $failFirst = 0;
    public static bool $failForever = false;
    public static int $deviceFailures = 0;
    public static int $waitCalls = 0;
    /** @var list<array<string,mixed>> */
    public static array $seenParams = [];
    /** @var array<string,mixed>|null output returned by simulate() instead of the default */
    public static ?array $simulateOutput = null;

    public function __construct(private readonly string $key, private readonly string $risk)
    {
    }

    public static function reset(): void
    {
        self::$executed = self::$simulated = self::$failFirst = self::$deviceFailures = self::$waitCalls = 0;
        self::$failForever = false;
        self::$seenParams = [];
        self::$simulateOutput = null;
    }

    public function key(): string { return $this->key; }
    public function label(): string { return 'Fake '.$this->key; }
    public function risk(): string { return $this->risk; }
    public function describe(): string { return 'Test double.'; }

    public function execute(ActionContext $context): ActionResult
    {
        self::$seenParams[] = $context->params;
        if ($context->param('wait_calls')) {
            self::$waitCalls++;
            if (self::$waitCalls <= (int) $context->param('wait_calls')) {
                return ActionResult::waiting(['n' => self::$waitCalls], 5, 'waiting');
            }
        }
        self::$executed++;
        if (self::$failForever || self::$executed <= self::$failFirst) {
            return ActionResult::failed('boom '.self::$executed);
        }
        $n = count($context->targets());

        return ActionResult::done(['n' => $n, 'ok' => true], 'did it', $n, min($n, self::$deviceFailures));
    }

    public function simulate(ActionContext $context): ActionResult
    {
        self::$simulated++;

        return ActionResult::done((self::$simulateOutput ?? []) + ['simulated' => true], 'would do it');
    }
}

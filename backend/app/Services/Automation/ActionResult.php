<?php

namespace App\Services\Automation;

/** What one call of an action tells the engine. Immutable. */
final class ActionResult
{
    public const DONE = 'done';
    public const WAITING = 'waiting';
    public const FAILED = 'failed';
    public const AWAIT_APPROVAL = 'await_approval';
    public const REJECTED = 'rejected';
    public const END = 'end';

    /**
     * @param  array<string,mixed>  $output  stored as the step output and exposed as steps.<id>.<field>
     * @param  array<string,mixed>  $state  persisted between calls of the same step (polling)
     * @param  list<string>|null  $setDevices  replaces the run's device list
     */
    private function __construct(
        public readonly string $status,
        public readonly array $output = [],
        public readonly ?string $message = null,
        public readonly bool $retryable = true,
        public readonly int $waitSeconds = 30,
        public readonly array $state = [],
        public readonly int $devicesTotal = 0,
        public readonly int $devicesFailed = 0,
        public readonly ?string $goto = null,
        public readonly ?array $setDevices = null,
        public readonly string $endStatus = 'succeeded',
    ) {
    }

    /** @param array<string,mixed> $output @param list<string>|null $setDevices */
    public static function done(array $output = [], ?string $message = null, int $devicesTotal = 0, int $devicesFailed = 0, ?string $goto = null, ?array $setDevices = null): self
    {
        return new self(self::DONE, $output, $message, true, 0, [], $devicesTotal, $devicesFailed, $goto, $setDevices);
    }

    /** @param array<string,mixed> $state @param array<string,mixed> $output */
    public static function waiting(array $state = [], int $seconds = 30, ?string $message = null, array $output = []): self
    {
        return new self(self::WAITING, $output, $message, true, max(5, $seconds), $state);
    }

    public static function failed(string $message, bool $retryable = true, array $output = []): self
    {
        return new self(self::FAILED, $output, $message, $retryable);
    }

    public static function awaitApproval(string $reason, string $risk = 'high'): self
    {
        return new self(self::AWAIT_APPROVAL, ['risk' => $risk], $reason);
    }

    public static function rejected(string $message): self
    {
        return new self(self::REJECTED, [], $message, false);
    }

    /** Finish the whole run here. */
    public static function end(string $status = 'succeeded', ?string $message = null): self
    {
        return new self(self::END, [], $message, false, 0, [], 0, 0, null, null, $status === 'failed' ? 'failed' : 'succeeded');
    }
}

<?php

namespace Tests\Support;

use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\ConnectorEvent;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Notifier;
use App\Integrations\Contracts\Outcome;

/**
 * In-memory connector for framework tests: no network. Queue outcomes/health to script behaviour.
 */
final class FakeConnector implements Connector, Notifier
{
    /** @var array<int,Outcome> */
    public static array $outcomes = [];
    /** @var array<int,Health> */
    public static array $healths = [];
    /** @var array<int,array{event:ConnectorEvent,token:?string}> */
    public static array $delivered = [];

    public static function reset(): void
    {
        self::$outcomes = [];
        self::$healths = [];
        self::$delivered = [];
    }

    public static function manifest(): Manifest
    {
        return new Manifest('fake', 'Fake', 'Test double.', 'notification', ['notifier'], [
            'type' => 'object',
            'required' => ['host', 'token'],
            'additionalProperties' => false,
            'properties' => [
                'host' => ['type' => 'string', 'title' => 'Host', 'maxLength' => 50],
                'port' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 65535],
                'token' => ['type' => 'string', 'title' => 'Token', 'x-secret' => true],
            ],
        ]);
    }

    public function health(ConnectorContext $context): Health
    {
        return array_shift(self::$healths) ?? Health::ok();
    }

    public function test(ConnectorContext $context): Outcome
    {
        return array_shift(self::$outcomes) ?? Outcome::delivered('ok');
    }

    public function notify(ConnectorContext $context, ConnectorEvent $event): Outcome
    {
        $outcome = array_shift(self::$outcomes) ?? Outcome::delivered('ok');
        if ($outcome->ok) {
            self::$delivered[] = ['event' => $event, 'token' => $context->secret('token')];
        }

        return $outcome;
    }
}

<?php

namespace App\Services\Protection;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Time helpers for the protection module.
 *
 * Database wall-clock values are in the application timezone (Laravel default). Instants that come
 * from outside (agent timestamps, API input, IANA-zone calculations) must be converted before they
 * are used in query bindings; the models additionally normalise on write.
 */
final class ProtectionTime
{
    public static function appTimezone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    /**
     * Current time in the application timezone. Goes through the framework clock (now()) so it honours
     * test time travel exactly like every other timestamp the application writes.
     */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(now())->setTimezone(self::appTimezone());
    }

    /**
     * Lenient parser for agent/API timestamps. Returns null for anything that is not a usable instant.
     */
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone(self::appTimezone());
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '' || strlen($value) > 64) {
            return null;
        }

        try {
            $parsed = CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }

        // Reject absurd dates (corrupt clocks) rather than storing them.
        if ($parsed->year < 2000 || $parsed->year > 2100) {
            return null;
        }

        return $parsed->setTimezone(self::appTimezone());
    }

    public static function toApp(CarbonInterface $time): CarbonImmutable
    {
        return CarbonImmutable::instance($time)->setTimezone(self::appTimezone());
    }

    /**
     * UTC ISO-8601 with a trailing "Z" (the format used by every protection API response).
     */
    public static function iso(mixed $time): ?string
    {
        if ($time === null || $time === '') {
            return null;
        }

        if (! $time instanceof \DateTimeInterface) {
            $time = self::parse($time);
            if ($time === null) {
                return null;
            }
        }

        return CarbonImmutable::instance($time)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}

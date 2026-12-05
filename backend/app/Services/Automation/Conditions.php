<?php

namespace App\Services\Automation;

/**
 * Small, side-effect-free condition evaluator and {{ path }} templating for workflow definitions.
 *
 * Condition shapes:
 *   {"path":"trigger.data.severity","op":"eq","value":"critical"}
 *   {"all":[...]}  {"any":[...]}  {"not":{...}}
 * Operators: eq ne gt gte lt lte in not_in contains exists missing.
 * Paths are dot paths into the run context (trigger, device_ids, vars, steps.<id>.<field>).
 */
final class Conditions
{
    public const OPS = ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in', 'contains', 'exists', 'missing'];

    /** @param array<string,mixed> $context */
    public static function get(array $context, string $path, mixed $default = null): mixed
    {
        $value = $context;
        foreach (explode('.', trim($path)) as $segment) {
            if (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];
            } else {
                return $default;
            }
        }

        return $value;
    }

    /**
     * @param  array<string,mixed>|null  $condition
     * @param  array<string,mixed>  $context
     */
    public static function evaluate(?array $condition, array $context): bool
    {
        if ($condition === null || $condition === []) {
            return true;
        }
        if (isset($condition['all']) && is_array($condition['all'])) {
            foreach ($condition['all'] as $c) {
                if (! self::evaluate(is_array($c) ? $c : [], $context)) {
                    return false;
                }
            }

            return true;
        }
        if (isset($condition['any']) && is_array($condition['any'])) {
            foreach ($condition['any'] as $c) {
                if (self::evaluate(is_array($c) ? $c : [], $context)) {
                    return true;
                }
            }

            return false;
        }
        if (isset($condition['not']) && is_array($condition['not'])) {
            return ! self::evaluate($condition['not'], $context);
        }

        $path = (string) ($condition['path'] ?? '');
        $op = (string) ($condition['op'] ?? 'eq');
        $expected = $condition['value'] ?? null;
        $actual = self::get($context, $path);

        return match ($op) {
            'eq' => $actual == $expected,
            'ne' => $actual != $expected,
            'gt' => is_numeric($actual) && is_numeric($expected) && $actual > $expected,
            'gte' => is_numeric($actual) && is_numeric($expected) && $actual >= $expected,
            'lt' => is_numeric($actual) && is_numeric($expected) && $actual < $expected,
            'lte' => is_numeric($actual) && is_numeric($expected) && $actual <= $expected,
            'in' => is_array($expected) && in_array($actual, $expected, false),
            'not_in' => is_array($expected) && ! in_array($actual, $expected, false),
            'contains' => is_array($actual) ? in_array($expected, $actual, false) : (is_string($actual) && is_string($expected) && $expected !== '' && str_contains($actual, $expected)),
            'exists' => $actual !== null,
            'missing' => $actual === null,
            default => false,
        };
    }

    /** @return list<string> problems with the shape of a condition (empty when fine) */
    public static function validate(mixed $condition, string $where, int $depth = 0): array
    {
        if ($condition === null || $condition === []) {
            return [];
        }
        if (! is_array($condition) || $depth > 4) {
            return ["{$where}: the condition is malformed or nested too deeply."];
        }
        foreach (['all', 'any'] as $key) {
            if (isset($condition[$key])) {
                $errors = [];
                foreach ((array) $condition[$key] as $c) {
                    $errors = array_merge($errors, self::validate($c, $where, $depth + 1));
                }

                return $errors;
            }
        }
        if (isset($condition['not'])) {
            return self::validate($condition['not'], $where, $depth + 1);
        }
        if (! is_string($condition['path'] ?? null) || $condition['path'] === '') {
            return ["{$where}: a condition needs a path."];
        }
        if (! in_array($condition['op'] ?? 'eq', self::OPS, true)) {
            return ["{$where}: unknown operator ".json_encode($condition['op'] ?? null).'.'];
        }

        return [];
    }

    /**
     * Replaces {{ path }} in strings (recursively in arrays). A string that is exactly one placeholder keeps the value's type.
     *
     * @param  array<string,mixed>  $context
     */
    public static function render(mixed $value, array $context): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => self::render($v, $context), $value);
        }
        if (! is_string($value) || ! str_contains($value, '{{')) {
            return $value;
        }
        if (preg_match('/^\s*\{\{\s*([a-zA-Z0-9_.\-]+)\s*\}\}\s*$/', $value, $m) === 1) {
            return self::get($context, $m[1], '');
        }

        return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.\-]+)\s*\}\}/', function (array $m) use ($context): string {
            $v = self::get($context, $m[1], '');

            return is_scalar($v) ? (string) $v : (is_array($v) ? implode(', ', array_map(fn ($x) => is_scalar($x) ? (string) $x : '', $v)) : '');
        }, $value);
    }
}

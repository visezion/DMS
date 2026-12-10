<?php

namespace App\Integrations\Support;

/**
 * Small validator for the JSON-Schema subset connector manifests use (no external dependency):
 * type (string|integer|number|boolean|array), required, properties, additionalProperties=false, enum,
 * minLength/maxLength, minimum/maximum, pattern, format (uri|https-uri|email|email-list|hostname), items, default, const.
 *
 * Returns a map of field => message; empty means valid. Unknown properties are rejected so nothing unvetted is stored.
 */
final class SchemaValidator
{
    /**
     * @param  array<string,mixed>  $schema
     * @param  array<string,mixed>  $data
     * @return array<string,string>
     */
    public function validate(array $schema, array $data): array
    {
        $errors = [];
        $properties = (array) ($schema['properties'] ?? []);

        foreach ((array) ($schema['required'] ?? []) as $required) {
            if (! array_key_exists($required, $data) || $data[$required] === null || $data[$required] === '') {
                $errors[$required] = 'This field is required.';
            }
        }

        foreach ($data as $name => $value) {
            if (! isset($properties[$name])) {
                if (($schema['additionalProperties'] ?? true) === false) {
                    $errors[(string) $name] = 'Unknown field.';
                }

                continue;
            }
            if ($value === null || $value === '') {
                continue; // absence is handled by "required"
            }
            $message = $this->check($properties[$name], $value);
            if ($message !== null) {
                $errors[(string) $name] = $message;
            }
        }

        return $errors;
    }

    /**
     * Cast form input (strings) to the declared types and drop empty values. Only declared properties are kept.
     *
     * @param  array<string,mixed>  $schema
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function coerce(array $schema, array $input): array
    {
        $out = [];
        foreach ((array) ($schema['properties'] ?? []) as $name => $def) {
            $type = $def['type'] ?? 'string';
            $value = $input[$name] ?? null;
            if ($type === 'boolean') {
                $out[$name] = $value !== null && $value !== '' && filter_var($value, FILTER_VALIDATE_BOOL);

                continue;
            }
            if ($value === null || $value === '') {
                continue;
            }
            $out[$name] = match ($type) {
                'integer' => is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1 ? (int) $value : $value,
                'number' => is_numeric($value) ? $value + 0 : $value,
                default => is_string($value) ? trim($value) : $value,
            };
        }

        return $out;
    }

    private function check(array $def, mixed $value): ?string
    {
        $type = $def['type'] ?? 'string';
        switch ($type) {
            case 'string':
                if (! is_string($value)) {
                    return 'Must be text.';
                }
                if (isset($def['minLength']) && mb_strlen($value) < $def['minLength']) {
                    return "Must be at least {$def['minLength']} characters.";
                }
                if (isset($def['maxLength']) && mb_strlen($value) > $def['maxLength']) {
                    return "Must be at most {$def['maxLength']} characters.";
                }
                if (isset($def['pattern']) && @preg_match('~'.str_replace('~', '\~', $def['pattern']).'~u', $value) !== 1) {
                    return $def['x-pattern-message'] ?? 'Has an invalid format.';
                }
                if (isset($def['format']) && ($message = $this->format((string) $def['format'], $value)) !== null) {
                    return $message;
                }
                break;
            case 'integer':
            case 'number':
                if (is_string($value) || is_bool($value) || ! is_numeric($value) || ($type === 'integer' && ! is_int($value))) {
                    return $type === 'integer' ? 'Must be a whole number.' : 'Must be a number.';
                }
                if (isset($def['minimum']) && $value < $def['minimum']) {
                    return "Must be at least {$def['minimum']}.";
                }
                if (isset($def['maximum']) && $value > $def['maximum']) {
                    return "Must be at most {$def['maximum']}.";
                }
                break;
            case 'boolean':
                if (! is_bool($value)) {
                    return 'Must be true or false.';
                }
                break;
            case 'array':
                if (! is_array($value) || ! array_is_list($value)) {
                    return 'Must be a list.';
                }
                foreach ($value as $item) {
                    if (isset($def['items']) && ($m = $this->check($def['items'], $item)) !== null) {
                        return $m;
                    }
                }
                break;
            default:
                return 'Unsupported schema type.';
        }

        if (array_key_exists('const', $def) && $value !== $def['const']) {
            return 'This must be confirmed.';
        }
        if (isset($def['enum']) && ! in_array($value, $def['enum'], true)) {
            return 'Must be one of: '.implode(', ', array_map('strval', $def['enum'])).'.';
        }

        return null;
    }

    private function format(string $format, string $value): ?string
    {
        switch ($format) {
            case 'https-uri':
                $parts = parse_url($value);

                return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! empty($parts['host']) && empty($parts['user']) ? null : 'Must be an https:// address.';
            case 'uri':
                return filter_var($value, FILTER_VALIDATE_URL) !== false ? null : 'Must be a valid URL.';
            case 'email':
                return filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? null : 'Must be an email address.';
            case 'email-list':
                // One or more addresses separated by commas (semicolons and spaces are tolerated, like the sender does when it parses the list).
                $items = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $value) ?: []), fn (string $a): bool => $a !== ''));
                foreach ($items as $item) {
                    if (filter_var($item, FILTER_VALIDATE_EMAIL) === false) {
                        return 'Every recipient must be a valid e-mail address, separated by commas.';
                    }
                }

                return $items === [] ? 'Enter at least one e-mail address.' : null;
            case 'hostname':
                $ok = preg_match('/^(?=.{1,253}$)[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/', $value) === 1
                    || filter_var($value, FILTER_VALIDATE_IP) !== false;

                return $ok ? null : 'Must be a host name or IP address.';
        }

        return null;
    }
}

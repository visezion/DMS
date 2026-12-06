<?php

namespace App\Integrations\Contracts;

/**
 * Describes a connector: identity, what it can do, and the JSON-Schema (subset) of its configuration.
 *
 * Schema extensions understood by the UI generator: "x-secret": true marks a write-only field (stored encrypted,
 * never sent back to the browser), "x-placeholder", "x-help", "x-rows", "x-order".
 */
final class Manifest
{
    /**
     * @param  array<int,string>  $capabilities  notifier|siem_sink|webhook_sink|...
     * @param  array<string,mixed>  $schema  JSON-Schema (object) describing the config; secret fields carry "x-secret".
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $description,
        public readonly string $category,
        public readonly array $capabilities,
        public readonly array $schema,
        public readonly string $version = '1.0.0',
        public readonly string $minCore = '1.0.0',
    ) {
    }

    /**
     * @return array<int,string>
     */
    public function secretFields(): array
    {
        $out = [];
        foreach (($this->schema['properties'] ?? []) as $name => $def) {
            if (! empty($def['x-secret'])) {
                $out[] = (string) $name;
            }
        }

        return $out;
    }

    /**
     * @return array<int,string>
     */
    public function requiredFields(): array
    {
        return array_values(array_map('strval', $this->schema['required'] ?? []));
    }

    public function can(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }
}

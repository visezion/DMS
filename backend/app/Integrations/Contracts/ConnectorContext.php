<?php

namespace App\Integrations\Contracts;

/**
 * Everything a connector needs for one call: its plain config and its decrypted secrets. Secrets live only in memory
 * for the duration of the call and are excluded from var_dump/serialisation.
 */
final class ConnectorContext
{
    /**
     * @param  array<string,mixed>  $config
     * @param  array<string,mixed>  $secrets
     */
    public function __construct(
        public readonly string $instanceId,
        public readonly ?string $tenantId,
        private readonly array $config,
        private readonly array $secrets = [],
    ) {
    }

    public function config(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    public function secret(string $key, mixed $default = null): mixed
    {
        return $this->secrets[$key] ?? $default;
    }

    /**
     * @return array<string,mixed>
     */
    public function __debugInfo(): array
    {
        return ['instanceId' => $this->instanceId, 'tenantId' => $this->tenantId, 'config' => $this->config, 'secrets' => '[hidden]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('ConnectorContext must not be serialised.');
    }
}

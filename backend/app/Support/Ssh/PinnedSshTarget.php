<?php

namespace App\Support\Ssh;

use LogicException;

/**
 * Where and as whom to log in over SSH, with the host key pinned (SHA-256). Holds the private key, its passphrase and an
 * optional password in memory only; it can never be serialised (so it cannot end up in a queued job, a cache entry or a
 * log), the same rule as ConnectorContext and SambaToolTarget. `label` names the connection in error messages.
 */
final class PinnedSshTarget
{
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $user,
        public readonly string $hostKeySha256,
        #[\SensitiveParameter] private readonly string $privateKey = '',
        #[\SensitiveParameter] private readonly string $password = '',
        #[\SensitiveParameter] private readonly string $passphrase = '',
        public readonly string $label = 'the SSH connection',
    ) {
    }

    public function privateKey(): string
    {
        return $this->privateKey;
    }

    public function password(): string
    {
        return $this->password;
    }

    public function passphrase(): string
    {
        return $this->passphrase;
    }

    /** @return list<string> every secret, for scrubbing output */
    public function secrets(): array
    {
        return array_values(array_filter([$this->privateKey, $this->password, $this->passphrase], fn ($s) => strlen($s) >= 4));
    }

    public function __serialize(): array
    {
        throw new LogicException('An SSH target holds a private key and cannot be serialised.');
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'user' => $this->user, 'label' => $this->label];
    }
}

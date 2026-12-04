<?php

namespace App\Services\GroupPolicy\SambaTool;

use LogicException;

/**
 * Where and as whom samba-tool runs: on this server ("local") or on a Linux host reached by SSH ("ssh", usually a domain
 * controller, as a low-privilege user). Holds the GPO admin password and the SSH key in memory only; it can never be
 * serialised (so it cannot end up in a queued job, a cache entry or a log), the same rule as ConnectorContext.
 */
final class SambaToolTarget
{
    public const LOCAL = 'local';
    public const SSH = 'ssh';

    public function __construct(
        public readonly string $host,
        public readonly string $netbios,
        public readonly string $realm,
        public readonly string $user,
        #[\SensitiveParameter] private readonly string $password,
        public readonly string $toolPath,
        public readonly int $timeout,
        public readonly string $channel = self::LOCAL,
        public readonly string $sshHost = '',
        public readonly int $sshPort = 22,
        public readonly string $sshUser = '',
        public readonly string $sshHostKeySha256 = '',
        #[\SensitiveParameter] private readonly string $sshPrivateKey = '',
        #[\SensitiveParameter] private readonly string $sshPassword = '',
    ) {
    }

    public function password(): string
    {
        return $this->password;
    }

    public function sshPrivateKey(): string
    {
        return $this->sshPrivateKey;
    }

    public function sshPassword(): string
    {
        return $this->sshPassword;
    }

    /** @return list<string> every secret, for scrubbing output */
    public function secrets(): array
    {
        return array_values(array_filter([$this->password, $this->sshPassword], fn ($s) => strlen($s) >= 4));
    }

    public function __serialize(): array
    {
        throw new LogicException('A samba-tool target holds a password and cannot be serialised.');
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'netbios' => $this->netbios, 'realm' => $this->realm, 'user' => $this->user, 'toolPath' => $this->toolPath, 'channel' => $this->channel, 'sshHost' => $this->sshHost, 'sshUser' => $this->sshUser];
    }
}

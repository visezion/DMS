<?php

namespace App\Services\Network;

use InvalidArgumentException;

/** An IPv4 network. Small on purpose: parse, contains, size, broadcast. */
final class Ipv4Cidr
{
    private function __construct(public readonly int $network, public readonly int $prefix)
    {
    }

    public static function parse(string $text): self
    {
        $text = trim($text);
        if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $text, $m) !== 1) {
            throw new InvalidArgumentException('Use the form 192.168.10.0/24.');
        }
        $ip = NetworkRules::ipToInt($m[1]);
        $prefix = (int) $m[2];
        if ($ip === null || $prefix < 8 || $prefix > 32) {
            throw new InvalidArgumentException('Use an IPv4 network with a prefix between /8 and /32.');
        }

        return new self($ip & self::mask($prefix), $prefix);
    }

    public static function tryParse(string $text): ?self
    {
        try {
            return self::parse($text);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function mask(int $prefix): int
    {
        return $prefix === 0 ? 0 : (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
    }

    public function contains(string|int $ip): bool
    {
        $n = is_int($ip) ? $ip : NetworkRules::ipToInt($ip);

        return $n !== null && ($n & self::mask($this->prefix)) === $this->network;
    }

    public function broadcast(): int
    {
        return $this->network | (~self::mask($this->prefix) & 0xFFFFFFFF);
    }

    public function broadcastIp(): string
    {
        return NetworkRules::intToIp($this->broadcast());
    }

    /** Usable host addresses (network and broadcast excluded; none for /31 and /32). */
    public function hostCount(): int
    {
        return $this->prefix >= 31 ? 0 : (1 << (32 - $this->prefix)) - 2;
    }

    public function __toString(): string
    {
        return NetworkRules::intToIp($this->network).'/'.$this->prefix;
    }

    /** The /24 prefixes ("a.b.c") this network spans (at most 256 of them; a bigger network gives []). */
    public function slash24Prefixes(): array
    {
        if ($this->prefix > 24) {
            return [implode('.', array_slice(explode('.', NetworkRules::intToIp($this->network)), 0, 3))];
        }
        if ($this->prefix < 16) {
            return [];
        }
        $out = [];
        for ($n = $this->network; $n <= $this->broadcast(); $n += 256) {
            $out[] = implode('.', array_slice(explode('.', NetworkRules::intToIp($n)), 0, 3));
        }

        return $out;
    }
}

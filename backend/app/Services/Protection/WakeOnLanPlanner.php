<?php

namespace App\Services\Protection;

use App\Models\Device;
use App\Models\Network\NetworkSubnet;
use App\Services\Network\Ipv4Cidr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plans Wake-on-LAN delivery: which MAC to wake and which online device ("relay") in the same
 * subnet sends the magic packet. Uses only inventory the agent really reports:
 *
 *   tags.inventory.network.adapters[]  {name, description, status, mac "AABBCCDDEEFF", ips[]}
 *   tags.inventory.network.ip_addresses[]
 *   tags.inventory.windows_telemetry.basic_device_identity.{mac_addresses[] "AA-BB-..", ip_addresses[]}
 *   tags.inventory.windows_telemetry.network_telemetry.gateway[] {NextHop}
 *   tags.runtime_diagnostics.{ip_address, request_ip_address}
 *
 * The agent does not report prefix lengths, so "same subnet" means the same IPv4 /24 or the same
 * default gateway. When no suitable relay or MAC exists the plan fails with a precise reason; this class
 * never pretends a wake-up can happen.
 */
class WakeOnLanPlanner
{
    public const DEFAULT_PORT = 9;

    public function __construct(private readonly ProtectionSettings $settings)
    {
    }

    /**
     * @param  array<string,Device|null>  $relayCache  subnet key => relay, shared across targets of one request
     * @return array{ok:true,relay:Device,target:array{device_id:string,mac:string,broadcast:string,port:int}}
     *     |array{ok:false,skip:bool,code:string,reason:string}
     */
    public function plan(Device $target, int $port = self::DEFAULT_PORT, ?string $broadcastOverride = null, array &$relayCache = [], bool $knownOff = false): array
    {
        $offlineAfter = $this->settings->offlineAfterMinutes();
        // knownOff: DMS itself confirmed the shutdown (power schedule), so a check-in just before it does not mean the PC is still on.
        if (! $knownOff && ! ProtectionStatus::isOffline($target->last_seen_at, $offlineAfter)) {
            return $this->fail('target_online', 'The device checked in recently and is already online.', true);
        }

        $tags = is_array($target->tags) ? $target->tags : [];
        $macs = $this->macAddresses($tags);
        if ($macs === []) {
            return $this->fail('target_mac_unknown', 'No MAC address is known for this device because it has not reported network inventory.');
        }

        $ips = $this->ipv4Addresses($tags);
        if ($ips === []) {
            return $this->fail('target_network_unknown', 'No IPv4 address is known for this device, so a relay in the same subnet cannot be chosen.');
        }

        $subnets = array_values(array_unique(array_map(fn (string $ip) => self::subnetKey($ip), $ips)));
        $gateways = $this->gateways($tags);

        // The Network module knows real prefix lengths (a /23 or a /26): when the target sits in a known subnet, the relay must be inside it and the
        // directed broadcast is that subnet's broadcast. Without IPAM data the /24 / same-gateway inference above is all there is.
        $cidr = $this->knownSubnet($ips);
        if ($cidr !== null) {
            $subnets = array_values(array_unique(array_merge($subnets, $cidr->slash24Prefixes())));
        }

        $cacheKey = implode('|', $subnets).'#'.implode('|', $gateways).'#'.($cidr ?? '');
        if (! array_key_exists($cacheKey, $relayCache)) {
            $relayCache[$cacheKey] = $this->findRelay($target, $subnets, $gateways, $offlineAfter, $cidr);
        }
        $relay = $relayCache[$cacheKey];
        if (! $relay instanceof Device) {
            return $this->fail('no_relay_available', sprintf(
                'No online device in the same subnet (%s) is available to send the wake-up packet.',
                implode(', ', array_map(fn (string $s) => $s.'.0/24', $subnets))
            ));
        }

        $broadcast = $broadcastOverride ?? ($cidr?->broadcastIp() ?? $this->broadcastFor($subnets, $relay));

        return [
            'ok' => true,
            'relay' => $relay,
            'target' => [
                'device_id' => $target->id,
                'mac' => $macs[0],
                'broadcast' => $broadcast,
                'port' => $port,
            ],
        ];
    }

    /**
     * The network segment a PC sits in, as a label: its IPAM subnet (CIDR) when the Network module knows it, else the /24 "a.b.c.0/24" of its
     * first IPv4 address. Null when no address is known. Two PCs with the same label are in the same segment.
     *
     * @param  array<string,mixed>  $tags
     */
    public function segmentKey(array $tags): ?string
    {
        $ips = $this->ipv4Addresses($tags);
        if ($ips === []) {
            return null;
        }
        $cidr = $this->knownSubnet($ips);

        return $cidr !== null ? (string) $cidr : self::subnetKey($ips[0]).'.0/24';
    }

    /**
     * The IPAM subnet (Network module) that contains one of the target's addresses, when one is known and small enough to reason about (/20 to /30).
     *
     * @param  list<string>  $ips
     */
    private function knownSubnet(array $ips): ?Ipv4Cidr
    {
        try {
            if (! Schema::hasTable('network_subnets')) {
                return null;
            }
            $rows = NetworkSubnet::query()->where('prefix', '>=', 20)->where('prefix', '<=', 30)->orderByDesc('prefix')->get(['cidr']);
            foreach ($ips as $ip) {
                foreach ($rows as $row) {
                    $cidr = Ipv4Cidr::tryParse($row->cidr);
                    if ($cidr !== null && $cidr->contains($ip)) {
                        return $cidr;
                    }
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param  list<string>  $subnets  "a.b.c" prefixes
     * @param  list<string>  $gateways
     */
    private function findRelay(Device $target, array $subnets, array $gateways, int $offlineAfter, ?Ipv4Cidr $cidr = null): ?Device
    {
        $cutoff = ProtectionTime::now()->subMinutes(max(1, $offlineAfter));

        $query = Device::query()
            ->where('id', '!=', $target->id)
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '>=', $cutoff);
        if (! (bool) config('dms.standalone_mode', true) && $target->tenant_id !== null) {
            $query->where('tenant_id', $target->tenant_id);
        }

        // Narrow in SQL first: the inventory JSON can be large, so only devices that mention one of the
        // target's subnets anywhere in their tags are loaded and checked exactly in PHP.
        $textExpression = DB::getDriverName() === 'pgsql' ? 'CAST(tags AS TEXT)' : 'tags';
        $query->where(function ($q) use ($subnets, $textExpression): void {
            foreach ($subnets as $subnet) {
                $q->orWhereRaw($textExpression.' LIKE ?', ['%"'.$subnet.'.%']);
            }
        });

        $best = null;
        $bestScore = -1;
        foreach ($query->orderByDesc('last_seen_at')->limit(100)->get(['id', 'hostname', 'tags', 'last_seen_at', 'tenant_id', 'agent_version']) as $candidate) {
            $candidateTags = is_array($candidate->tags) ? $candidate->tags : [];
            $candidateSubnets = array_map(fn (string $ip) => self::subnetKey($ip), $this->ipv4Addresses($candidateTags));
            $sameSubnet = array_intersect($subnets, $candidateSubnets) !== [];
            if ($cidr !== null) {
                $sameSubnet = collect($this->ipv4Addresses($candidateTags))->contains(fn (string $ip) => $cidr->contains($ip));
            }
            $sameGateway = $gateways !== [] && array_intersect($gateways, $this->gateways($candidateTags)) !== [];
            if (! $sameSubnet && ! $sameGateway) {
                continue;
            }

            $score = ($sameSubnet ? 2 : 0) + ($sameGateway ? 1 : 0);
            if ($score > $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $subnets
     */
    private function broadcastFor(array $subnets, Device $relay): string
    {
        $relaySubnets = array_map(fn (string $ip) => self::subnetKey($ip), $this->ipv4Addresses(is_array($relay->tags) ? $relay->tags : []));
        $shared = array_values(array_intersect($subnets, $relaySubnets));

        return ($shared[0] ?? $subnets[0]).'.255';
    }

    /**
     * Best candidate first: wired physical adapters that carry an IPv4 address, then others, then the
     * identity list from the Windows telemetry.
     *
     * @param  array<string,mixed>  $tags
     * @return list<string> MACs as AA-BB-CC-DD-EE-FF
     */
    public function macAddresses(array $tags): array
    {
        $ranked = [];
        $adapters = data_get($tags, 'inventory.network.adapters', []);
        foreach (is_array($adapters) ? $adapters : [] as $adapter) {
            if (! is_array($adapter)) {
                continue;
            }
            $mac = self::normalizeMac($adapter['mac'] ?? null);
            if ($mac === null) {
                continue;
            }
            $description = strtolower(trim((string) ($adapter['name'] ?? '').' '.(string) ($adapter['description'] ?? '')));
            $virtual = preg_match('/virtual|vmware|hyper-v|vethernet|loopback|bluetooth|vpn|\btap\b|\btun\b|miniport|npcap|vbox/', $description) === 1;
            $wireless = preg_match('/wi-?fi|wireless|wlan|802\.11/', $description) === 1;
            $hasIp = $this->ipv4Addresses(['inventory' => ['network' => ['ip_addresses' => (array) ($adapter['ips'] ?? [])]]]) !== [];
            $ranked[$mac] = min($ranked[$mac] ?? PHP_INT_MAX, ($virtual ? 4 : 0) + ($wireless ? 2 : 0) + ($hasIp ? 0 : 1));
        }
        asort($ranked);
        $macs = array_keys($ranked);

        $identity = data_get($tags, 'inventory.windows_telemetry.basic_device_identity.mac_addresses', []);
        foreach (is_array($identity) ? $identity : [] as $raw) {
            $mac = self::normalizeMac($raw);
            if ($mac !== null && ! in_array($mac, $macs, true)) {
                $macs[] = $mac;
            }
        }

        return array_values($macs);
    }

    /**
     * @param  array<string,mixed>  $tags
     * @return list<string>
     */
    public function ipv4Addresses(array $tags): array
    {
        $candidates = [];
        foreach ((array) data_get($tags, 'inventory.network.adapters', []) as $adapter) {
            foreach (is_array($adapter) ? (array) ($adapter['ips'] ?? []) : [] as $ip) {
                $candidates[] = $ip;
            }
        }
        foreach ((array) data_get($tags, 'inventory.network.ip_addresses', []) as $ip) {
            $candidates[] = $ip;
        }
        foreach ((array) data_get($tags, 'inventory.windows_telemetry.basic_device_identity.ip_addresses', []) as $ip) {
            $candidates[] = $ip;
        }
        $candidates[] = data_get($tags, 'runtime_diagnostics.ip_address');
        $candidates[] = data_get($tags, 'runtime_diagnostics.request_ip_address');

        $ips = [];
        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $ip = trim($candidate);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                continue;
            }
            if (str_starts_with($ip, '127.') || str_starts_with($ip, '169.254.') || str_starts_with($ip, '0.')) {
                continue;
            }
            $ips[$ip] = $ip;
        }

        return array_values($ips);
    }

    /**
     * @param  array<string,mixed>  $tags
     * @return list<string>
     */
    private function gateways(array $tags): array
    {
        $gateways = [];
        foreach ((array) data_get($tags, 'inventory.windows_telemetry.network_telemetry.gateway', []) as $route) {
            $hop = is_array($route) ? ($route['NextHop'] ?? null) : null;
            if (is_string($hop) && filter_var($hop, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $hop !== '0.0.0.0') {
                $gateways[$hop] = $hop;
            }
        }

        return array_values($gateways);
    }

    public static function normalizeMac(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $hex = strtoupper((string) preg_replace('/[^0-9A-Fa-f]/', '', $value));
        if (strlen($hex) !== 12 || $hex === '000000000000' || $hex === 'FFFFFFFFFFFF') {
            return null;
        }
        // Multicast addresses (least-significant bit of the first octet) cannot identify a NIC.
        if ((hexdec(substr($hex, 0, 2)) & 1) === 1) {
            return null;
        }

        return implode('-', str_split($hex, 2));
    }

    /**
     * "a.b.c" prefix of an IPv4 address (the /24 the agent's inventory allows us to infer).
     */
    public static function subnetKey(string $ip): string
    {
        $octets = explode('.', $ip);

        return implode('.', array_slice($octets, 0, 3));
    }

    /**
     * @return array{ok:false,skip:bool,code:string,reason:string}
     */
    private function fail(string $code, string $reason, bool $skip = false): array
    {
        return ['ok' => false, 'skip' => $skip, 'code' => $code, 'reason' => $reason];
    }
}

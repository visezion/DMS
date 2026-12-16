<?php

namespace App\Support\Protection;

/**
 * Finds the network adapter that carries the traffic between a PC and DMS and says whether it is a VPN adapter.
 *
 * A PC that reaches DMS only through a VPN stays offline in DMS after every protected restart until someone signs in and connects
 * the VPN (the protected Windows starts clean, and most VPN clients connect only after a user signs in). Native Protection installs
 * therefore get a warning before they start.
 *
 * Input is the device's `tags`: `inventory.network.adapters[] {name, description, status, mac, ips[]}` and the request IP that the
 * check-in merged into `runtime_diagnostics.request_ip_address` (or `runtime_diagnostics.network.request_ip`).
 * The adapter is the one whose `ips` contain that request IP; when none does, the adapter that is Up and has a real IPv4 address.
 */
final class VpnAdapterDetector
{
    private const VPN_PATTERN = '/vpn|fortinet|anyconnect|globalprotect|wireguard|openvpn|tap-windows|pangp|zscaler/i';

    /**
     * @param  array<string,mixed>|null  $tags
     * @return array{name:string,description:string,matched_by:string}|null the VPN adapter, or null when the carrying adapter is not a VPN (or unknown)
     */
    public static function detect(?array $tags): ?array
    {
        $adapters = [];
        foreach ((array) data_get($tags, 'inventory.network.adapters', []) as $adapter) {
            if (is_array($adapter)) {
                $adapters[] = $adapter;
            }
        }
        if ($adapters === []) {
            return null;
        }

        $requestIp = trim((string) (data_get($tags, 'runtime_diagnostics.request_ip_address') ?: data_get($tags, 'runtime_diagnostics.network.request_ip') ?: ''));
        $carrier = null;
        $by = 'request_ip';
        if ($requestIp !== '') {
            foreach ($adapters as $adapter) {
                if (in_array($requestIp, array_map('strval', (array) ($adapter['ips'] ?? [])), true)) {
                    $carrier = $adapter;
                    break;
                }
            }
        }
        if ($carrier === null) {
            $by = 'up_adapter';
            foreach ($adapters as $adapter) {
                $up = strtolower((string) ($adapter['status'] ?? '')) === 'up';
                if ($up && self::hasRealIpv4((array) ($adapter['ips'] ?? []))) {
                    $carrier = $adapter;
                    break;
                }
            }
        }
        if ($carrier === null) {
            return null;
        }

        $name = (string) ($carrier['name'] ?? '');
        $description = (string) ($carrier['description'] ?? '');

        return preg_match(self::VPN_PATTERN, $name.' '.$description) === 1
            ? ['name' => $name, 'description' => $description, 'matched_by' => $by]
            : null;
    }

    /**
     * @param  array<int,mixed>  $ips
     */
    private static function hasRealIpv4(array $ips): bool
    {
        foreach ($ips as $ip) {
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                && ! str_starts_with($ip, '169.254.') && ! str_starts_with($ip, '127.') && $ip !== '0.0.0.0') {
                return true;
            }
        }

        return false;
    }
}

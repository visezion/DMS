<?php

namespace App\Services\Identity\Logon;

/**
 * The PowerShell one-liner that joins a Windows computer to the Samba AD domain, built from the Samba AD connector settings (realm, NetBIOS
 * name, domain controllers). It never contains a password: Add-Computer asks for it. Every value is checked against a strict pattern before it
 * goes into the command, so a connector setting cannot inject PowerShell.
 */
final class DomainJoinCommand
{
    /**
     * @param  list<string>  $dcHosts  the connector's domain controllers (IP addresses or names)
     * @param  callable(string):list<string>|null  $resolve  name -> IPv4 addresses (default gethostbynamel); used only for DCs given by name
     * @return array{domain:string,netbios:string,account:string,dns:list<string>,command:string,check:string}|null null when the realm is unusable
     */
    public static function build(string $realm, string $netbios, array $dcHosts, ?callable $resolve = null): ?array
    {
        $domain = strtolower(trim($realm));
        if (preg_match('/^(?=.{3,253}$)[a-z0-9-]+(\.[a-z0-9-]+)+$/', $domain) !== 1) {
            return null;
        }
        $netbios = strtoupper(trim($netbios));
        if (preg_match('/^[A-Z0-9-]{1,15}$/', $netbios) !== 1) {
            $netbios = strtoupper(substr(explode('.', $domain)[0], 0, 15));
        }
        $account = $netbios.'\\Administrator';

        // Windows finds the domain through DNS, so the computer must ask the domain controllers (Samba's internal DNS).
        $resolve ??= static fn (string $name): array => gethostbynamel($name) ?: [];
        $dns = [];
        foreach ($dcHosts as $host) {
            $host = trim($host);
            $ips = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? [$host] : (preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host) === 1 ? $resolve($host) : []);
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && ! in_array($ip, $dns, true)) {
                    $dns[] = $ip;
                }
            }
        }

        $join = "Add-Computer -DomainName {$domain} -Credential {$account} -Restart";
        $command = $dns === []
            ? $join
            : "Get-NetAdapter | Where-Object Status -eq 'Up' | Set-DnsClientServerAddress -ServerAddresses ".implode(',', $dns)."; {$join}";

        return ['domain' => $domain, 'netbios' => $netbios, 'account' => $account, 'dns' => $dns, 'command' => $command, 'check' => "Resolve-DnsName {$domain}"];
    }
}

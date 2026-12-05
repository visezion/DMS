<?php

namespace App\Services\Network;

use App\Models\Network\NetworkMacPort;
use App\Models\Network\NetworkPort;
use App\Models\Network\NetworkSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores a network_snmp_poll result: the switch's own details, its ports (status, speed, counters and the rate since the last poll), the LLDP neighbour
 * of each port and the MAC to port/VLAN forwarding table. The forwarding table is replaced as a whole on every successful poll.
 */
class SwitchIngestor
{
    public const MAX_FDB = 20000;
    public const MAX_PORTS = 2000;

    /**
     * @param  array<string,mixed>  $result
     * @return array{ports:int,neighbors:int,macs:int}
     */
    public function ingest(NetworkSwitch $switch, array $result): array
    {
        $now = now();
        $stats = ['ports' => 0, 'neighbors' => 0, 'macs' => 0];

        DB::transaction(function () use ($switch, $result, $now, &$stats): void {
            $system = is_array($result['system'] ?? null) ? $result['system'] : [];
            $switch->forceFill([
                'sys_name' => $this->text($system['name'] ?? null, 253) ?? $switch->sys_name,
                'sys_descr' => $this->text($system['descr'] ?? null, 512) ?? $switch->sys_descr,
                'sys_uptime_seconds' => isset($system['uptime_seconds']) && is_numeric($system['uptime_seconds']) ? max(0, (int) $system['uptime_seconds']) : $switch->sys_uptime_seconds,
                'last_polled_at' => $now,
                'last_attempt_at' => $now,
                'last_poll_status' => 'ok',
                'last_error' => null,
                'warnings' => array_values(array_filter(array_map(fn ($w) => is_string($w) ? mb_substr($w, 0, 300) : null, (array) ($result['warnings'] ?? [])))),
            ])->save();

            $neighbors = $this->neighbourMap((array) ($result['neighbors'] ?? []));
            $seenIf = [];
            foreach (array_slice((array) ($result['interfaces'] ?? []), 0, self::MAX_PORTS) as $row) {
                if (! is_array($row) || ! isset($row['if_index']) || ! is_numeric($row['if_index'])) {
                    continue;
                }
                $ifIndex = (int) $row['if_index'];
                $seenIf[] = $ifIndex;
                $port = NetworkPort::query()->where('switch_id', $switch->id)->where('if_index', $ifIndex)->first()
                    ?? new NetworkPort(['id' => (string) Str::orderedUuid(), 'switch_id' => $switch->id, 'if_index' => $ifIndex]);

                [$inBps, $outBps] = $this->rates($port, $row, $now);
                $n = $neighbors[$ifIndex] ?? null;
                $port->forceFill([
                    'name' => $this->text($row['name'] ?? $row['descr'] ?? null, 128),
                    'alias' => $this->text($row['alias'] ?? null, 128),
                    'speed_mbps' => isset($row['speed_mbps']) && is_numeric($row['speed_mbps']) ? (int) $row['speed_mbps'] : null,
                    'admin_status' => $this->text($row['admin_status'] ?? null, 16),
                    'oper_status' => $this->text($row['oper_status'] ?? null, 16),
                    'in_octets' => $this->counter($row['in_octets'] ?? null),
                    'out_octets' => $this->counter($row['out_octets'] ?? null),
                    'in_bps' => $inBps,
                    'out_bps' => $outBps,
                    'neighbor_name' => $n['name'] ?? null,
                    'neighbor_port' => $n['port'] ?? null,
                    'neighbor_chassis' => $n['chassis'] ?? null,
                    'polled_at' => $now,
                ])->save();
                $stats['ports']++;
                $stats['neighbors'] += $n !== null ? 1 : 0;
            }
            if ($seenIf !== []) {
                NetworkPort::query()->where('switch_id', $switch->id)->whereNotIn('if_index', $seenIf)->delete();
            }

            if (array_key_exists('fdb', $result) && is_array($result['fdb'])) {
                NetworkMacPort::query()->where('switch_id', $switch->id)->delete();
                $rows = [];
                foreach (array_slice($result['fdb'], 0, self::MAX_FDB) as $entry) {
                    $mac = is_array($entry) ? NetworkRules::normalizeMac($entry['mac'] ?? null) : null;
                    if ($mac === null || ! isset($entry['if_index']) || ! is_numeric($entry['if_index'])) {
                        continue;
                    }
                    $vlan = isset($entry['vlan']) && is_numeric($entry['vlan']) && (int) $entry['vlan'] > 0 && (int) $entry['vlan'] < 4095 ? (int) $entry['vlan'] : 0;
                    $rows[$mac.'|'.$vlan] = [
                        'id' => (string) Str::orderedUuid(), 'tenant_id' => $switch->tenant_id, 'switch_id' => $switch->id,
                        'if_index' => (int) $entry['if_index'], 'mac' => $mac, 'vlan_key' => $vlan, 'seen_at' => $now,
                    ];
                }
                foreach (array_chunk(array_values($rows), 300) as $chunk) {
                    NetworkMacPort::query()->insert($chunk);
                }
                $stats['macs'] = count($rows);
            }
        });

        return $stats;
    }

    public function recordFailure(NetworkSwitch $switch, string $message): void
    {
        $switch->forceFill([
            'last_attempt_at' => now(), 'last_poll_status' => 'failed', 'last_error' => mb_substr($message, 0, 500),
        ])->save();
    }

    /**
     * @param  list<mixed>  $rows
     * @return array<int,array{name:?string,port:?string,chassis:?string}> local port (ifIndex) => neighbour
     */
    private function neighbourMap(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['local_port']) || ! is_numeric($row['local_port'])) {
                continue;
            }
            $map[(int) $row['local_port']] ??= [
                'name' => $this->text($row['system_name'] ?? null, 253),
                'port' => $this->text($row['port_description'] ?? $row['port_id'] ?? null, 128) ?? $this->text($row['port_id'] ?? null, 128),
                'chassis' => $this->text($row['chassis_id'] ?? null, 128),
            ];
        }

        return $map;
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array{0:?int,1:?int}
     */
    private function rates(NetworkPort $port, array $row, $now): array
    {
        if ($port->polled_at === null) {
            return [null, null];
        }
        $seconds = $port->polled_at->diffInSeconds($now);
        if ($seconds < 1) {
            return [null, null];
        }
        $in = $this->counter($row['in_octets'] ?? null);
        $out = $this->counter($row['out_octets'] ?? null);
        $rate = fn (?int $now2, $before): ?int => ($now2 !== null && $before !== null && $now2 >= (int) $before) ? (int) round((($now2 - (int) $before) * 8) / $seconds) : null;

        return [$rate($in, $port->in_octets), $rate($out, $port->out_octets)];
    }

    private function counter(mixed $v): ?int
    {
        return is_numeric($v) && $v >= 0 ? (int) $v : null;
    }

    private function text(mixed $v, int $max): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $v = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}

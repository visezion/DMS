<?php

namespace App\Services\Remote;

use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\Remote\RemoteDeviceLink;
use App\Services\AuditLogger;
use App\Services\Protection\WakeOnLanPlanner;
use Illuminate\Support\Str;
use Throwable;

/**
 * Links DMS devices to the entry the remote tool has for the same computer. Automatic matching only ever writes "suggested"
 * links (hostname, MAC address or serial number); nobody can start a session through a suggestion. A person confirms it, or
 * sets the link by hand. Confirming a MeshCentral link also fills the legacy `devices.meshcentral_device_id` column.
 */
class RemoteMappingService
{
    public function __construct(
        private readonly RemoteProviders $providers,
        private readonly AuditLogger $audit,
        private readonly WakeOnLanPlanner $network,
    ) {
    }

    /**
     * Ask the tool for its devices and create suggested links for matching DMS devices that have no link yet.
     *
     * @return array{listed:int,suggested:int,already_linked:int,unmatched:int,ambiguous:int}
     *
     * @throws RemoteException
     */
    public function suggest(ConnectorInstance $instance, ?int $userId = null): array
    {
        $provider = $this->providers->provider($instance);
        try {
            $remote = $provider->listDevices($this->providers->context($instance));
        } catch (Throwable $e) {
            throw new RemoteException('connector_failed', $this->providers->scrub($instance, $e->getMessage()), 502);
        }
        $devices = Device::query()->get();
        $byHost = [];
        $byMac = [];
        $bySerial = [];
        foreach ($devices as $d) {
            $byHost[self::hostKey((string) $d->hostname)][] = $d;
            foreach ($this->network->macAddresses((array) ($d->tags ?? [])) as $mac) {
                $byMac[self::macKey($mac)][] = $d;
            }
            if (trim((string) $d->serial_number) !== '') {
                $bySerial[strtolower(trim((string) $d->serial_number))][] = $d;
            }
        }
        $linkedDevice = RemoteDeviceLink::query()->where('provider', $instance->connector)->pluck('device_id')->flip();
        $linkedExternal = RemoteDeviceLink::query()->where('provider', $instance->connector)->pluck('external_id')->flip();
        $stats = ['listed' => count($remote), 'suggested' => 0, 'already_linked' => 0, 'unmatched' => 0, 'ambiguous' => 0];
        foreach ($remote as $r) {
            if ($linkedExternal->has($r['id'])) {
                $stats['already_linked']++;

                continue;
            }
            [$method, $matches] = $this->match($r, $byMac, $bySerial, $byHost);
            $matches = array_values(array_filter($matches, fn (Device $d): bool => ! $linkedDevice->has($d->id)));
            if ($matches === []) {
                $stats['unmatched']++;

                continue;
            }
            if (count($matches) > 1) {
                $stats['ambiguous']++;

                continue;
            }
            $device = $matches[0];
            RemoteDeviceLink::query()->create([
                'id' => (string) Str::uuid(), 'device_id' => $device->id, 'provider' => $instance->connector, 'connector_instance_id' => $instance->id,
                'external_id' => $r['id'], 'external_name' => mb_substr((string) $r['name'], 0, 255), 'match_method' => $method, 'status' => 'suggested',
            ]);
            $linkedDevice->put($device->id, 0);
            $stats['suggested']++;
        }
        $this->audit->log('remote.links.suggested', 'connector_instance', (string) $instance->id, null, $stats + ['provider' => $instance->connector], $userId);

        return $stats;
    }

    /**
     * @param  array<string,mixed>  $r  remote device
     * @return array{0:string,1:array<int,Device>}
     */
    private function match(array $r, array $byMac, array $bySerial, array $byHost): array
    {
        if (is_string($r['mac'] ?? null) && ($mac = WakeOnLanPlanner::normalizeMac($r['mac'])) !== null && isset($byMac[self::macKey($mac)])) {
            return ['mac', $byMac[self::macKey($mac)]];
        }
        if (trim((string) ($r['serial'] ?? '')) !== '' && isset($bySerial[strtolower(trim((string) $r['serial']))])) {
            return ['serial', $bySerial[strtolower(trim((string) $r['serial']))]];
        }
        foreach ([$r['name'] ?? '', $r['host'] ?? ''] as $name) {
            if (trim((string) $name) !== '' && isset($byHost[self::hostKey((string) $name)])) {
                return ['hostname', $byHost[self::hostKey((string) $name)]];
            }
        }

        return ['hostname', []];
    }

    public function confirm(RemoteDeviceLink $link, ?int $userId): RemoteDeviceLink
    {
        $link->update(['status' => 'confirmed', 'confirmed_by' => $userId, 'confirmed_at' => now()]);
        $this->syncLegacyColumn($link);
        $this->audit->log('remote.link.confirmed', 'remote_device_link', (string) $link->id, null, ['device_id' => $link->device_id, 'provider' => $link->provider, 'match_method' => $link->match_method], $userId);

        return $link;
    }

    /**
     * Set or replace the link of one device and provider by hand (always confirmed).
     *
     * @param  array<string,mixed>  $settings  Guacamole: protocol, host, port
     */
    public function setManual(Device $device, string $provider, string $externalId, ?string $name, array $settings, ?int $userId): RemoteDeviceLink
    {
        if (! isset(RemoteProviders::PROVIDERS[$provider])) {
            throw new RemoteException('provider', 'Unknown remote tool.');
        }
        $externalId = trim($externalId);
        if ($provider === 'meshcentral' && ! preg_match('#^node/[A-Za-z0-9@$/_-]{3,120}$#', $externalId)) {
            throw new RemoteException('mesh_id', 'A MeshCentral device id looks like node//AbCd... (copy it from the device\'s page in MeshCentral).');
        }
        if ($provider === 'rustdesk' && ! preg_match('/^[A-Za-z0-9_-]{4,40}$/', $externalId)) {
            throw new RemoteException('rustdesk_id', 'A RustDesk ID is made of letters and digits (usually 9 digits).');
        }
        if ($provider === 'guacamole') {
            $host = trim((string) ($settings['host'] ?? ''));
            if ($host === '' || ! preg_match('/^[A-Za-z0-9.:_-]{1,253}$/', $host)) {
                throw new RemoteException('guac_host', 'Enter the computer\'s name or IP address as the Guacamole server reaches it.');
            }
            $settings = ['host' => $host, 'port' => isset($settings['port']) && $settings['port'] !== '' ? max(1, min(65535, (int) $settings['port'])) : null];
            $externalId = '';
        }
        $instance = $this->providers->instance($provider);
        $link = RemoteDeviceLink::query()->where('device_id', $device->id)->where('provider', $provider)->first();
        $values = [
            'connector_instance_id' => $instance?->id, 'external_id' => $externalId !== '' ? $externalId : ($link?->external_id), 'external_name' => $name !== null ? mb_substr($name, 0, 255) : ($link?->external_name ?? $device->hostname),
            'match_method' => 'manual', 'status' => 'confirmed', 'settings' => $settings ?: null, 'confirmed_by' => $userId, 'confirmed_at' => now(),
        ];
        if ($link) {
            $link->update($values);
        } else {
            $link = RemoteDeviceLink::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'provider' => $provider] + $values);
        }
        $this->syncLegacyColumn($link);
        $this->audit->log('remote.link.set', 'remote_device_link', (string) $link->id, null, ['device_id' => $device->id, 'provider' => $provider, 'external_id' => $link->external_id], $userId);

        return $link;
    }

    public function remove(RemoteDeviceLink $link, ?int $userId): void
    {
        $facts = ['device_id' => $link->device_id, 'provider' => $link->provider, 'external_id' => $link->external_id];
        if ($link->provider === 'meshcentral') {
            Device::query()->whereKey($link->device_id)->where('meshcentral_device_id', $link->external_id)->update(['meshcentral_device_id' => null]);
        }
        $id = (string) $link->id;
        $link->delete();
        $this->audit->log('remote.link.removed', 'remote_device_link', $id, $facts, null, $userId);
    }

    private function syncLegacyColumn(RemoteDeviceLink $link): void
    {
        if ($link->provider === 'meshcentral' && $link->status === 'confirmed' && $link->external_id) {
            Device::query()->whereKey($link->device_id)->update(['meshcentral_device_id' => $link->external_id]);
        }
    }

    private static function hostKey(string $name): string
    {
        return strtolower(explode('.', trim($name))[0]);
    }

    private static function macKey(string $mac): string
    {
        return strtolower(preg_replace('/[^0-9a-f]/i', '', $mac) ?? '');
    }
}

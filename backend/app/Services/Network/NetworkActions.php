<?php

namespace App\Services\Network;

use App\Models\Network\NetworkAddress;
use App\Models\User;
use App\Services\Assets\AssetRegistry;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** What a person can decide about an unknown device. Every decision is audited. "Enroll" is not an action here: installing the agent needs the device itself. */
class NetworkActions
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function ignore(NetworkAddress $address, ?User $actor, ?string $note = null): void
    {
        $this->setStatus($address, NetworkRules::STATUS_IGNORED, $actor, 'network.address.ignored', $note);
    }

    public function unignore(NetworkAddress $address, ?User $actor): void
    {
        if ($address->status === NetworkRules::STATUS_IGNORED) {
            $this->setStatus($address, NetworkRules::STATUS_UNKNOWN, $actor, 'network.address.unignored', null);
        }
    }

    public static function assetsAvailable(): bool
    {
        return class_exists(AssetRegistry::class) && Schema::hasTable('assets');
    }

    /** Creates an asset-register entry (kind "network equipment" unless told otherwise) from what was seen, and links the address to it. */
    public function createAsset(NetworkAddress $address, ?User $actor, string $kind = 'other', ?string $name = null): string
    {
        if (! self::assetsAvailable()) {
            throw new RuntimeException('The asset register is not available on this installation.');
        }
        if ($address->asset_id !== null) {
            throw new RuntimeException('This device already has an asset record.');
        }
        $asset = app(AssetRegistry::class)->create([
            'name' => $name ?: ($address->hostname ?: ($address->vendor ? $address->vendor.' device' : 'Device '.$address->ip)),
            'kind' => $kind,
            'manufacturer' => $address->vendor,
            'status' => 'deployed',
            'notes' => 'Found on the network by DMS: IP '.$address->ip.', MAC '.($address->mac ?? 'unknown').'.',
            'specs' => ['network' => ['ip' => $address->ip, 'mac' => $address->mac]],
        ], $actor);
        $address->forceFill(['asset_id' => $asset->id, 'status' => NetworkRules::STATUS_ASSET])->save();
        $this->audit->log('network.address.asset_created', 'network_address', $address->id, null, ['asset_id' => $asset->id, 'ip' => $address->ip, 'mac' => $address->mac], $actor?->id);

        return (string) $asset->id;
    }

    private function setStatus(NetworkAddress $address, string $status, ?User $actor, string $action, ?string $note): void
    {
        $before = ['status' => $address->status];
        $address->forceFill(['status' => $status] + ($note !== null ? ['note' => mb_substr($note, 0, 500)] : []))->save();
        $this->audit->log($action, 'network_address', $address->id, $before, ['status' => $status, 'ip' => $address->ip, 'mac' => $address->mac], $actor?->id);
    }
}

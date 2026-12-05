<?php

namespace App\Services\Assets;

use App\Models\Assets\Asset;
use App\Models\Assets\AssetEvent;
use App\Models\Identity\DirectoryUser;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates and changes assets and writes the append-only lifecycle history. Every change of status, condition,
 * assignment, location, purchase or warranty data produces an event with the old and new values.
 */
class AssetRegistry
{
    /** Fields a person may edit, and the event type a change of each one produces. */
    private const TRACKED = [
        'status' => 'status', 'condition' => 'condition',
        'site' => 'moved', 'building' => 'moved', 'room' => 'moved',
        'supplier' => 'purchase', 'purchase_date' => 'purchase', 'purchase_cost' => 'purchase', 'currency' => 'purchase',
        'invoice_ref' => 'purchase', 'warranty_end' => 'purchase', 'warranty_provider' => 'purchase',
    ];

    private const PLAIN = ['name', 'kind', 'manufacturer', 'model', 'serial_number', 'notes'];

    /** Hardware fields the agent inventory fills; a person's edit of one is kept (manual override). */
    public const INVENTORY_FIELDS = ['manufacturer', 'model', 'serial_number'];

    public function nextTag(): string
    {
        $max = 0;
        foreach (Asset::query()->withoutGlobalScopes()->where('asset_tag', 'like', 'AST-%')->pluck('asset_tag') as $tag) {
            if (preg_match('/^AST-(\d+)$/', (string) $tag, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return 'AST-'.str_pad((string) ($max + 1), 5, '0', STR_PAD_LEFT);
    }

    /** @param array<string,mixed> $data */
    public function create(array $data, ?User $actor = null, ?string $tenantId = null): Asset
    {
        $data = $this->clean($data);
        $tag = trim((string) ($data['asset_tag'] ?? ''));
        unset($data['asset_tag']);

        return DB::transaction(function () use ($data, $tag, $actor, $tenantId): Asset {
            $asset = new Asset($data + ['kind' => 'computer', 'status' => 'in_stock']);
            $asset->asset_tag = $tag !== '' ? $tag : $this->nextTag();
            if ($tenantId !== null) {
                $asset->tenant_id = $tenantId;
            }
            $asset->save();
            $this->log($asset, 'created', 'Asset registered ('.($asset->name ?: $asset->asset_tag).').', ['source' => $actor ? 'manual' : 'automatic'], $actor);
            if (! empty($data['assigned_directory_user_id']) || ! empty($data['assigned_label'])) {
                $this->log($asset, 'assigned', 'Assigned to '.($asset->assigned_label ?: 'a person').'.', [], $actor);
            }

            return $asset;
        });
    }

    /**
     * @param  array<string,mixed>  $changes
     * @return array<string,array{from:mixed,to:mixed}> what changed
     */
    public function update(Asset $asset, array $changes, ?User $actor = null): array
    {
        $changes = $this->clean($changes);
        $diff = [];
        DB::transaction(function () use ($asset, $changes, $actor, &$diff): void {
            $overrides = (array) ($asset->manual_overrides ?? []);
            foreach ($changes as $field => $value) {
                if (! (isset(self::TRACKED[$field]) || in_array($field, self::PLAIN, true))) {
                    continue;
                }
                $old = $asset->getAttribute($field);
                $oldComparable = $old instanceof CarbonInterface ? $old->toDateString() : ($old === null ? null : (string) $old);
                if ($field === 'purchase_cost' && $oldComparable !== null && $value !== null && is_numeric($value)) {
                    $same = abs((float) $oldComparable - (float) $value) < 0.005;
                } else {
                    $same = $oldComparable === ($value === null ? null : (string) $value);
                }
                if ($same) {
                    continue;
                }
                $diff[$field] = ['from' => $oldComparable, 'to' => $value];
                $asset->setAttribute($field, $value);
                if ($asset->device_id !== null && in_array($field, self::INVENTORY_FIELDS, true)) {
                    $overrides[$field] = true;
                }
            }
            $asset->manual_overrides = $overrides === [] ? null : $overrides;
            if (isset($diff['status']) && in_array($diff['status']['to'], ['retired', 'disposed'], true) && $asset->retired_at === null) {
                $asset->retired_at = now();
            }
            $asset->save();
            $grouped = [];
            foreach ($diff as $field => $change) {
                $grouped[self::TRACKED[$field] ?? 'note'][$field] = $change;
            }
            foreach ($grouped as $type => $fields) {
                $this->log($asset, $type, $this->summarise($type, $fields), ['changes' => $fields], $actor);
            }
        });

        return $diff;
    }

    public function assign(Asset $asset, ?string $directoryUserId, ?string $label, ?User $actor = null): void
    {
        $person = $directoryUserId !== null && $directoryUserId !== '' ? DirectoryUser::query()->find($directoryUserId) : null;
        $newLabel = $person ? ($person->display_name ?: $person->username) : (trim((string) $label) !== '' ? trim((string) $label) : null);
        $oldLabel = $asset->assigned_label;
        $newId = $person?->id;
        if ($asset->assigned_directory_user_id === $newId && $oldLabel === $newLabel) {
            return;
        }
        DB::transaction(function () use ($asset, $newId, $newLabel, $oldLabel, $actor): void {
            $asset->forceFill(['assigned_directory_user_id' => $newId, 'assigned_label' => $newLabel]);
            if ($newLabel !== null && $asset->status === 'in_stock') {
                $asset->status = 'deployed';
            }
            if ($newLabel === null && $asset->status === 'deployed') {
                $asset->status = 'in_stock';
            }
            $asset->save();
            $this->log($asset, $newLabel !== null ? 'assigned' : 'unassigned', $newLabel !== null ? "Assigned to {$newLabel}." : 'Returned to stock'.($oldLabel ? " (was {$oldLabel})" : '').'.', ['from' => $oldLabel, 'to' => $newLabel], $actor);
        });
    }

    /** Records a repair or maintenance entry; a repair that starts puts the asset in repair, one that ends releases it. */
    public function logService(Asset $asset, string $type, string $summary, ?string $outcome, ?User $actor = null, ?CarbonInterface $when = null): void
    {
        $type = $type === 'repair' ? 'repair' : 'maintenance';
        DB::transaction(function () use ($asset, $type, $summary, $outcome, $actor, $when): void {
            $this->log($asset, $type, $summary, ['outcome' => $outcome], $actor, $when);
            if ($type === 'repair' && $outcome === 'started' && $asset->status !== 'in_repair') {
                $from = $asset->status;
                $asset->update(['status' => 'in_repair']);
                $this->log($asset, 'status', 'Status changed from '.(Asset::STATUSES[$from] ?? $from).' to In repair.', ['changes' => ['status' => ['from' => $from, 'to' => 'in_repair']]], $actor, $when);
            } elseif ($type === 'repair' && $outcome === 'completed' && $asset->status === 'in_repair') {
                $to = $asset->assigned_label ? 'deployed' : 'in_stock';
                $asset->update(['status' => $to]);
                $this->log($asset, 'status', 'Status changed from In repair to '.Asset::STATUSES[$to].'.', ['changes' => ['status' => ['from' => 'in_repair', 'to' => $to]]], $actor, $when);
            }
        });
    }

    public function retire(Asset $asset, string $final, ?string $method, ?string $note, ?User $actor = null): void
    {
        $final = in_array($final, ['retired', 'disposed'], true) ? $final : 'retired';
        DB::transaction(function () use ($asset, $final, $method, $note, $actor): void {
            $from = $asset->status;
            $asset->forceFill([
                'status' => $final, 'retired_at' => $asset->retired_at ?? now(),
                'disposal_method' => $method !== null && trim($method) !== '' ? trim($method) : $asset->disposal_method,
                'assigned_directory_user_id' => null, 'assigned_label' => null,
            ])->save();
            $this->log($asset, $final, ucfirst($final).($method ? " ({$method})" : '').($note ? ': '.$note : '.'), ['from' => $from, 'method' => $method], $actor);
        });
    }

    /** @param array<string,mixed> $details */
    public function log(Asset $asset, string $type, string $summary, array $details = [], ?User $actor = null, ?CarbonInterface $when = null): AssetEvent
    {
        return AssetEvent::query()->create([
            'id' => (string) Str::orderedUuid(),
            'tenant_id' => $asset->tenant_id,
            'asset_id' => $asset->id,
            'type' => $type,
            'summary' => mb_substr($summary, 0, 500),
            'details' => $details === [] ? null : $details,
            'actor_user_id' => $actor?->id,
            'actor_label' => $actor?->name ?? 'DMS',
            'occurred_at' => $when ?? now(),
            'created_at' => now(),
        ]);
    }

    /** @param array<string,array{from:mixed,to:mixed}> $fields */
    private function summarise(string $type, array $fields): string
    {
        $parts = [];
        foreach ($fields as $field => $c) {
            $from = $c['from'] === null || $c['from'] === '' ? 'empty' : (string) $c['from'];
            $to = $c['to'] === null || $c['to'] === '' ? 'empty' : (string) $c['to'];
            if ($field === 'status') {
                $from = Asset::STATUSES[$from] ?? $from;
                $to = Asset::STATUSES[$to] ?? $to;
            }
            $parts[] = $type === 'status' ? "from {$from} to {$to}" : str_replace('_', ' ', $field)." {$from} to {$to}";
        }

        return match ($type) {
            'moved' => 'Location changed: '.implode(', ', $parts).'.',
            'status' => 'Status changed '.implode(', ', $parts).'.',
            'condition' => 'Condition changed: '.implode(', ', $parts).'.',
            'purchase' => 'Purchase or warranty details changed: '.implode(', ', $parts).'.',
            default => 'Details changed: '.implode(', ', $parts).'.',
        };
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function clean(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_string($v)) {
                $v = trim($v);
                $data[$k] = $v === '' ? null : $v;
            }
        }
        foreach (['status', 'kind'] as $required) {
            if (array_key_exists($required, $data) && $data[$required] === null) {
                unset($data[$required]); // a blank form field never clears a required column
            }
        }
        if (isset($data['status']) && ! isset(Asset::STATUSES[$data['status']])) {
            unset($data['status']);
        }
        if (isset($data['condition']) && ! isset(Asset::CONDITIONS[$data['condition']])) {
            $data['condition'] = null;
        }
        if (isset($data['kind']) && ! isset(Asset::KINDS[$data['kind']])) {
            $data['kind'] = 'other';
        }

        return $data;
    }
}

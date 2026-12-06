<?php

namespace App\Services\Inventory;

/**
 * Server side of the inventory delta protocol (agent: Transport/InventoryReportPlanner.cs).
 *
 * The inventory lives in devices.tags['inventory'] (that is what the intelligence pipeline and the device page read).
 * Modes of a check-in:
 *   (none)     legacy agent: `inventory` replaces the stored one (the agent never announced delta support).
 *   full       `inventory` replaces the stored one; `inventory_hashes` are remembered.
 *   delta      `inventory` carries only changed sections: top-level sections are replaced, `windows_telemetry` is merged per part.
 *   unchanged  no `inventory`; the check-in only proves that nothing changed.
 * `inventory_hashes` are the agent's section hashes of its last collected inventory. If the hash of a section that was NOT
 * resent differs from what the server stored, server and agent have diverged: the stored inventory is kept, the check-in does not
 * count as a confirmation, and the next bootstrap asks for a full inventory (`inventory_full_requested`).
 */
class InventoryMerger
{
    public const MODES = ['full', 'delta', 'unchanged'];

    /** Bound on stored section hashes (a real inventory has well under 50). */
    private const MAX_HASHES = 200;

    /**
     * @return array<string,mixed>
     */
    public function bootstrapFields(?array $tags): array
    {
        $cfg = (array) config('dms.agent_security', []);
        if (! ($cfg['inventory_delta_supported'] ?? true)) {
            return [];
        }

        return [
            'inventory_delta_supported' => true,
            'inventory_full_interval_minutes' => max(15, min(1440, (int) ($cfg['inventory_full_interval_minutes'] ?? 360))),
            'inventory_collect_interval_seconds' => max(60, min(3600, (int) ($cfg['inventory_collect_interval_seconds'] ?? 300))),
            'inventory_full_requested' => (bool) ($tags['inventory_full_requested'] ?? false),
        ];
    }

    /**
     * Applies a check-in/heartbeat payload to the device tags and returns the new tags.
     *
     * @param  array<string,mixed>  $tags
     * @param  array<string,mixed>  $payload  validated request payload (inventory, inventory_mode, inventory_hashes)
     * @return array<string,mixed>
     */
    public function apply(array $tags, array $payload): array
    {
        $mode = isset($payload['inventory_mode']) && in_array($payload['inventory_mode'], self::MODES, true) ? $payload['inventory_mode'] : null;
        $inventory = isset($payload['inventory']) && is_array($payload['inventory']) ? $payload['inventory'] : null;
        $hashes = $this->cleanHashes($payload['inventory_hashes'] ?? null);
        $now = now()->toIso8601String();

        if ($mode === null || $mode === 'full') {
            if ($inventory !== null) {
                $tags['inventory'] = $inventory;
                $tags['inventory_updated_at'] = $now;
                $tags['inventory_hashes'] = $hashes;
                unset($tags['inventory_full_requested']);
            }
            if ($mode === null && $inventory !== null) {
                unset($tags['inventory_hashes']); // legacy agent: no hashes to compare with
            }

            return $tags;
        }

        $stored = isset($tags['inventory']) && is_array($tags['inventory']) ? $tags['inventory'] : null;
        $storedHashes = isset($tags['inventory_hashes']) && is_array($tags['inventory_hashes']) ? $tags['inventory_hashes'] : null;

        // Nothing (usable) stored yet, or the server never learned the agent's section hashes: only a full inventory can fix that.
        if ($stored === null || $storedHashes === null) {
            if ($mode === 'delta' && $inventory !== null) {
                $tags['inventory'] = $this->merge($stored ?? [], $inventory);
            }
            $tags['inventory_full_requested'] = true;

            return $tags;
        }

        $resent = $inventory !== null ? $this->flatSectionNames($inventory) : [];
        foreach ($hashes as $section => $hash) {
            if (in_array($section, $resent, true)) {
                continue;
            }
            if (($storedHashes[$section] ?? null) !== $hash) {
                // Diverged: do not trust or confirm this report.
                if ($mode === 'delta' && $inventory !== null) {
                    $tags['inventory'] = $this->merge($stored, $inventory);
                }
                $tags['inventory_full_requested'] = true;

                return $tags;
            }
        }

        if ($mode === 'delta' && $inventory !== null) {
            $tags['inventory'] = $this->merge($stored, $inventory);
            $tags['inventory_hashes'] = $hashes !== [] ? $hashes : $storedHashes;
        }
        $tags['inventory_updated_at'] = $now;

        return $tags;
    }

    /**
     * @param  array<string,mixed>  $stored
     * @param  array<string,mixed>  $delta
     * @return array<string,mixed>
     */
    public function merge(array $stored, array $delta): array
    {
        foreach ($delta as $section => $value) {
            if ($section === 'windows_telemetry' && is_array($value) && isset($stored[$section]) && is_array($stored[$section])) {
                $stored[$section] = array_replace($stored[$section], $value);
                continue;
            }
            $stored[$section] = $value;
        }

        return $stored;
    }

    /**
     * Section names as the agent hashes them: top-level, except windows_telemetry.<part>.
     *
     * @param  array<string,mixed>  $inventory
     * @return array<int,string>
     */
    private function flatSectionNames(array $inventory): array
    {
        $names = [];
        foreach ($inventory as $section => $value) {
            if ($section === 'windows_telemetry' && is_array($value)) {
                foreach (array_keys($value) as $part) {
                    $names[] = 'windows_telemetry.'.$part;
                }
                continue;
            }
            $names[] = (string) $section;
        }

        return $names;
    }

    /**
     * @return array<string,string>
     */
    private function cleanHashes(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach ($raw as $section => $hash) {
            if (count($clean) >= self::MAX_HASHES) {
                break;
            }
            if (is_string($section) && strlen($section) <= 128 && is_string($hash) && preg_match('/^[0-9a-f]{64}$/i', $hash) === 1) {
                $clean[$section] = strtolower($hash);
            }
        }

        return $clean;
    }
}

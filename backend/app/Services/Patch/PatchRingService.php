<?php

namespace App\Services\Patch;

use App\Models\Device;
use App\Models\Patch\PatchRing;
use App\Services\AuditLogger;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Rings (pilot / broad / late): which devices belong to them and the Windows Update for Business policy each one sends. */
class PatchRingService
{
    public const KINDS = ['pilot', 'broad', 'late'];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** @return Collection<int,PatchRing> */
    public function rings(): Collection
    {
        return PatchRing::query()->orderBy('sort_order')->orderBy('name')->get();
    }

    /** The first ring (by order) whose device group contains the device. */
    public function ringForDevice(Device|string $device): ?PatchRing
    {
        $deviceId = $device instanceof Device ? $device->id : $device;
        $groupIds = DB::table('device_group_memberships')->where('device_id', $deviceId)->pluck('device_group_id')->all();
        if ($groupIds === []) {
            return null;
        }

        return PatchRing::query()->whereIn('device_group_id', $groupIds)->orderBy('sort_order')->orderBy('name')->first();
    }

    /** @return list<string> */
    public function deviceIds(PatchRing $ring): array
    {
        if ($ring->device_group_id === null) {
            return [];
        }

        return DB::table('device_group_memberships')->where('device_group_id', $ring->device_group_id)->pluck('device_id')->all();
    }

    /**
     * Creates or updates a ring from form-like input. Validation is explicit (the same limits as the agent's WuPolicyPlanner).
     *
     * @param  array<string,mixed>  $input
     */
    public function save(array $input, User $actor, string $actorType, ?string $ringId = null): PatchRing
    {
        PatchRules::assertHuman($actorType, 'edit a ring');
        $data = $this->normalize($input);
        $ring = $ringId ? PatchRing::query()->findOrFail($ringId) : new PatchRing(['id' => (string) Str::orderedUuid()]);
        $before = $ring->exists ? $ring->toArray() : null;
        $ring->forceFill($data)->save();
        $this->audit->log($ringId ? 'patch.ring.update' : 'patch.ring.create', 'patch_ring', $ring->id, $before, $ring->toArray(), $actor->id);

        return $ring;
    }

    public function delete(PatchRing $ring, User $actor, string $actorType): void
    {
        PatchRules::assertHuman($actorType, 'delete a ring');
        $this->audit->log('patch.ring.delete', 'patch_ring', $ring->id, $ring->toArray(), null, $actor->id);
        $ring->delete();
    }

    /**
     * The patch_policy payload for a ring (the agent writes the Windows Update policy values; see WuPolicyPlanner).
     *
     * @return array<string,mixed>
     */
    public function policyPayload(PatchRing $ring): array
    {
        $policy = [
            'quality_deferral_days' => (int) $ring->quality_deferral_days,
            'feature_deferral_days' => (int) $ring->feature_deferral_days,
            'pause_updates' => (bool) $ring->pause_updates,
            'no_auto_reboot_with_logged_on_users' => (bool) $ring->no_auto_reboot_with_logged_on_users,
            'exclude_drivers' => (bool) $ring->exclude_drivers,
        ];
        if ($ring->target_release_version) {
            $policy['target_release_version'] = $ring->target_release_version;
            $policy['target_product_version'] = $ring->target_product_version ?: 'Windows 11';
        }
        if ($ring->active_hours_start !== null && $ring->active_hours_end !== null) {
            $policy['active_hours_start'] = (int) $ring->active_hours_start;
            $policy['active_hours_end'] = (int) $ring->active_hours_end;
        }
        if ($ring->auto_update_option !== null) {
            $policy['auto_update_option'] = (int) $ring->auto_update_option;
        }

        return ['policy' => $policy];
    }

    /**
     * @param  array<string,mixed>  $in
     * @return array<string,mixed>
     */
    public function normalize(array $in): array
    {
        $errors = [];
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $errors['name'] = 'Give the ring a name (up to 80 characters).';
        }
        $kind = (string) ($in['kind'] ?? 'broad');
        if (! in_array($kind, self::KINDS, true)) {
            $errors['kind'] = 'Ring type must be pilot, broad or late.';
        }
        $int = function (string $key, string $label, int $min, int $max, ?int $default = null, bool $nullable = false) use ($in, &$errors): ?int {
            $v = $in[$key] ?? null;
            if ($v === null || $v === '') {
                return $nullable ? null : $default;
            }
            if (! is_numeric($v) || (int) $v < $min || (int) $v > $max) {
                $errors[$key] = "$label must be a number from $min to $max.";

                return $default;
            }

            return (int) $v;
        };
        $quality = $int('quality_deferral_days', 'Wait before quality updates (days)', 0, 30, 0);
        $feature = $int('feature_deferral_days', 'Wait before feature updates (days)', 0, 365, 0);
        $start = $int('active_hours_start', 'Active hours start', 0, 23, null, true);
        $end = $int('active_hours_end', 'Active hours end', 0, 23, null, true);
        if (($start === null) !== ($end === null)) {
            $errors['active_hours_start'] = 'Active hours need both a start and an end.';
        } elseif ($start !== null && (($end - $start + 24) % 24) > 18) {
            $errors['active_hours_end'] = 'Active hours can span at most 18 hours.';
        }
        $au = $int('auto_update_option', 'Automatic update mode', 2, 5, null, true);
        $order = $int('sort_order', 'Order', 0, 1000, 10);
        $target = trim((string) ($in['target_release_version'] ?? ''));
        if ($target !== '' && ! preg_match('/^[0-9]{2}H[12]$/', $target)) {
            $errors['target_release_version'] = 'Looks like 23H2 or 24H2.';
        }
        $groupId = $in['device_group_id'] ?? null;
        $groupId = is_string($groupId) && Str::isUuid($groupId) ? $groupId : null;

        $auto = ['enabled' => false, 'classifications' => [], 'severities' => [], 'soak_days' => 0];
        $rule = is_array($in['auto_approve'] ?? null) ? $in['auto_approve'] : [];
        if (! empty($rule['enabled'])) {
            $classes = array_values(array_intersect((array) ($rule['classifications'] ?? []), ['security', 'critical', 'rollup', 'update', 'definition']));
            $sev = array_values(array_intersect((array) ($rule['severities'] ?? []), PatchRules::SEVERITIES));
            $soak = (int) ($rule['soak_days'] ?? 0);
            if ($classes === [] && $sev === []) {
                $errors['auto_approve'] = 'Pick at least one classification or severity for automatic approval.';
            }
            if ($soak < 0 || $soak > 60) {
                $errors['auto_approve'] = 'Waiting days must be 0 to 60.';
            }
            $auto = ['enabled' => true, 'classifications' => $classes, 'severities' => $sev, 'soak_days' => max(0, min(60, $soak))];
        }

        if ($errors !== []) {
            throw new PatchException('invalid_ring', 'The ring settings are not valid: '.implode(' ', $errors), $errors);
        }

        return [
            'name' => $name, 'kind' => $kind, 'sort_order' => $order,
            'device_group_id' => $groupId,
            'quality_deferral_days' => $quality, 'feature_deferral_days' => $feature,
            'pause_updates' => (bool) ($in['pause_updates'] ?? false),
            'target_release_version' => $target === '' ? null : $target,
            'target_product_version' => trim((string) ($in['target_product_version'] ?? '')) ?: null,
            'active_hours_start' => $start, 'active_hours_end' => $end,
            'auto_update_option' => $au,
            'no_auto_reboot_with_logged_on_users' => (bool) ($in['no_auto_reboot_with_logged_on_users'] ?? true),
            'exclude_drivers' => (bool) ($in['exclude_drivers'] ?? false),
            'requires_approval' => (bool) ($in['requires_approval'] ?? true),
            'auto_approve' => $auto,
        ];
    }
}

<?php

namespace App\Services\Identity;

use App\Models\ControlPlaneSetting;

/**
 * Small typed reader/writer for identity policy switches stored in control_plane_settings.
 */
class IdentitySettings
{
    public const DEFAULTS = [
        'identity.laps.reveal_requires_approval' => false,
        'identity.laps.rotate_after_reveal_minutes' => 15,
        'identity.laps.interval_hours' => 720,
        'identity.access.four_eyes' => true,
        'identity.access.max_minutes' => 480,
        'auth.local_login_enabled' => true,
    ];

    public function get(string $key): mixed
    {
        $row = ControlPlaneSetting::query()->find($key);
        if ($row && is_array($row->value) && array_key_exists('value', $row->value)) {
            return $row->value['value'];
        }

        return self::DEFAULTS[$key] ?? null;
    }

    public function bool(string $key): bool
    {
        return (bool) $this->get($key);
    }

    public function int(string $key): int
    {
        return (int) $this->get($key);
    }

    /** Same rule the password sign-in uses: the admin policy setting, else required everywhere except local/testing. */
    public function requireMfa(): bool
    {
        $row = ControlPlaneSetting::query()->find('auth.require_mfa');
        if ($row && is_array($row->value) && array_key_exists('value', $row->value)) {
            return (bool) $row->value['value'];
        }

        return ! app()->environment(['local', 'testing']);
    }

    public function set(string $key, mixed $value): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => $key], ['value' => ['value' => $value]]);
    }
}

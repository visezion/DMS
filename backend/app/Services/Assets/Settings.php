<?php

namespace App\Services\Assets;

use App\Models\ControlPlaneSetting;

/** Tiny array-valued settings store shared by the assets and helpdesk modules (control_plane_settings rows). */
class Settings
{
    /**
     * @param  array<string,mixed>  $default
     * @return array<string,mixed>
     */
    public static function get(string $key, array $default = []): array
    {
        $row = ControlPlaneSetting::query()->find($key);
        $value = $row?->value;

        return is_array($value) ? $value + $default : $default;
    }

    /** @param array<string,mixed> $value */
    public static function put(string $key, array $value): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}

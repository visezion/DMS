<?php

namespace App\Services\Power;

use App\Models\ControlPlaneSetting;
use App\Services\Settings\SettingsService;
use App\Support\Admin\ReadsControlPlaneSettings;

/**
 * The tenant's power settings for the energy estimate (ControlPlaneSetting, tenant-scoped, not secret):
 * power.watts_per_pc (default 60), power.price_per_kwh (optional) and power.currency (free text label, for example a currency name).
 * These are assumptions the admin sets, never measurements.
 */
final class PowerSettings
{
    use ReadsControlPlaneSettings;

    public const KEY_WATTS = 'power.watts_per_pc';
    public const KEY_PRICE = 'power.price_per_kwh';
    public const KEY_CURRENCY = 'power.currency';
    public const DEFAULT_WATTS = 60;

    public function wattsPerPc(): int
    {
        $w = $this->settingInt(self::KEY_WATTS, self::DEFAULT_WATTS);

        return $w >= 1 && $w <= 2000 ? $w : self::DEFAULT_WATTS;
    }

    /** Price of one kWh in the admin's own currency, or null when not set. */
    public function pricePerKwh(): ?float
    {
        $s = ControlPlaneSetting::query()->find(self::KEY_PRICE);
        $v = is_array($s?->value) ? ($s->value['value'] ?? null) : null;

        return is_numeric($v) && (float) $v > 0 ? (float) $v : null;
    }

    public function currency(): string
    {
        return mb_substr($this->settingString(self::KEY_CURRENCY, ''), 0, 12);
    }

    public function save(int $watts, ?float $price, string $currency, ?int $by = null): void
    {
        $this->put(self::KEY_WATTS, max(1, min(2000, $watts)), $by);
        $this->put(self::KEY_PRICE, $price !== null && $price > 0 ? round($price, 4) : null, $by);
        $this->put(self::KEY_CURRENCY, mb_substr(trim($currency), 0, 12), $by);
    }

    /** The zone a new schedule starts with: the organization time zone when one is set, else the server's. */
    public static function defaultTimezone(): string
    {
        $zone = app(SettingsService::class)->get('org.timezone');
        if (is_string($zone) && in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
            return $zone;
        }
        $app = (string) config('app.timezone', 'UTC');

        return in_array($app, \DateTimeZone::listIdentifiers(), true) ? $app : 'UTC';
    }

    private function put(string $key, mixed $value, ?int $by): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => $key], ['value' => ['value' => $value], 'updated_by' => $by]);
    }
}

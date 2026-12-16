<?php

namespace App\Services\SoftwareUsage;

use App\Models\ControlPlaneSetting;
use App\Support\Admin\ReadsControlPlaneSettings;

/**
 * The tenant's software usage settings (ControlPlaneSetting, tenant-scoped, not secret): software_usage.currency is a free-text
 * label shown next to costs (for example a currency code or symbol). Nothing is assumed when it is empty.
 */
final class SoftwareUsageSettings
{
    use ReadsControlPlaneSettings;

    public const KEY_CURRENCY = 'software_usage.currency';

    public function currency(): string
    {
        return $this->settingString(self::KEY_CURRENCY, '');
    }

    public function setCurrency(string $label, ?int $by = null): void
    {
        $label = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $label)), 0, 20);
        ControlPlaneSetting::query()->updateOrCreate(['key' => self::KEY_CURRENCY], ['value' => ['value' => $label], 'updated_by' => $by]);
    }
}

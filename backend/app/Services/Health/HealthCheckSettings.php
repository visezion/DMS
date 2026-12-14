<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Models\ControlPlaneSetting;
use App\Support\Admin\ReadsControlPlaneSettings;

/** The organization's health check settings (ControlPlaneSetting, tenant scoped): the test PC. */
final class HealthCheckSettings
{
    use ReadsControlPlaneSettings;

    public const KEY_TEST_DEVICE = 'health_check.test_device_id';

    /** The id of the PC the health check asks to diagnose itself, or null. */
    public function testDeviceId(): ?string
    {
        $v = $this->settingString(self::KEY_TEST_DEVICE, '');

        return $v === '' ? null : $v;
    }

    public function setTestDeviceId(?string $id, ?int $by = null): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => self::KEY_TEST_DEVICE], ['value' => ['value' => $id ?? ''], 'updated_by' => $by]);
    }
}

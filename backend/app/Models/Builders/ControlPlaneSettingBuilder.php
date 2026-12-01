<?php

namespace App\Models\Builders;

use App\Exceptions\Tenancy\MissingTenantContextException;
use App\Models\ControlPlaneSetting;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;

class ControlPlaneSettingBuilder extends Builder
{
    public function find($id, $columns = ['*'])
    {
        if (! is_string($id)) {
            return parent::find($id, $columns);
        }

        $scoped = $this->scopedKey($id);
        if ($scoped !== $id) {
            $setting = parent::find($scoped, $columns);
            if ($setting !== null) {
                return $setting;
            }
        }

        return parent::find($id, $columns);
    }

    public function updateOrCreate(array $attributes, array $values = [])
    {
        $this->assertWritable();
        if (isset($attributes['key']) && is_string($attributes['key'])) {
            $tenantId = $this->tenantId();
            $attributes['key'] = $this->scopedKey($attributes['key']);
            if ($tenantId !== null) {
                $values['tenant_id'] = $tenantId;
            }
        }

        return parent::updateOrCreate($attributes, $values);
    }

    private function scopedKey(string $key): string
    {
        return ControlPlaneSetting::scopedKey($key, $this->tenantId());
    }

    private function tenantId(): ?string
    {
        if ((bool) config('dms.standalone_mode', true)) {
            return null;
        }

        if (! app()->bound(TenantContext::class)) {
            return null;
        }

        return app(TenantContext::class)->tenantId();
    }

    /** Reads without a context see the platform defaults (unprefixed keys); writes never go there by accident. */
    private function assertWritable(): void
    {
        $context = app(TenantContext::class);
        if (! (bool) config('dms.standalone_mode', true) && $context->tenantId() === null && ! $context->isPlatform()) {
            throw new MissingTenantContextException(ControlPlaneSetting::class, 'Platform settings are written only in platform mode.');
        }
    }
}

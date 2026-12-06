<?php

namespace App\Services\Devices;

use App\Models\User;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Support\Str;

class AgentUninstallAuthorization
{
    use ReadsControlPlaneSettings;

    public function buildAgentUninstallAuthorizationPayload(?User $user): array
    {
        $ttlMinutes = $this->settingInt('devices.agent_uninstall_confirmation_ttl_minutes', 30);
        $ttlMinutes = max(1, min(240, $ttlMinutes));

        return [
            'admin_confirmed' => true,
            'admin_confirmed_at' => now()->toIso8601String(),
            'admin_confirmed_by_user_id' => $user?->id,
            'admin_confirmation_ttl_minutes' => $ttlMinutes,
            'admin_confirmation_nonce' => (string) Str::uuid(),
        ];
    }
}

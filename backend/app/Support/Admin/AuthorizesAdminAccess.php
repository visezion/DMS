<?php

namespace App\Support\Admin;

use App\Models\User;
use Illuminate\Support\Facades\DB;

trait AuthorizesAdminAccess
{
    private function ensurePlatformAdminAccess(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->hasPermission('platform.admin'), 403, 'Platform administrator permission (platform.admin) required.');
    }

    private function ensureSuperAdminAccess(): void
    {
        $user = auth()->user();
        $isSuperAdmin = $this->isSuperAdminUser($user);
        abort_unless($isSuperAdmin, 403, 'Only super-admin can manage access control.');
    }

    private function isSuperAdminUser(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $user->id)
            ->where('roles.slug', 'super-admin')
            ->exists();
    }
}

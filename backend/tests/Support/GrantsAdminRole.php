<?php

namespace Tests\Support;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Admin-console tests act as an administrator. The web routes are protected by the `permission:` middleware
 * (which only lets users through that hold a role with the permission, or the super-admin role), so a user created
 * without any role is - correctly - refused with 403. These tests exercise the console's behaviour, not its
 * authorization, so their fixture user is given the super-admin role.
 */
trait GrantsAdminRole
{
    protected function grantSuperAdmin(User $user): User
    {
        $role = Role::query()->firstOrCreate(
            ['slug' => 'super-admin', 'tenant_id' => null],
            ['id' => (string) Str::uuid(), 'name' => 'Super Admin']
        );
        $user->roles()->syncWithoutDetaching([$role->id]);

        // Users created without an explicit is_active (the factory, plain create calls) only get the column default
        // (true) in the database; the in-memory model that actingAs() hands to the guard would report null, which
        // RequirePermission treats as an inactive user. Reload the row so the fixture matches what the app really sees.
        return $user->refresh();
    }
}

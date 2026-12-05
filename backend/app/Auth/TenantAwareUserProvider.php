<?php

namespace App\Auth;

use App\Support\Tenancy;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Authentication looks users up by primary key / unique e-mail BEFORE a tenant context exists (the context is derived
 * from the user), so these lookups run as platform. Everything after authentication is tenant-scoped.
 */
class TenantAwareUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier)
    {
        return Tenancy::runAsPlatform(fn () => parent::retrieveById($identifier));
    }

    public function retrieveByToken($identifier, $token)
    {
        return Tenancy::runAsPlatform(fn () => parent::retrieveByToken($identifier, $token));
    }

    public function updateRememberToken(Authenticatable $user, $token)
    {
        Tenancy::runAsPlatform(fn () => parent::updateRememberToken($user, $token));
    }

    public function retrieveByCredentials(array $credentials)
    {
        return Tenancy::runAsPlatform(fn () => parent::retrieveByCredentials($credentials));
    }
}

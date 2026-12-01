<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user || ! (bool) $user->is_active || ! $user->hasPermission($permission)) {
            abort(403, 'Forbidden');
        }

        // Scoped API tokens (abilities other than '*') can only use the permissions they were issued with.
        $token = $user->currentAccessToken();
        if (
            $token !== null
            && get_class($token) === \Laravel\Sanctum\PersonalAccessToken::class
            && is_array($token->abilities)
            && $token->abilities !== []
            && ! in_array('*', $token->abilities, true)
            && ! in_array($permission, $token->abilities, true)
        ) {
            abort(403, 'Forbidden: token does not carry this ability.');
        }

        return $next($request);
    }
}

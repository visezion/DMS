<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A dashboard user who is disabled while signed in is signed out on the next request and told why, instead of meeting
 * "Access denied" on every page. A new sign-in is refused by the login form ("Account is disabled.").
 */
class SignOutDisabledUser
{
    public const MESSAGE = 'Account is disabled.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        // Only an account that is explicitly switched off (a user object without the column loaded is left to the permission checks).
        if (! $user instanceof User || ! array_key_exists('is_active', $user->getAttributes()) || (bool) $user->is_active) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => self::MESSAGE], 401);
        }

        return redirect()->route('admin.login')->withErrors(['email' => self::MESSAGE]);
    }
}

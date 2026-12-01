<?php

namespace App\Http\Controllers\Web\Lockdown;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Lockdown\LockdownActor;
use App\Services\Lockdown\LockdownException;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Shared behaviour of the Lockdown (application control) pages: the actor, the permission checks the route middleware
 * cannot express, and plain-language refusals.
 */
abstract class LockdownController extends Controller
{
    protected function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Forbidden');

        return $user;
    }

    protected function actorType(Request $request): string
    {
        return LockdownActor::fromRequest($request);
    }

    protected function abortUnlessCan(Request $request, string $permission): void
    {
        $user = $request->user();
        abort_unless($user instanceof User && (bool) $user->is_active && $user->hasPermission($permission), 403, 'Forbidden');
    }

    /**
     * Runs an action; a LockdownException becomes a red message on the page (and a 4xx for JSON callers).
     */
    protected function attempt(Request $request, Closure $action, string $success): RedirectResponse
    {
        try {
            $result = $action();
        } catch (LockdownException $e) {
            return back()->with('lockdown_error', ['message' => $e->getMessage(), 'code' => $e->errorCode, 'devices' => array_slice((array) ($e->details['devices'] ?? []), 0, 50)]);
        }

        return back()->with('status', is_string($result) && $result !== '' ? $result : $success);
    }
}

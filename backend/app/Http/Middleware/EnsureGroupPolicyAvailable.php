<?php

namespace App\Http\Middleware;

use App\Services\GroupPolicy\GroupPolicyAvailability;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Group Policy module exists only while an enabled Samba AD connection exists; otherwise its pages do not exist (404). The 404
 * page says why, so an admin who follows a link or a bookmark knows what to set up (GUI test: a bare "Page not found").
 */
class EnsureGroupPolicyAvailable
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app(GroupPolicyAvailability::class)->enabled()) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Group Policy needs an enabled Samba AD connection.'], 404)
                : response()->view('errors.404', [
                    'heading' => 'Group Policy is not turned on',
                    'message' => 'Turn it on by adding and enabling a Samba AD connection.',
                    'detail' => 'Group Policy appears once DMS is connected to your Samba AD domain: add and enable a "Samba AD (Windows sign-in)" connection in Settings > Integrations.',
                ], 404);
        }

        return $next($request);
    }
}

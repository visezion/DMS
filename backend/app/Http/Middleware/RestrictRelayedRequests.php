<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request that carries `X-DMS-Relayed: 1` (a delayed delivery by a branch relay) may only reach the few device endpoints whose payload is
 * safe to apply late (docs/strategy/AGENT_GATEWAY.md 7.3). Everything else, enrolment and the certificate endpoint included, is refused 403.
 * Registered on the api middleware group, so it also covers routes that have no device authentication of their own.
 */
class RestrictRelayedRequests
{
    /** @var list<string> */
    public const ALLOWED = ['device/job-ack', 'device/job-result', 'device/compliance-report', 'device/behavior-log', 'device/heartbeat', 'device/checkin'];

    public static function allowed(Request $request): bool
    {
        $uri = trim((string) optional($request->route())->uri(), '/');
        foreach (self::ALLOWED as $suffix) {
            if ($request->isMethod('POST') && ($uri === 'api/v1/'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (trim((string) $request->header('X-DMS-Relayed', '')) !== '' && ! self::allowed($request)) {
            return response()->json(['message' => 'This request cannot be delivered through a relay.', 'reason' => 'relayed_not_allowed'], 403);
        }

        return $next($request);
    }
}

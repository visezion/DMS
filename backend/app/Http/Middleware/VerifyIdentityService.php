<?php

namespace App\Http\Middleware;

use App\Services\Identity\Logon\LogonServiceManager;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the channel between the DMS Authentication Service and this backend. The configuration it serves contains directory
 * account secrets, so a request is refused unless BOTH hold: the TCP peer is loopback (the raw socket address, not a header a
 * client could forge; a request that carries proxy headers was forwarded by something and is refused too) AND it presents the
 * local service token. The token's organisation becomes the request's tenant context.
 */
class VerifyIdentityService
{
    public function __construct(private readonly LogonServiceManager $service)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $peer = (string) $request->server->get('REMOTE_ADDR', '');
        $loopback = in_array($peer, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true);
        $proxied = $request->headers->has('X-Forwarded-For') || $request->headers->has('Forwarded') || $request->headers->has('X-Real-IP');
        if (! $loopback || $proxied) {
            return response()->json(['message' => 'This endpoint is only available to the local DMS service.', 'reason' => 'loopback_only'], 403);
        }

        $service = $this->service->authenticate(trim((string) $request->bearerToken()));
        if ($service === null) {
            return response()->json(['message' => 'Service authentication failed.', 'reason' => 'invalid_token'], 401);
        }

        $context = app(TenantContext::class);
        if (! empty($service->tenant_id)) {
            $context->setTenantId((string) $service->tenant_id);
        }
        $request->attributes->set('identity_service', $service);
        $this->service->touch($service);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}

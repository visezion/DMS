<?php

namespace App\Http\Middleware;

use App\Services\Relay\RelayRequestVerifier;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Authenticates a branch relay's own API request (heartbeat) by its Ed25519 signature; the relay's organisation becomes the tenant context. */
class VerifyRelayRequest
{
    public function __construct(private readonly RelayRequestVerifier $verifier)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $result = $this->verifier->verifyApiRequest($request);
        if ($result['relay'] === null) {
            return response()->json(['message' => 'Relay request authentication failed.', 'reason' => $result['reason']], 401);
        }

        $relay = $result['relay'];
        app(TenantContext::class)->setTenantId((string) $relay->tenant_id);
        // Re-read inside the tenant context so everything after this point is scoped to the relay's organisation.
        $request->attributes->set('relay', $relay);

        return $next($request);
    }
}

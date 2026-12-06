<?php

namespace App\Http\Middleware;

use App\Models\Identity\IdentityLogonService;
use App\Services\Identity\Logon\LogonServiceManager;
use App\Services\Identity\Logon\SealedSecrets;
use App\Services\Identity\Logon\ServiceRequestAuth;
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
    public function __construct(private readonly LogonServiceManager $service, private readonly ServiceRequestAuth $auth)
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

        if (($refusal = $this->checkSignature($request, $service)) !== null) {
            return $refusal;
        }
        $request->attributes->set('identity_service', $service);
        $this->service->touch($service);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * Second factor next to the bearer token: a signature with the service's registered key (replay-protected, see ServiceRequestAuth).
     * Key registration is signed with the key being registered (proof of possession). A service with no registered key is served
     * the configuration only while the legacy switch is on (and then only in the legacy unsealed form).
     */
    private function checkSignature(Request $request, IdentityLogonService $service): ?Response
    {
        if ($request->route()?->getName() === 'identity.service.register-key') {
            $der = base64_decode((string) $request->json('public_key'), true);
            try {
                if (! is_string($der) || $der === '') {
                    throw new \InvalidArgumentException();
                }
                SealedSecrets::importPublic($der);
            } catch (\InvalidArgumentException) {
                return response()->json(['message' => 'The public key is not a valid P-256 key.', 'reason' => 'invalid_key'], 422);
            }
            $kid = SealedSecrets::keyId($der);
            $verdict = $this->auth->verify($request, (string) $service->id, static fn (string $k): ?string => hash_equals($kid, $k) ? $der : null);
        } elseif ($service->key_id !== null) {
            $verdict = $this->auth->verify($request, (string) $service->id, fn (string $k): ?string => $this->service->publicKeyFor($service, $k));
        } else {
            // No key registered yet (an older service, or one that has not started since the update). It may still report health and
            // events with its token; the configuration, which carries the secrets, is refused by the controller unless legacy delivery is on.
            $request->attributes->set('identity_legacy', true);

            return null;
        }

        if (! $verdict['ok']) {
            return response()->json(['message' => 'Request signature check failed.', 'reason' => $verdict['reason']], 401);
        }
        $request->attributes->set('identity_key', $verdict);

        return null;
    }
}

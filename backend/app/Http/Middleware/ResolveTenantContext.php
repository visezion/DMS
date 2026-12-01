<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Resolves the tenant context of every web / API request through ONE code path (standalone installs included):
 *
 *  - tenant user                -> the user's tenant (a bearer token is additionally bound to that tenant)
 *  - platform user + platform.admin -> an explicitly selected tenant (session / X-Tenant-* header, audited),
 *                                  or the audited "all organisations" mode; otherwise NO context (fail closed)
 *  - device endpoints           -> set later by VerifyDeviceRequest from the authenticated device's tenant
 *  - standalone install         -> the single default organisation
 *  - anything else              -> no context: tenant-scoped models throw MissingTenantContextException
 */
class ResolveTenantContext
{
    public const SESSION_TENANT = 'active_tenant_id';

    public const SESSION_ALL_TENANTS = 'platform_all_tenants';

    public function handle(Request $request, Closure $next): Response
    {
        $context = app(TenantContext::class);
        // Each request resolves its own context; what was set before (nothing in production; a test's own platform
        // context in tests) is restored when the request terminates.
        $request->attributes->set('tenant_context_before', $context->snapshot());
        $context->clear();

        if (TenantContext::standalone()) {
            // No explicit tenant: TenantContext::tenantId() resolves the install's default organisation lazily.
            return $next($request);
        }

        $this->resolveMultiTenant($request, $context);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $before = $request->attributes->get('tenant_context_before');
        if (is_array($before)) {
            app(TenantContext::class)->restore($before);
        } else {
            app(TenantContext::class)->clear();
        }
    }

    private function resolveMultiTenant(Request $request, TenantContext $context): void
    {
        $resolved = Tenancy::runAsPlatform(fn () => $this->resolveUser($request));
        $user = $resolved['user'];
        if (! $user) {
            return; // guest / device endpoints: the device-auth middleware resolves the device's tenant
        }

        if (! empty($user->tenant_id)) {
            $tokenTenant = $resolved['token_tenant'];
            if ($tokenTenant !== null && $tokenTenant !== (string) $user->tenant_id) {
                return; // token no longer matches the user's organisation: fail closed
            }
            $context->setTenantId((string) $user->tenant_id);
            $this->storeSession($request, self::SESSION_TENANT, (string) $user->tenant_id);

            return;
        }

        // Platform user (no tenant): may select an organisation or the all-organisations mode, only with platform.admin.
        $canSwitch = Tenancy::runAsPlatform(fn () => $user->hasPermission('platform.admin'));
        if (! $canSwitch) {
            return;
        }

        $headerTenant = $this->headerTenant($request);
        if ($headerTenant !== null) {
            $this->enterTenant($request, $context, $headerTenant, 'header', $user->id);

            return;
        }

        $sessionTenant = $this->readSession($request, self::SESSION_TENANT);
        if (is_string($sessionTenant) && $sessionTenant !== '' && $this->tenantIsActive($sessionTenant)) {
            $context->setTenantId($sessionTenant);

            return;
        }

        if ($this->readSession($request, self::SESSION_ALL_TENANTS) === true) {
            $context->setPlatform(true);
        }
    }

    private function headerTenant(Request $request): ?string
    {
        $id = trim((string) $request->header('X-Tenant-Id', ''));
        if ($id !== '' && $this->tenantIsActive($id)) {
            return $id;
        }

        $slug = trim((string) $request->header('X-Tenant-Slug', ''));
        if ($slug !== '') {
            $tenantId = Tenant::query()->where('slug', $slug)->where('status', 'active')->value('id');
            if (is_string($tenantId) && $tenantId !== '') {
                return $tenantId;
            }
        }

        return null;
    }

    private function enterTenant(Request $request, TenantContext $context, string $tenantId, string $via, mixed $userId): void
    {
        $previous = $this->readSession($request, self::SESSION_TENANT);
        $context->setTenantId($tenantId);
        $this->storeSession($request, self::SESSION_TENANT, $tenantId);
        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_ALL_TENANTS);
        }

        // The platform operator's entry into an organisation is always audited (every API call for header-based switches).
        if ($previous !== $tenantId || ! $request->hasSession()) {
            try {
                app(AuditLogger::class)->log('tenant.context.switch', 'tenant', $tenantId, ['previous' => $previous], [
                    'tenant_id' => $tenantId,
                    'via' => $via,
                ], is_numeric($userId) ? (int) $userId : null);
            } catch (Throwable) {
                // never block a request on audit storage; the controller-level switch is audited strictly
            }
        }
    }

    private function tenantIsActive(string $tenantId): bool
    {
        return Tenant::query()->where('id', $tenantId)->where('status', 'active')->exists();
    }

    private function readSession(Request $request, string $key): mixed
    {
        return $request->hasSession() ? $request->session()->get($key) : null;
    }

    private function storeSession(Request $request, string $key, mixed $value): void
    {
        if ($request->hasSession()) {
            $request->session()->put($key, $value);
        }
    }

    /**
     * @return array{user:mixed,token_tenant:?string}
     */
    private function resolveUser(Request $request): array
    {
        $user = $request->user();
        if ($user) {
            return ['user' => $user, 'token_tenant' => $this->currentTokenTenant($user)];
        }

        $token = trim((string) $request->bearerToken());
        if ($token === '') {
            return ['user' => null, 'token_tenant' => null];
        }

        $accessToken = Sanctum::$personalAccessTokenModel::findToken($token);
        if (! $accessToken) {
            return ['user' => null, 'token_tenant' => null];
        }

        // Expired tokens must not select a tenant context (auth:sanctum rejects them later, but this runs first).
        if ($accessToken->expires_at !== null && $accessToken->expires_at->isPast()) {
            return ['user' => null, 'token_tenant' => null];
        }
        $maxMinutes = (int) config('sanctum.expiration');
        if ($maxMinutes > 0 && $accessToken->created_at !== null && $accessToken->created_at->lte(now()->subMinutes($maxMinutes))) {
            return ['user' => null, 'token_tenant' => null];
        }

        $tenant = $accessToken->getAttribute('tenant_id');

        return [
            'user' => $accessToken->tokenable,
            'token_tenant' => is_string($tenant) && $tenant !== '' ? $tenant : null,
        ];
    }

    private function currentTokenTenant(mixed $user): ?string
    {
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        $tenant = $token instanceof \Illuminate\Database\Eloquent\Model ? $token->getAttribute('tenant_id') : null;

        return is_string($tenant) && $tenant !== '' ? $tenant : null;
    }
}

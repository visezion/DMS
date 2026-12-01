<?php

namespace App\Http\Middleware;

use App\Domain\Common\DeviceRequestAuthService;
use App\Models\Device;
use App\Support\Tenancy;
use App\Support\TenantContext;
use Illuminate\Support\Str;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class VerifyDeviceRequest
{
    public function __construct(
        private readonly DeviceRequestAuthService $deviceAuth,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Device-authenticated requests act for the device's own tenant: resolve it (platform lookup by id) before the
        // authenticator reads tenant-scoped rows, and drop it again if authentication fails.
        $context = app(TenantContext::class);
        $claimed = trim((string) $request->header('X-DMS-Device-Id', '')) ?: trim((string) $request->input('device_id', ''));
        if ($claimed !== '' && Str::isUuid($claimed)) {
            $deviceTenant = Tenancy::runAsPlatform(
                fn () => Device::query()->whereKey($claimed)->value('tenant_id')
            );
            if (is_string($deviceTenant) && $deviceTenant !== '') {
                $context->setTenantId($deviceTenant);
            }
        }

        if (! TenantContext::standalone() && $context->tenantId() === null) {
            // Unknown device (or one without a tenant): there is nothing to authenticate against.
            return response()->json([
                'message' => 'Device request authentication failed.',
                'reason' => 'unknown_device',
            ], 401);
        }

        $result = $this->deviceAuth->authorize($request);

        if (! $result['allowed']) {
            if (! TenantContext::standalone()) {
                $context->clear();
            }

            return response()->json([
                'message' => 'Device request authentication failed.',
                'reason' => $result['reason'],
            ], 401);
        }

        // A device acts only for itself: a body device_id naming another device is refused (scoping already confines
        // it to the device's tenant; this closes the same-tenant impersonation of another device's rows).
        $bodyDeviceId = trim((string) $request->input('device_id', ''));
        if ($result['device'] && $bodyDeviceId !== '' && strcasecmp($bodyDeviceId, (string) $result['device']->id) !== 0) {
            return response()->json([
                'message' => 'Device request authentication failed.',
                'reason' => 'device_id_mismatch',
            ], 401);
        }

        // Mutual TLS (agent_transport.mtls, default off). The certificate-issuing endpoint is exempt so a device can bootstrap.
        if ($result['device'] && ! str_ends_with((string) optional($request->route())->uri(), 'device/pki/certificate')) {
            $mtlsFailure = app(\App\Services\Pki\DeviceCertificateGuard::class)->evaluate($request, (string) $result['device']->id);
            if ($mtlsFailure !== null) {
                return response()->json(['message' => 'Device request authentication failed.', 'reason' => $mtlsFailure], 401);
            }
        }

        $this->logLegacyAcceptance($request, $result);

        $request->attributes->set('device_request_auth', $result);
        if ($result['device']) {
            $request->attributes->set('authenticated_device', $result['device']);
        }

        return $next($request);
    }

    /**
     * @param array{should_log_legacy:bool,device:mixed,reason:string} $result
     */
    private function logLegacyAcceptance(Request $request, array $result): void
    {
        if (! $result['should_log_legacy']) {
            return;
        }

        try {
            $route = (string) optional($request->route())->uri();
            $deviceId = (string) optional($result['device'])->id;
            $identity = $deviceId !== '' ? $deviceId : ((string) $request->ip() !== '' ? (string) $request->ip() : 'unknown');
            $intervalSeconds = max(60, (int) config('services.endpoint_intelligence.legacy_request_log_interval_seconds', 900));
            $cacheKey = sprintf(
                'device-auth-legacy-log:%s:%s:%s',
                sha1($route),
                sha1((string) $result['reason']),
                sha1($identity)
            );

            if (! Cache::add($cacheKey, now()->timestamp, now()->addSeconds($intervalSeconds))) {
                return;
            }

            Log::warning('Legacy unsigned device request accepted.', [
                'route' => $route,
                'device_id' => $deviceId !== '' ? $deviceId : null,
                'reason' => $result['reason'],
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'log_interval_seconds' => $intervalSeconds,
            ]);
        } catch (Throwable) {
            // Logging is best-effort only and must never block device traffic.
        }
    }
}

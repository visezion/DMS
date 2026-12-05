<?php

namespace App\Http\Controllers\Api\V1\Identity;

use App\Http\Controllers\Controller;
use App\Models\Identity\IdentityLogonPackage;
use App\Services\Identity\Logon\LogonEventService;
use App\Services\Identity\Logon\LogonServiceManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Loopback API of the built-in DMS Authentication Service (VerifyIdentityService middleware): configuration and health. */
class ServiceController extends Controller
{
    public function __construct(private readonly LogonServiceManager $service)
    {
    }

    /** Settings plus directory account secrets, with an ETag so the service re-reads only on change. Never logged or audited. */
    public function config(Request $request): JsonResponse|Response
    {
        $config = $this->service->configForService();
        $body = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $etag = '"'.hash('sha256', (string) $body).'"';
        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304)->header('ETag', $etag);
        }

        return response()->json($config)->header('ETag', $etag);
    }

    public function health(Request $request): JsonResponse
    {
        $this->refuseSecrets($request);
        $data = $request->validate([
            'at' => ['nullable', 'date'],
            'version' => ['nullable', 'string', 'max:64'],
            'ldap' => ['nullable', 'array', 'max:20'],
            'ldap.*.host' => ['required_with:ldap', 'string', 'max:253'],
            'ldap.*.ok' => ['required_with:ldap', 'boolean'],
            'ldap.*.ms' => ['nullable', 'integer', 'min:0', 'max:600000'],
            'dcs' => ['nullable', 'array', 'max:20'],
            'dcs.*.host' => ['required_with:dcs', 'string', 'max:253'],
            'dcs.*.ok' => ['required_with:dcs', 'boolean'],
            'dcs.*.ms' => ['nullable', 'integer', 'min:0', 'max:600000'],
            'dcs.*.replication_ok' => ['nullable', 'boolean'],
        ]);
        $clean = static fn (array $rows, array $keys): array => array_values(array_map(fn ($r) => array_intersect_key($r, array_flip($keys)), $rows));
        $health = [
            'at' => $data['at'] ?? now()->toIso8601String(),
            'ldap' => $clean($data['ldap'] ?? [], ['host', 'ok', 'ms']),
            'dcs' => $clean($data['dcs'] ?? [], ['host', 'ok', 'ms', 'replication_ok']),
        ];
        $this->service->recordHealth($request->attributes->get('identity_service'), $health, $data['version'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function download(string $packageId): StreamedResponse
    {
        $package = IdentityLogonPackage::query()->withoutGlobalScopes()->find($packageId);
        if ($package === null || $package->status !== 'active' || ! Storage::disk('local')->exists($package->artifact_path)) {
            abort(404);
        }

        return Storage::disk('local')->download($package->artifact_path, $package->file_name, [
            'Content-Type' => 'application/octet-stream', 'X-Content-SHA256' => $package->sha256,
        ]);
    }

    private function refuseSecrets(Request $request): void
    {
        if (LogonEventService::containsSecretKey($request->json()->all())) {
            abort(response()->json(['message' => 'Passwords and secrets must never be sent to DMS.', 'reason' => 'password_field_rejected'], 422));
        }
    }
}

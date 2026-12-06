<?php

namespace App\Http\Controllers\Api\V1\Identity;

use App\Http\Controllers\Controller;
use App\Models\Identity\IdentityLogonPackage;
use App\Services\Identity\Logon\LogonEventService;
use App\Models\Identity\IdentityLogonService;
use App\Services\Identity\Logon\LogonServiceManager;
use App\Services\Identity\Logon\SealedSecrets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Loopback API of the built-in DMS Authentication Service (VerifyIdentityService middleware): configuration and health. */
class ServiceController extends Controller
{
    public function __construct(private readonly LogonServiceManager $service)
    {
    }

    /**
     * Settings with an ETag so the service re-reads only on change. The directory account secrets are sealed to the service's
     * registered public key (SealedSecrets); the legacy plaintext form is served only to a service without a key while the
     * "allow legacy unsealed delivery" switch is on. Never logged or audited.
     */
    public function config(Request $request): JsonResponse|Response
    {
        /** @var IdentityLogonService $svc */
        $svc = $request->attributes->get('identity_service');
        $config = $this->service->configForService();
        $key = $request->attributes->get('identity_key');

        if (! is_array($key)) {
            // Legacy: a service without a registered key gets the old unsealed form only while the administrator allows it.
            if (! $svc->allow_legacy_unsealed) {
                return response()->json(['message' => 'Register the service key first; unsealed delivery is switched off.', 'reason' => 'key_registration_required'], 403);
            }
            $body = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $etag = '"'.hash('sha256', (string) $body).'"';
            $this->noteDelivery($svc, 'legacy_last_served_at');
            if (trim((string) $request->header('If-None-Match')) === $etag) {
                return response('', 304)->header('ETag', $etag)->header('X-Dms-Delivery', 'legacy');
            }

            return response()->json($config)->header('ETag', $etag)->header('X-Dms-Delivery', 'legacy');
        }

        [$plain, $secrets] = $this->service->splitSecrets($config);
        $rotation = $this->service->keyRegistrationOpen($svc) && $svc->key_id !== null;
        // The settings version is a keyed digest of the whole plaintext config (a plain hash would let anyone who sees the ETag
        // test guesses against a weak password). It is the ETag and part of every field's AAD.
        $version = hash_hmac('sha256', (string) json_encode([$plain, $secrets, $rotation], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), (string) config('app.key'));
        $etag = '"'.$version.'"';
        $this->noteDelivery($svc, 'sealed_last_served_at');
        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304)->header('ETag', $etag)->header('X-Dms-Delivery', 'sealed');
        }
        $sealed = SealedSecrets::seal($key['der'], $secrets, (string) $svc->id, $version, $key['nonce']);
        $secrets = [];

        return response()->json($plain + ['service_id' => (string) $svc->id, 'key_rotation' => $rotation, 'sealed' => $sealed])
            ->header('ETag', $etag)->header('X-Dms-Delivery', 'sealed');
    }

    /** The service registers (or re-registers during an administrator-opened rotation window) its public key. Nothing secret is involved. */
    public function registerKey(Request $request): JsonResponse
    {
        /** @var IdentityLogonService $svc */
        $svc = $request->attributes->get('identity_service');
        $der = (string) base64_decode((string) $request->json('public_key'), true); // validated and proven by the middleware
        $result = $this->service->registerKey($svc, $der);
        if ($result === 'refused') {
            return response()->json(['message' => 'A different key is already registered. Ask an administrator to rotate the key in the dashboard.', 'reason' => 'key_already_registered'], 409);
        }
        $svc->refresh();

        return response()->json(['status' => $result, 'service_id' => (string) $svc->id, 'key_id' => $svc->key_id, 'confirmed' => $svc->key_confirmed_at !== null]);
    }

    /** Remembers when the sealed or the legacy form was last served (at most once a minute) and warns, rarely, about the legacy form. */
    private function noteDelivery(IdentityLogonService $svc, string $column): void
    {
        if ($svc->{$column} === null || $svc->{$column}->lt(now()->subMinute())) {
            IdentityLogonService::query()->where('id', $svc->id)->update([$column => now()]);
        }
        if ($column === 'legacy_last_served_at' && Cache::add('identity.svc.legacy-warned.'.$svc->id, 1, 3600)) {
            Log::warning('The DMS Authentication Service fetched its configuration in the legacy unsealed form (no registered key).', ['service' => $svc->id]);
        }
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

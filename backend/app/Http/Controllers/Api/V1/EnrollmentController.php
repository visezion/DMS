<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\Tenancy;
use App\Support\TenantContext;
use App\Domain\Common\DeviceIngestionAuthService;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceIdentity;
use App\Models\EnrollmentToken;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EnrollmentController extends Controller
{
    public function __construct(
        private readonly DeviceIngestionAuthService $ingestionAuth
    ) {
    }

    public function enroll(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $payload = $request->validate([
            'enrollment_token' => ['required', 'string'],
            'csr_pem' => ['nullable', 'string', 'max:16384'],
            // Mandatory: devices authenticate every later request with the matching Ed25519 private key.
            'request_signing_public_key' => ['required', 'string', 'max:256'],
            'device_facts' => ['required', 'array'],
            'device_facts.hostname' => ['required', 'string', 'max:255'],
            'device_facts.os_name' => ['required', 'string', 'max:255'],
            'device_facts.os_version' => ['nullable', 'string', 'max:255'],
            'device_facts.serial_number' => ['nullable', 'string', 'max:255'],
            'device_facts.agent_version' => ['required', 'string', 'max:64'],
            'device_facts.agent_build' => ['nullable', 'string', 'max:128'],
            'device_facts.inventory' => ['nullable', 'array'],
        ]);

        if (strlen((string) json_encode($payload['device_facts']['inventory'] ?? [])) > 524288) {
            return response()->json(['message' => 'device_facts.inventory is too large'], 413);
        }

        // The unauthenticated caller has no tenant yet: the token (looked up by its hash) decides it.
        $token = Tenancy::runAsPlatform(fn () => EnrollmentToken::query()
            ->where('token_hash', hash('sha256', $payload['enrollment_token']))
            ->whereNull('used_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first());

        if (! $token) {
            return response()->json(['message' => 'Enrollment token invalid or expired'], 422);
        }
        if (! empty($token->tenant_id)) {
            app(TenantContext::class)->setTenantId((string) $token->tenant_id);
        }

        $requestSigningPublicKey = trim((string) $payload['request_signing_public_key']);
        $decoded = base64_decode($requestSigningPublicKey, true);
        if (! is_string($decoded) || strlen($decoded) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return response()->json(['message' => 'request_signing_public_key is invalid'], 422);
        }

        // Rebind (a PC re-imaged by DMS): it comes back as the same device. The SMBIOS UUID it reports must be the one recorded
        // when the token was issued, so the token cannot make another machine take over this device record.
        $rebindDevice = null;
        if ($token->purpose === 'rebind') {
            $rebindDevice = $token->device_id ? Device::query()->find($token->device_id) : null;
            $reported = strtolower(trim((string) ($payload['device_facts']['inventory']['device_identity']['smbios_uuid'] ?? '')));
            if ($rebindDevice === null || ($token->hardware_uuid !== null && $reported !== '' && $reported !== $token->hardware_uuid)
                || ($token->hardware_uuid !== null && $reported === '')) {
                $auditLogger->log('device.rebind.refused', 'enrollment_token', $token->id, null, ['reason' => $rebindDevice === null ? 'device_gone' : 'hardware_mismatch'], null, $token->device_id);

                return response()->json(['message' => 'Enrollment token invalid or expired'], 422);
            }
        }

        // Sealed image (golden image with a sealed agent): a PC that was in the profile's group before (same SMBIOS UUID and serial,
        // silent for a while) takes its record back; any other PC becomes a new device.
        $sealReuse = $token->purpose === 'seal'
            ? app(\App\Services\Imaging\AgentSealService::class)->reusableDevice($token, $payload['device_facts'])
            : null;

        $device = null;
        $isNewDevice = false;
        $consumed = DB::transaction(function () use ($token, $payload, $requestSigningPublicKey, $rebindDevice, $sealReuse, &$device, &$isNewDevice): bool {
            // Single-use tokens: only one concurrent enrolment can claim them. Kit tokens: up to max_uses enrolments.
            $claimed = EnrollmentToken::query()
                ->where('id', $token->id)
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->whereColumn('use_count', '<', 'max_uses')
                ->update(['use_count' => DB::raw('use_count + 1')]);
            if ($claimed !== 1) {
                return false;
            }
            EnrollmentToken::query()->where('id', $token->id)->whereColumn('use_count', '>=', 'max_uses')->update(['used_at' => now()]);

            $effectiveTenantId = $token->tenant_id; // NULL (pre-tenancy token): the context's default organisation

            if ($rebindDevice instanceof Device || $sealReuse instanceof Device) {
                $device = $this->rebind($rebindDevice ?? $sealReuse, $payload, $requestSigningPublicKey);
                $token->forceFill(['used_by_device_id' => $device->id])->save();

                return true;
            }

            $isNewDevice = true;
            $device = Device::query()->create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $effectiveTenantId,
                'hostname' => $payload['device_facts']['hostname'],
                'os_name' => $payload['device_facts']['os_name'],
                'os_version' => $payload['device_facts']['os_version'] ?? null,
                'serial_number' => $payload['device_facts']['serial_number'] ?? null,
                'agent_version' => $payload['device_facts']['agent_version'],
                'status' => 'online',
                'last_seen_at' => now(),
                'tags' => array_filter([
                    'agent_build' => (string) ($payload['device_facts']['agent_build'] ?? ''),
                    'inventory' => is_array($payload['device_facts']['inventory'] ?? null) ? $payload['device_facts']['inventory'] : null,
                    'inventory_updated_at' => isset($payload['device_facts']['inventory']) ? now()->toIso8601String() : null,
                ], fn ($value) => $value !== ''),
            ]);

            if (! empty($payload['csr_pem'])) {
                DeviceIdentity::query()->create([
                    'id' => (string) Str::uuid(),
                    'device_id' => $device->id,
                    'identity_type' => 'mtls_cert',
                    'public_key_pem' => $payload['csr_pem'] ?? null,
                    'valid_from' => now(),
                    'valid_to' => now()->addYear(),
                    'revoked' => false,
                ]);
            }

            DeviceIdentity::query()->create([
                'id' => (string) Str::uuid(),
                'device_id' => $device->id,
                'identity_type' => 'request_signing_ed25519',
                'public_key_pem' => $requestSigningPublicKey,
                'cert_thumbprint_sha256' => hash('sha256', (string) base64_decode($requestSigningPublicKey, true)),
                'valid_from' => now(),
                'valid_to' => now()->addYear(),
                'revoked' => false,
            ]);

            $token->forceFill(['used_by_device_id' => $device->id])->save();
            if (in_array($token->purpose, ['kit', 'seal'], true) && $token->group_id) {
                DB::table('device_group_memberships')->insertOrIgnore(['device_group_id' => $token->group_id, 'device_id' => $device->id, 'created_at' => now()]);
            }

            return true;
        });

        if (! $consumed || ! $device instanceof Device) {
            return response()->json(['message' => 'Enrollment token invalid or expired'], 422);
        }

        // A kit or seal PC joined its group inside the transaction; now that it is committed it gets the group's policies and package installs.
        // A reused or rebound device is already a member and keeps its policy jobs, so only a new device is backfilled.
        if ($isNewDevice && in_array($token->purpose, ['kit', 'seal'], true) && $token->group_id) {
            try {
                app(\App\Services\Groups\DeviceGroupMembership::class)->backfill((string) $token->group_id, (string) $device->id, null);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($rebindDevice instanceof Device) {
            $auditLogger->log('device.rebind', 'device', $device->id, null, ['hostname' => $device->hostname, 'agent_version' => $device->agent_version, 'deployment_id' => $token->deployment_id], null, $device->id);
            try {
                app(\App\Services\Imaging\ImageDeploymentService::class)->onRebind($token, $device);
            } catch (\Throwable $e) {
                report($e);
            }
        } elseif ($token->purpose === 'kit') {
            try {
                app(\App\Services\Imaging\ImagingKitService::class)->onKitEnrolled($token, $device);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if ($token->purpose === 'seal') {
            try {
                app(\App\Services\Imaging\AgentSealService::class)->onSealEnrolled($token, $device, $sealReuse instanceof Device);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $auditLogger->log('device.enroll', 'device', $device->id, null, [
            'hostname' => $device->hostname,
            'os_name' => $device->os_name,
            'agent_version' => $device->agent_version,
            'signing_key_registered' => true,
        ], null, $device->id);
        $behaviorIngestToken = $this->ingestionAuth->ensureBehaviorIngestToken($device);

        return response()->json([
            'device_id' => $device->id,
            'identity' => [
                'type' => 'mtls_cert',
                'certificate_pem' => null,
                'ca_chain_pem' => [],
                'expires_at' => now()->addYear()->toIso8601String(),
            ],
            'bootstrap' => [
                'checkin_interval_seconds' => max(15, min(300, (int) config('services.endpoint_intelligence.checkin_interval_seconds', 60))),
                'nonce_window_seconds' => max(60, (int) config('services.endpoint_intelligence.nonce_window_seconds', 300)),
                'behavior_ingest_token' => $behaviorIngestToken ?: null,
                'mtls' => (string) app(\App\Services\Settings\SettingsService::class)->get('agent_transport.mtls', 'off'),
            ] + app(\App\Services\Inventory\InventoryMerger::class)->bootstrapFields([]),
        ], 201);
    }

    /**
     * Re-imaged PC: the device row, its groups, policies and history stay; its old keys and certificates are revoked and the new
     * request-signing key (generated by the freshly installed agent) is registered.
     */
    private function rebind(Device $device, array $payload, string $requestSigningPublicKey): Device
    {
        DeviceIdentity::query()->where('device_id', $device->id)->update(['revoked' => true, 'valid_to' => now()]);
        try {
            app(\App\Services\Pki\PkiService::class)->revokeDevice($device->id, 'Device re-imaged');
        } catch (\Throwable $e) {
            report($e);
        }

        $tags = is_array($device->tags) ? $device->tags : [];
        if (is_array($payload['device_facts']['inventory'] ?? null)) {
            $tags['inventory'] = $payload['device_facts']['inventory'];
            $tags['inventory_updated_at'] = now()->toIso8601String();
        }
        $tags['agent_build'] = (string) ($payload['device_facts']['agent_build'] ?? '');
        $tags['reimaged_at'] = now()->toIso8601String();
        $device->forceFill([
            'hostname' => $payload['device_facts']['hostname'],
            'os_name' => $payload['device_facts']['os_name'],
            'os_version' => $payload['device_facts']['os_version'] ?? null,
            'agent_version' => $payload['device_facts']['agent_version'],
            'status' => 'online',
            'last_seen_at' => now(),
            'tags' => $tags,
        ])->save();

        if (! empty($payload['csr_pem'])) {
            DeviceIdentity::query()->create([
                'id' => (string) Str::uuid(), 'device_id' => $device->id, 'identity_type' => 'mtls_cert', 'public_key_pem' => $payload['csr_pem'],
                'valid_from' => now(), 'valid_to' => now()->addYear(), 'revoked' => false,
            ]);
        }
        DeviceIdentity::query()->create([
            'id' => (string) Str::uuid(),
            'device_id' => $device->id,
            'identity_type' => 'request_signing_ed25519',
            'public_key_pem' => $requestSigningPublicKey,
            'cert_thumbprint_sha256' => hash('sha256', (string) base64_decode($requestSigningPublicKey, true)),
            'valid_from' => now(),
            'valid_to' => now()->addYear(),
            'revoked' => false,
        ]);

        return $device;
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Pki\PkiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * POST /api/v1/device/pki/certificate (device.auth): the agent sends a PKCS#10 request (subject CN=<device id>, ECDSA P-256)
 * and receives a short-lived client certificate for future mutual TLS. The agent does not call this yet
 * (docs/strategy/SETUP_AND_PKI.md, "Device client certificates"); the endpoint is exempt from the mTLS check so a device can bootstrap.
 */
class DevicePkiController extends Controller
{
    public function issue(Request $request, PkiService $pki, AuditLogger $audit): JsonResponse
    {
        $device = $request->attributes->get('authenticated_device');
        if (! $device) {
            return response()->json(['message' => 'Device authentication required.'], 401);
        }
        $data = $request->validate(['csr_pem' => ['required', 'string', 'max:8192']]);
        if (! $pki->isInitialised()) {
            return response()->json(['message' => 'This server has no internal certificate authority.'], 409);
        }

        try {
            $issued = $pki->issueDeviceCertificate((string) $device->id, (string) $data['csr_pem']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException) {
            return response()->json(['message' => 'The certificate could not be issued.'], 503);
        }

        $audit->log('device.pki.certificate.issued', 'device', (string) $device->id, null, [
            'serial' => $issued['serial'], 'not_after' => $issued['not_after'], 'fingerprint_sha256' => $issued['fingerprint_sha256'],
        ], null, (string) $device->id);

        return response()->json($issued, 201);
    }
}

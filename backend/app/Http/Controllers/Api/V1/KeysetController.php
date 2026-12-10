<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CommandEnvelopeSigner;
use App\Services\Trust\TrustRootService;
use Illuminate\Http\JsonResponse;

class KeysetController extends Controller
{
    /**
     * With an initialised trust root (php artisan dms:trust-root init) the keyset carries `root_signature`
     * (and, while open, `root_public_key` for the one-time migration pin and `root_rotation` after a rotation).
     * Without a root the legacy unsigned shape is returned, so agents in their migration window keep working.
     */
    public function index(CommandEnvelopeSigner $signer, TrustRootService $trust): JsonResponse
    {
        $signer->ensureActiveKey();

        $keys = $signer->keyset();

        try {
            return response()->json($trust->signedKeyset($keys));
        } catch (\RuntimeException) {
            // A root exists but its key cannot be used: never fall back to an unsigned keyset; tell the agent to retry later.
            return response()->json([
                'error' => 'trust_root_unusable',
                'message' => 'The server cannot sign the keyset right now (the trust root key is unreadable). An administrator must fix it: dmsctl status.',
            ], 503);
        }
    }
}

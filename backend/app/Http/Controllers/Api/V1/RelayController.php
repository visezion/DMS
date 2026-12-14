<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Relay;
use App\Services\Relay\RelayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Relay-facing API: enrolment (one-time token) and the signed heartbeat. See docs/strategy/AGENT_GATEWAY.md section 7. */
class RelayController extends Controller
{
    public function __construct(private readonly RelayService $relays)
    {
    }

    public function enroll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'relay_id' => ['required', 'string', 'max:128'],
            'public_key_base64' => ['required', 'string', 'max:200'],
            'enrolment_token' => ['required', 'string', 'max:200'],
            'version' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $this->relays->enroll($data['relay_id'], $data['public_key_base64'], $data['enrolment_token'], $data['version'] ?? null, $request->ip());
        if (! $result['ok']) {
            // One answer for every refusal: no hint whether the token, the relay id or the key was wrong.
            return response()->json(['message' => 'Relay enrollment failed.', 'reason' => 'enrolment_invalid'], 401);
        }

        return response()->json(['relay_id' => $result['relay']->relay_id]);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        /** @var Relay $relay */
        $relay = $request->attributes->get('relay');
        $status = $request->json()->all();
        if (isset($status['relay_id']) && strcasecmp((string) $status['relay_id'], $relay->relay_id) !== 0) {
            return response()->json(['message' => 'Heartbeat does not belong to the signing relay.', 'reason' => 'relay_id_mismatch'], 422);
        }

        $this->relays->recordHeartbeat($relay, $status, $request->ip());

        return response()->json(['ok' => true, 'server_time' => now()->toIso8601String()]);
    }
}

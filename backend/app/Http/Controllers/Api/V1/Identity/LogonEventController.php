<?php

namespace App\Http\Controllers\Api\V1\Identity;

use App\Http\Controllers\Controller;
use App\Services\Identity\Logon\LogonEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Batch ingestion of sign-in events from the built-in service. Idempotent on (service, request_id). No secrets are accepted. */
class LogonEventController extends Controller
{
    public function __construct(private readonly LogonEventService $events)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $raw = $request->json()->all();
        // Any key that looks like it carries a password or secret refuses the WHOLE batch before anything is read or stored.
        if (LogonEventService::containsSecretKey($raw)) {
            return response()->json(['message' => 'Passwords and secrets must never be sent to DMS.', 'reason' => 'password_field_rejected'], 422);
        }
        $list = array_is_list($raw) ? $raw : ($raw['events'] ?? null);
        if (! is_array($list)) {
            return response()->json(['message' => 'Send {"events":[...]}.', 'reason' => 'invalid_batch'], 422);
        }
        if (count($list) > LogonEventService::MAX_BATCH) {
            return response()->json(['message' => 'At most '.LogonEventService::MAX_BATCH.' events per batch.', 'reason' => 'batch_too_large'], 413);
        }

        $validator = validator(['events' => $list], [
            'events' => ['required', 'array', 'min:1'],
            'events.*.at' => ['required', 'date'],
            'events.*.request_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'events.*.username' => ['required', 'string', 'max:190'],
            'events.*.computer' => ['nullable', 'string', 'max:190'],
            'events.*.device_id' => ['nullable', 'string', 'max:64'],
            'events.*.op' => ['required', 'in:logon,unlock,change_password'],
            'events.*.result' => ['required', 'string', 'max:32', 'regex:/^[a-z_]+$/'],
            'events.*.reason' => ['nullable', 'string', 'max:255'],
            'events.*.latency_ms' => ['nullable', 'integer', 'min:0', 'max:600000'],
            'events.*.timings_ms' => ['nullable', 'array', 'max:20'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Invalid events.', 'errors' => $validator->errors()], 422);
        }

        $result = $this->events->ingest($request->attributes->get('identity_service'), $validator->validated()['events']);

        return response()->json($result + ['ok' => true]);
    }
}

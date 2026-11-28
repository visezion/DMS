<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Exceptions\ProtectionException;
use App\Models\Device;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionRecoveryQuery;
use App\Services\Protection\RecoveryCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recovery codes. Requires `protection.recovery`; the response endpoint is rate limited.
 */
class RecoveryController extends ProtectionApiController
{
    /**
     * (device, challenge, purpose, reason) -> response code. `emergency_recovery` is approval-gated: the first
     * call answers 202 with the approval request, and the same call after approval returns the code.
     */
    public function respond(Request $request, RecoveryCodeService $recovery): JsonResponse
    {
        $data = $this->validated($request->all(), [
            'device_id' => ['required', 'uuid'],
            'challenge' => ['required', 'string', 'max:32'],
            'purpose' => ['required', 'string', 'in:'.implode(',', ProtectionStatus::RECOVERY_PURPOSES)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $user = $this->requirePermission($request, ProtectionActionCatalog::PERM_RECOVERY);
        $device = Device::query()->find($data['device_id']) ?? throw ProtectionException::notFound('Device not found.');

        $result = $recovery->respond($device, $data['challenge'], $data['purpose'], $data['reason'], $user);

        if ($result['status'] === 'approval_required') {
            return response()->json([
                'status' => 'approval_required',
                'message' => 'This purpose needs an approval. Ask an approver to approve the request, then repeat this call to receive the code.',
                'operation' => ProtectionPresenter::recoveryOperation($result['operation']),
                'approval' => ProtectionPresenter::approval($result['approval']),
            ], 202);
        }

        // The code travels only in this response; it is neither stored nor logged and must not be cached.
        return response()->json([
            'status' => 'issued',
            'code' => $result['code'],
            'purpose' => $data['purpose'],
            'device_id' => $device->id,
            'operation' => ProtectionPresenter::recoveryOperation($result['operation']),
        ])->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }

    /**
     * Forgets the stored recovery key so that the next key the engine delivers is stored (RECOVERY_GUIDE R9).
     */
    public function forgetKey(Request $request, string $deviceId, RecoveryCodeService $recovery): JsonResponse
    {
        $data = $this->validated($request->all(), ['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $user = $this->requirePermission($request, ProtectionActionCatalog::PERM_RECOVERY);
        $device = Device::query()->find($deviceId) ?? throw ProtectionException::notFound('Device not found.');

        $result = $recovery->forgetKey($device, $data['reason'], $user);

        return response()->json(['status' => 'forgotten', 'device_id' => $device->id] + $result);
    }

    public function operations(Request $request, ProtectionRecoveryQuery $operations): JsonResponse
    {
        $params = $this->validated($request->query(), [
            'device_id' => ['nullable', 'uuid'],
            'purpose' => ['nullable', 'string', 'in:'.implode(',', ProtectionStatus::RECOVERY_PURPOSES)],
            'status' => ['nullable', 'string', 'in:issued,pending_approval,approved,rejected,expired'],
            'requested_by' => ['nullable', 'integer'],
        ]);
        $paging = $this->paging($request);

        return $this->paginated($operations->operations($params, $paging['per_page'], $paging['page']));
    }

    public function coverage(ProtectionRecoveryQuery $operations): JsonResponse
    {
        return response()->json($operations->keyCoverage());
    }
}

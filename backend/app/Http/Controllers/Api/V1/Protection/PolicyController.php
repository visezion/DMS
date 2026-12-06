<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Services\Protection\Queries\ProtectionPolicyQuery;
use App\Services\Protection\WorkstationProtectionRuleValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Protection policies are ordinary policies (existing policy system) whose rule type is
 * `workstation_protection`; this controller lists them and validates a configuration without saving it.
 */
class PolicyController extends ProtectionApiController
{
    public function index(Request $request, ProtectionPolicyQuery $policies): JsonResponse
    {
        $params = $this->validated($request->query(), ['search' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $policies->policies($params['search'] ?? null)]);
    }

    /**
     * Validates a workstation_protection config (including the exclusion deny-list) and returns the normalised copy.
     */
    public function validateConfig(Request $request, WorkstationProtectionRuleValidator $validator): JsonResponse
    {
        $config = $request->input('config');
        $result = $validator->validate(is_array($config) ? $config : null);

        return response()->json([
            'valid' => $result['valid'],
            'errors' => $result['errors'],
            'config' => $result['valid'] ? $result['config'] : null,
        ], $result['valid'] ? 200 : 422);
    }
}

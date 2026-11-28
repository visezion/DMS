<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Services\Protection\Queries\ProtectionOverviewQuery;
use App\Services\Protection\Queries\ProtectionReportQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OverviewController extends ProtectionApiController
{
    public function show(ProtectionOverviewQuery $overview): JsonResponse
    {
        return response()->json($overview->overview());
    }

    public function report(Request $request, ProtectionReportQuery $reports): JsonResponse
    {
        $data = $this->validated($request->query(), [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        return response()->json($reports->summary($data['from'] ?? null, $data['to'] ?? null));
    }
}

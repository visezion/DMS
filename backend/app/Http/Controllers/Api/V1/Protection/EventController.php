<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionEventQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventController extends ProtectionApiController
{
    public function index(Request $request, ProtectionEventQuery $events): JsonResponse
    {
        $params = $this->validated($request->query(), [
            'device_id' => ['nullable', 'uuid'],
            'group_id' => ['nullable', 'uuid'],
            'type' => ['nullable', 'string', 'max:500'],
            'severity' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'string', 'in:engine,server'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:100'],
            'order' => ['nullable', 'string', 'in:asc,desc'],
        ]);
        $paging = $this->paging($request, 50);

        if (! empty($params['severity'])) {
            $unknown = array_diff(array_filter(array_map('trim', explode(',', (string) $params['severity']))), ProtectionStatus::SEVERITIES);
            if ($unknown !== []) {
                throw \App\Exceptions\ProtectionException::validation(['severity' => ['Unknown severity: '.implode(', ', $unknown).'. Allowed: '.implode(', ', ProtectionStatus::SEVERITIES).'.']]);
            }
        }

        return $this->paginated($events->paginate($params, $paging['per_page'], $paging['page']));
    }

    public function types(ProtectionEventQuery $events): JsonResponse
    {
        return response()->json(['types' => $events->types(), 'severities' => ProtectionStatus::SEVERITIES]);
    }

    public function trend(Request $request, ProtectionEventQuery $events): JsonResponse
    {
        $params = $this->validated($request->query(), ['days' => ['nullable', 'integer', 'min:1', 'max:365']]);

        return response()->json(['data' => $events->dailyTrend((int) ($params['days'] ?? 14))]);
    }
}

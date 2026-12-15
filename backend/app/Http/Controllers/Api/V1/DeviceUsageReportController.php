<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\SoftwareUsage\SoftwareUsageIngestor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * POST device/usage-report: the agent's daily per-program usage (schema dms.usage.v1). Device-authenticated like the other device
 * endpoints (device.auth middleware); a device can only report for itself. Answers {"accepted": n}.
 */
class DeviceUsageReportController extends Controller
{
    public function store(Request $request, SoftwareUsageIngestor $ingestor): JsonResponse
    {
        $device = $request->attributes->get('authenticated_device');
        if (! $device instanceof Device) {
            // Only a request the middleware tied to a known device may report.
            return response()->json(['message' => 'Device request authentication failed.', 'reason' => 'unknown_device'], 401);
        }

        $today = now()->utc()->startOfDay();
        $validator = Validator::make($request->all(), [
            'schema' => ['nullable', 'in:dms.usage.v1'],
            'reports' => ['required', 'array', 'min:1', 'max:'.SoftwareUsageIngestor::MAX_REPORTS],
            'reports.*' => ['array'],
            'reports.*.day' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today->copy()->subDays(SoftwareUsageIngestor::MAX_DAYS_BACK)->toDateString(),
                'before_or_equal:'.$today->copy()->addDays(SoftwareUsageIngestor::MAX_DAYS_AHEAD)->toDateString()],
            'reports.*.programs' => ['present', 'array', 'max:'.SoftwareUsageIngestor::MAX_PROGRAMS],
            'reports.*.programs.*' => ['array'],
            'reports.*.programs.*.exe' => ['required', 'string', 'max:200'],
            'reports.*.programs.*.path' => ['required', 'string', 'max:400'],
            'reports.*.programs.*.product' => ['nullable', 'string', 'max:200'],
            'reports.*.programs.*.publisher' => ['nullable', 'string', 'max:200'],
            'reports.*.programs.*.minutes' => ['required', 'integer', 'between:0,1440'],
            'reports.*.programs.*.launches' => ['nullable', 'integer', 'between:0,100000'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'The usage report is not valid.', 'errors' => $validator->errors()], 422);
        }

        $accepted = $ingestor->ingest($device, array_values($validator->validated()['reports']));

        return response()->json(['accepted' => $accepted]);
    }
}

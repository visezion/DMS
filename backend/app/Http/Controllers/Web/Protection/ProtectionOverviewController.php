<?php

namespace App\Http\Controllers\Web\Protection;

use App\Models\ApprovalRequest;
use App\Services\Protection\ProtectionApprovalGuard;
use App\Models\DeviceProtectionState;
use App\Services\Protection\Queries\ProtectionCommandQuery;
use App\Services\Protection\Queries\ProtectionDeviceQuery;
use App\Services\Protection\Queries\ProtectionEventQuery;
use App\Services\Protection\Queries\ProtectionOverviewQuery;
use App\Services\Protection\Queries\ProtectionReleaseQuery;
use App\Services\Protection\Queries\ProtectionReportQuery;
use App\Support\Protection\PlainStatus;
use App\Support\Protection\UiOperations;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Protection Overview and Reports and Analytics: read-only pages over the same query classes the REST API uses.
 */
class ProtectionOverviewController extends ProtectionWebController
{
    public function overview(
        Request $request,
        ProtectionOverviewQuery $overview,
        ProtectionReleaseQuery $releases,
        ProtectionCommandQuery $commands,
        ProtectionEventQuery $events,
        ProtectionDeviceQuery $devices,
    ): View {
        $access = $this->access($request);
        $attention = $devices->paginate(['status' => PlainStatus::GROUPS[PlainStatus::GROUP_ATTENTION]], 6, 'display_status')->items();
        $waiting = [];
        foreach (DeviceProtectionState::query()->whereIn('device_id', array_column($attention, 'device_id'))->get(['device_id', 'providers', 'active_provider', 'errors']) as $state) {
            $pending = PlainStatus::pendingRestart(['providers' => $state->providers, 'active_provider' => $state->active_provider, 'errors' => $state->errors]);
            if ($pending !== null) {
                $waiting[$state->device_id] = $pending;
            }
        }

        return view('admin.protection.overview', [
            'can' => $access->flags(),
            'ops' => UiOperations::picker($access),
            // The few computers that need someone: not protected, restart pending, a problem, or never reported
            // (offline ones are counted, not listed).
            'attention' => $attention,
            'waiting' => $waiting,
            'overview' => $overview->overview(15, 5),
            'activeReleases' => $releases->active(),
            'recentCommands' => $commands->paginate([], 8, 1)->items(),
            'trend' => $events->dailyTrend(14),
            'pendingApprovals' => ApprovalRequest::query()
                ->whereIn('request_type', ProtectionApprovalGuard::REQUEST_TYPES)
                ->where('status', 'pending')
                ->count(),
        ]);
    }

    public function reports(Request $request, ProtectionReportQuery $reports): View
    {
        $validator = Validator::make($request->query(), [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $input = $validator->fails() ? [] : $validator->validated();

        // Dates are whole days in the application timezone, both ends inclusive.
        $from = ! empty($input['from']) ? $input['from'].' 00:00:00' : null;
        $to = ! empty($input['to']) ? $input['to'].' 23:59:59' : null;
        $summary = $reports->summary($from, $to);

        return view('admin.protection.reports', [
            'can' => $this->access($request)->flags(),
            'summary' => $summary,
            'invalidRange' => $validator->fails(),
            'from' => CarbonImmutable::parse($summary['range']['from'])->setTimezone(config('app.timezone'))->format('Y-m-d'),
            'to' => CarbonImmutable::parse($summary['range']['to'])->setTimezone(config('app.timezone'))->format('Y-m-d'),
        ]);
    }
}

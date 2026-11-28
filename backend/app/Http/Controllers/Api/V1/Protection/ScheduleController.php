<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Exceptions\ProtectionException;
use App\Models\MaintenanceSchedule;
use App\Models\ProtectionBlackoutPeriod;
use App\Services\Protection\Maintenance\BlackoutService;
use App\Services\Protection\Maintenance\MaintenanceScheduleService;
use App\Services\Protection\Queries\ProtectionScheduleQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Maintenance schedules, their executions and blackout periods. Reads go through ProtectionScheduleQuery (shared with
 * the dashboard pages), writes through MaintenanceScheduleService and BlackoutService.
 */
class ScheduleController extends ProtectionApiController
{
    public function index(Request $request, ProtectionScheduleQuery $schedules): JsonResponse
    {
        $params = $this->validated($request->query(), [
            'enabled' => ['nullable', 'boolean'],
            'target_type' => ['nullable', 'string', 'in:device,group,all'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $paging = $this->paging($request);

        return $this->paginated($schedules->schedules($params, $paging['per_page'], $paging['page']));
    }

    public function show(string $scheduleId, ProtectionScheduleQuery $schedules): JsonResponse
    {
        return response()->json($schedules->find($scheduleId) ?? throw ProtectionException::notFound('Maintenance schedule not found.'));
    }

    public function store(Request $request, MaintenanceScheduleService $service, ProtectionScheduleQuery $schedules): JsonResponse
    {
        $user = $this->actor($request);
        $schedule = $service->create($this->scheduleInput($request), $user->id);

        return response()->json($schedules->present($schedule), 201);
    }

    public function update(Request $request, string $scheduleId, MaintenanceScheduleService $service, ProtectionScheduleQuery $schedules): JsonResponse
    {
        $user = $this->actor($request);
        $schedule = $service->update($this->find($scheduleId), $this->scheduleInput($request), $user->id);

        return response()->json($schedules->present($schedule));
    }

    public function destroy(Request $request, string $scheduleId, MaintenanceScheduleService $service): JsonResponse
    {
        $service->delete($this->find($scheduleId), $this->actor($request)->id);

        return response()->json(['deleted' => true]);
    }

    /**
     * Next occurrences of a schedule definition without saving it (form preview).
     */
    public function preview(Request $request, MaintenanceScheduleService $service): JsonResponse
    {
        $count = (int) ($this->validated($request->all(), ['count' => ['nullable', 'integer', 'min:1', 'max:25']])['count'] ?? 5);

        return response()->json(['data' => $service->preview($request->all(), $count)]);
    }

    public function executions(Request $request, string $scheduleId, ProtectionScheduleQuery $schedules): JsonResponse
    {
        $schedule = $this->find($scheduleId);

        return $this->executionList($request, $schedules, $schedule->id);
    }

    public function allExecutions(Request $request, ProtectionScheduleQuery $schedules): JsonResponse
    {
        return $this->executionList($request, $schedules, null);
    }

    // ------------------------------------------------------------------------------------------------
    // Blackout periods
    // ------------------------------------------------------------------------------------------------

    public function blackouts(Request $request, ProtectionScheduleQuery $schedules): JsonResponse
    {
        $params = $this->validated($request->query(), [
            'active' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $paging = $this->paging($request);

        return $this->paginated($schedules->blackouts($params, $paging['per_page'], $paging['page']));
    }

    public function storeBlackout(Request $request, BlackoutService $service, ProtectionScheduleQuery $schedules): JsonResponse
    {
        $blackout = $service->create($request->only(['name', 'starts_at', 'ends_at', 'target_type', 'target_id', 'reason', 'enabled']), $this->actor($request)->id);

        return response()->json($schedules->presentBlackout($blackout), 201);
    }

    public function updateBlackout(Request $request, string $blackoutId, BlackoutService $service, ProtectionScheduleQuery $schedules): JsonResponse
    {
        $blackout = ProtectionBlackoutPeriod::query()->find($blackoutId) ?? throw ProtectionException::notFound('Blackout period not found.');
        $updated = $service->update($blackout, $request->only(['name', 'starts_at', 'ends_at', 'target_type', 'target_id', 'reason', 'enabled']), $this->actor($request)->id);

        return response()->json($schedules->presentBlackout($updated));
    }

    public function destroyBlackout(Request $request, string $blackoutId, BlackoutService $service): JsonResponse
    {
        $blackout = ProtectionBlackoutPeriod::query()->find($blackoutId) ?? throw ProtectionException::notFound('Blackout period not found.');
        $service->delete($blackout, $this->actor($request)->id);

        return response()->json(['deleted' => true]);
    }

    // ------------------------------------------------------------------------------------------------

    private function find(string $scheduleId): MaintenanceSchedule
    {
        return MaintenanceSchedule::query()->find($scheduleId) ?? throw ProtectionException::notFound('Maintenance schedule not found.');
    }

    /**
     * Only whitelisted fields reach the service (it validates the values).
     *
     * @return array<string,mixed>
     */
    private function scheduleInput(Request $request): array
    {
        return $request->only([
            'name', 'description', 'target_type', 'target_id', 'recurrence_type', 'recurrence_interval', 'weekdays',
            'day_of_month', 'start_date', 'end_date', 'local_start_time', 'timezone', 'duration_minutes', 'tasks',
            'require_no_users', 'lock_users', 'on_failure', 'restart_delay_seconds', 'notify', 'max_concurrency', 'enabled',
        ]);
    }

    private function executionList(Request $request, ProtectionScheduleQuery $schedules, ?string $scheduleId): JsonResponse
    {
        $params = $this->validated($request->query(), [
            'device_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $paging = $this->paging($request);

        return $this->paginated($schedules->executions($params, $paging['per_page'], $paging['page'], $scheduleId));
    }
}

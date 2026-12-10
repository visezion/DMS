<?php

namespace App\Http\Controllers\Web\Protection;

use App\Models\Device;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionEventQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Protection Events: the engine and server event feed with filters and a daily severity trend.
 */
class ProtectionEventController extends ProtectionWebController
{
    private const PER_PAGE = 50;

    public function index(Request $request, ProtectionEventQuery $events): View
    {
        $filters = $this->filters($request);
        $types = $events->types();
        if (isset($filters['type']) && ! in_array($filters['type'], $types, true)) {
            unset($filters['type']);
        }

        $deviceName = isset($filters['device_id']) ? Device::query()->whereKey($filters['device_id'])->value('hostname') : null;

        return view('admin.protection.events', [
            'can' => $this->access($request)->flags(),
            'events' => $this->linkable($events->paginate($filters + $this->dateBounds($request), self::PER_PAGE, $this->pageNumber($request)), $request),
            'filters' => $filters,
            'fromInput' => \App\Support\QueryText::get($request, 'from', ''),
            'toInput' => \App\Support\QueryText::get($request, 'to', ''),
            'types' => $types,
            'severities' => ProtectionStatus::SEVERITIES,
            'groups' => $this->groupOptions(),
            'deviceName' => $deviceName,
            'trend' => $events->dailyTrend(14),
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function filters(Request $request): array
    {
        $filters = [];

        $device = strtolower(trim(\App\Support\QueryText::get($request, 'device_id', '')));
        if (Str::isUuid($device)) {
            $filters['device_id'] = $device;
        }
        $group = strtolower(trim(\App\Support\QueryText::get($request, 'group_id', '')));
        if (Str::isUuid($group)) {
            $filters['group_id'] = $group;
        }
        $type = trim(\App\Support\QueryText::get($request, 'type', ''));
        if ($type !== '') {
            $filters['type'] = mb_substr($type, 0, 100);
        }
        $severity = array_values(array_intersect(array_filter(array_map('trim', explode(',', \App\Support\QueryText::get($request, 'severity', '')))), ProtectionStatus::SEVERITIES));
        if ($severity !== []) {
            $filters['severity'] = $severity;
        }
        if (in_array($request->query('source'), ['engine', 'server'], true)) {
            $filters['source'] = \App\Support\QueryText::get($request, 'source');
        }
        $search = trim(\App\Support\QueryText::get($request, 'search', ''));
        if ($search !== '') {
            $filters['search'] = mb_substr($search, 0, 100);
        }
        if ($request->query('order') === 'asc') {
            $filters['order'] = 'asc';
        }

        return $filters;
    }

    /**
     * Whole days in the application timezone, both ends inclusive.
     *
     * @return array<string,string>
     */
    private function dateBounds(Request $request): array
    {
        $bounds = [];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', \App\Support\QueryText::get($request, 'from', '')) === 1) {
            $bounds['from'] = $request->query('from').' 00:00:00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', \App\Support\QueryText::get($request, 'to', '')) === 1) {
            $bounds['to'] = $request->query('to').' 23:59:59';
        }

        return $bounds;
    }
}

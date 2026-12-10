<?php

namespace App\Http\Controllers\Web\Audit;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Permission;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuditController extends Controller
{
    public function audit(Request $request): View
    {
        // Filters (the page said "filter the list" but had none: GUI test, 2026-12-08).
        // A query value that is not a plain string (action[]=x) is ignored instead of crashing.
        $text = static fn (string $key): string => is_string($request->query($key)) ? $request->query($key) : '';
        $filters = [
            'action' => mb_substr(trim($text('action')), 0, 120),
            'user' => $text('user'),
            'from' => $text('from'),
            'to' => $text('to'),
        ];
        $date = function (string $value): ?string {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                return null;
            }
            [$y, $m, $d] = array_map('intval', explode('-', $value));

            return checkdate($m, $d, $y) ? $value : null;
        };
        // A date filter that cannot be used is said so instead of silently showing everything.
        $dateError = null;
        foreach (['from', 'to'] as $key) {
            if ($filters[$key] !== '' && $date($filters[$key]) === null) {
                $dateError = $key === 'from'
                    ? 'The "From" date is not a valid date (use the form year-month-day). The list is not filtered by it.'
                    : 'The "To" date is not a valid date (use the form year-month-day). The list is not filtered by it.';
                break;
            }
        }
        if ($dateError === null && $date($filters['from']) !== null && $date($filters['to']) !== null && $filters['from'] > $filters['to']) {
            $dateError = 'The "From" date is after the "To" date, so no event can match. Swap the two dates.';
        }
        $logs = AuditLog::query()
            ->when($filters['action'] !== '', fn ($q) => $q->where('action', 'like', '%'.addcslashes($filters['action'], '%_\\').'%'))
            ->when(ctype_digit($filters['user']), fn ($q) => $q->where('actor_user_id', (int) $filters['user']))
            ->when($date($filters['from']) !== null, fn ($q) => $q->where('created_at', '>=', $date($filters['from']).' 00:00:00'))
            ->when($date($filters['to']) !== null, fn ($q) => $q->where('created_at', '<=', $date($filters['to']).' 23:59:59'))
            ->latest('id')
            ->paginate(40)
            ->withQueryString();
        $users = \App\Models\User::query()->orderBy('name')->get(['id', 'name']);

        return view('admin.audit', [
            'logs' => $logs,
            'users' => $users,
            'userNames' => $users->pluck('name', 'id'),
            'deviceNames' => Device::query()->whereIn('id', $logs->getCollection()->pluck('actor_device_id')->filter()->unique())->pluck('hostname', 'id'),
            'filters' => $filters,
            'dateError' => $dateError,
            'filtered' => $filters['action'] !== '' || ctype_digit($filters['user']) || $date($filters['from']) !== null || $date($filters['to']) !== null,
            'permissions' => Permission::query()->orderBy('slug')->get(['id', 'slug']),
        ]);
    }

    /**
     * The stored before/after of an event as readable JSON. Secrets are redacted when the event is recorded; values under names
     * that look like secrets are masked here as well, in case an older row slipped through.
     */
    public static function pretty(?array $data): ?string
    {
        if ($data === null || $data === []) {
            return null;
        }
        $mask = function (mixed $value) use (&$mask): mixed {
            if (! is_array($value)) {
                return $value;
            }
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = is_string($key) && preg_match('/pass|secret|token|private|api[_-]?key|credential|recovery|otp|hash/i', $key) === 1
                    ? '[hidden]'
                    : $mask($item);
            }

            return $out;
        };

        return json_encode($mask($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null;
    }
}

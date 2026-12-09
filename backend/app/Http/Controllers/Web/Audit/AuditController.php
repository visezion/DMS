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
        $filters = [
            'action' => mb_substr(trim((string) $request->query('action', '')), 0, 120),
            'user' => (string) $request->query('user', ''),
            'from' => (string) $request->query('from', ''),
            'to' => (string) $request->query('to', ''),
        ];
        $date = fn (string $value): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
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
            'filtered' => $filters['action'] !== '' || ctype_digit($filters['user']) || $date($filters['from']) !== null || $date($filters['to']) !== null,
            'permissions' => Permission::query()->orderBy('slug')->get(['id', 'slug']),
        ]);
    }
}

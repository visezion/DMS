<?php

namespace App\Http\Controllers\Web\Identity;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Identity\Logon\LogonEventService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Authentication Activity: successes and failures of Windows sign-ins, latency, filters and a bucketed chart. Never any password. */
class AuthenticationActivityController extends Controller
{
    public function __construct(private readonly LogonEventService $events)
    {
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'window' => ['nullable', 'in:1h,24h,7d,30d'], 'result' => ['nullable', 'string', 'max:32'],
            'user' => ['nullable', 'string', 'max:190'], 'computer' => ['nullable', 'string', 'max:190'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
        ]);
        $filters['window'] = $filters['window'] ?? '24h';

        $rows = $this->events->query($filters)->orderByDesc('at')->paginate(50)->withQueryString();
        $devices = Device::query()->whereIn('id', $rows->pluck('device_id')->filter()->unique()->all())->pluck('hostname', 'id');

        return view('admin.identity.logon.activity', [
            'filters' => $filters, 'rows' => $rows, 'stats' => $this->events->stats($filters), 'devices' => $devices,
            'canDevices' => (bool) $request->user()->hasPermission('devices.read'),
        ]);
    }
}

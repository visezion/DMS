<?php

namespace App\Http\Controllers\Web\Identity;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Identity\Logon\LogonEventService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Authentication Activity: successes and failures of Windows sign-ins, latency, filters and a bucketed chart. Never any password. */
class AuthenticationActivityController extends Controller
{
    public function __construct(private readonly LogonEventService $events)
    {
    }

    public function index(Request $request): View
    {
        // A bad date or a reversed range is said on the page (every problem, not only the first) instead of an empty list or a redirect.
        $query = $request->query();
        // The reversed-range rule only applies when "from" is a filled, valid date (an empty "from" next to a filled "to" is normal).
        $from = $query['from'] ?? null;
        $toRules = ['nullable', 'date'];
        if (is_string($from) && trim($from) !== '' && strtotime($from) !== false) {
            $toRules[] = 'after_or_equal:from';
        }
        $validator = Validator::make($query, [
            'window' => ['nullable', 'in:1h,24h,7d,30d'], 'result' => ['nullable', 'string', 'max:32'],
            'user' => ['nullable', 'string', 'max:190'], 'computer' => ['nullable', 'string', 'max:190'],
            'from' => ['nullable', 'date'], 'to' => $toRules,
        ], [
            'from.date' => 'The "From" date is not a valid date and is not used.',
            'to.date' => 'The "To" date is not a valid date and is not used.',
            'to.after_or_equal' => 'The "To" date is before the "From" date, so the "To" date is not used. Swap the two dates.',
            'window.in' => 'The time window is not one of the choices and is not used.',
        ]);
        $filterErrors = $validator->errors()->all();
        $filters = array_filter($validator->valid(), fn ($v) => $v !== null && $v !== '');
        $filters['window'] = $filters['window'] ?? '24h';

        $rows = $this->events->query($filters)->orderByDesc('at')->paginate(50)->withQueryString();
        $devices = Device::query()->whereIn('id', $rows->pluck('device_id')->filter()->unique()->all())->pluck('hostname', 'id');

        return view('admin.identity.logon.activity', [
            'filters' => $filters, 'filterErrors' => $filterErrors, 'rows' => $rows, 'stats' => $this->events->stats($filters), 'devices' => $devices,
            'canDevices' => (bool) $request->user()->hasPermission('devices.read'),
        ]);
    }
}

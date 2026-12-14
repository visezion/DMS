<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Diagnostics;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Diagnostics\DeviceDiagnosis;
use App\Services\Diagnostics\DiagnosticsJobs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** "Diagnose this PC" on the device page: ask for a diagnosis (read only) and poll until it arrives. */
class DeviceDiagnosisController extends Controller
{
    public function __construct(private readonly DiagnosticsJobs $diagnostics)
    {
    }

    public function request(Request $request, string $deviceId): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $this->diagnostics->expireStale($device->id);
        // "Is one waiting? else request" is one step under a lock on the device row, so a double click asks the PC once.
        DB::transaction(function () use ($device, $request): void {
            Device::query()->whereKey($device->id)->lockForUpdate()->first();
            $waiting = DeviceDiagnosis::query()->where('device_id', $device->id)->where('status', DeviceDiagnosis::REQUESTED)->exists();
            if (! $waiting) {
                $this->diagnostics->request($device, $request->user()?->id);
            }
        });

        return redirect()->to(route('admin.devices.show', ['deviceId' => $device->id]).'#diagnose');
    }

    public function status(string $deviceId): JsonResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $this->diagnostics->expireStale($device->id);
        $latest = DeviceDiagnosis::query()->where('device_id', $device->id)->latest('requested_at')->latest('created_at')->first();
        if ($latest === null) {
            return response()->json(['id' => null, 'status' => 'none', 'waiting' => false, 'seconds_left' => 0]);
        }
        $left = $latest->isWaiting() && $latest->requested_at !== null
            ? max(0, DiagnosticsJobs::MANUAL_TIMEOUT_SECONDS - (int) $latest->requested_at->diffInSeconds(now()))
            : 0;

        return response()->json(['id' => $latest->id, 'status' => $latest->status, 'waiting' => $latest->isWaiting(), 'seconds_left' => $left, 'worst' => $latest->worst]);
    }
}

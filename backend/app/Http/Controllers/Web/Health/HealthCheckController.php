<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Health;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Health\HealthCheckRun;
use App\Services\AuditLogger;
use App\Services\Health\DeployedVersion;
use App\Services\Health\HealthCheckRunner;
use App\Services\Health\HealthCheckSettings;
use App\Services\Health\HealthCheckVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The health check page: choose the test PC, run it now, read the last result and the history. Every change and run is audited. */
class HealthCheckController extends Controller
{
    public function __construct(
        private readonly HealthCheckSettings $settings,
        private readonly HealthCheckRunner $runner,
        private readonly DeployedVersion $version,
    ) {
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $this->runner->refresh();
        $runs = HealthCheckRun::query()->latest('started_at')->limit(20)->get();
        $devices = Device::query()->where('status', '!=', 'pending')->orderBy('hostname')->limit(1000)->get(['id', 'hostname', 'status', 'last_seen_at']);
        $testId = $this->settings->testDeviceId();

        return view('admin.health.index', [
            'testDeviceId' => $testId,
            'testDevice' => $testId !== null ? $devices->firstWhere('id', $testId) : null,
            'devices' => $devices,
            'last' => $runs->first(),
            'runs' => $runs,
            'seesServer' => HealthCheckVisibility::seesServerChecks($user),
            'deployed' => $this->version->label(),
        ]);
    }

    public function saveSettings(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['test_device_id' => ['nullable', 'uuid']]);
        $id = $data['test_device_id'] ?? null;
        if ($id !== null && $id !== '' && Device::query()->where('id', $id)->where('status', '!=', 'pending')->doesntExist()) {
            return back()->withErrors(['test_device_id' => 'Choose a PC from the list.'])->withInput();
        }
        $before = $this->settings->testDeviceId();
        $new = ($id === null || $id === '') ? null : $id;
        $this->settings->setTestDeviceId($new, $request->user()?->id);
        $audit->log('health_check.settings.changed', 'health_check', 'settings', ['test_device_id' => $before], ['test_device_id' => $new], $request->user()?->id);

        return redirect()->route('admin.health-check')->with('status', 'Health check settings saved.');
    }

    public function run(Request $request): RedirectResponse
    {
        $this->runner->refresh();
        if (HealthCheckRun::query()->where('status', HealthCheckRun::RUNNING)->exists()) {
            return redirect()->route('admin.health-check')->with('status', 'A health check is already running. Wait for it to finish.');
        }
        $this->runner->run('manual', $request->user()?->id, ! HealthCheckVisibility::seesServerChecks($request->user()));

        return redirect()->route('admin.health-check')->with('status', 'The health check ran.');
    }

    public function status(Request $request): JsonResponse
    {
        $this->runner->refresh();
        $last = HealthCheckRun::query()->latest('started_at')->first();

        return response()->json(['id' => $last?->id, 'status' => $last !== null ? HealthCheckVisibility::visibleStatus($last, $request->user()) : 'none', 'running' => $last?->status === HealthCheckRun::RUNNING]);
    }
}

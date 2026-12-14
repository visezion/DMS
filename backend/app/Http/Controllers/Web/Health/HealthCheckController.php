<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Health;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Health\HealthCheckRun;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Health\DeployedVersion;
use App\Services\Health\HealthCheckRunner;
use App\Services\Health\HealthCheckSettings;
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

    /** Server checks belong to the server operator: in a multi-tenant install an organization's users see only the PC checks. */
    public static function seesServerChecks(?User $user): bool
    {
        return (bool) config('dms.standalone_mode', true) || empty($user?->tenant_id);
    }

    /**
     * The results a user may see, and the status those results alone add up to.
     *
     * @param  array<int,array<string,mixed>>  $results
     * @return array<int,array<string,mixed>>
     */
    public static function visibleResults(array $results, ?User $user): array
    {
        return self::seesServerChecks($user) ? $results : array_values(array_filter($results, fn ($r) => ($r['scope'] ?? '') !== 'server'));
    }

    /** The status of a run as the user sees it: only the results that user may see add up. */
    public static function visibleStatus(HealthCheckRun $run, ?User $user): string
    {
        if ($run->status === HealthCheckRun::RUNNING) {
            return HealthCheckRun::RUNNING;
        }

        return self::seesServerChecks($user) ? (string) $run->status : HealthCheckRunner::overall(self::visibleResults((array) $run->results, $user));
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
            'seesServer' => self::seesServerChecks($user),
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
        $this->runner->run('manual', $request->user()?->id, ! self::seesServerChecks($request->user()));

        return redirect()->route('admin.health-check')->with('status', 'The health check ran.');
    }

    public function status(Request $request): JsonResponse
    {
        $this->runner->refresh();
        $last = HealthCheckRun::query()->latest('started_at')->first();

        return response()->json(['id' => $last?->id, 'status' => $last !== null ? self::visibleStatus($last, $request->user()) : 'none', 'running' => $last?->status === HealthCheckRun::RUNNING]);
    }
}

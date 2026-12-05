<?php

namespace App\Services\Automation\Actions;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\Patch\PatchDeviceScan;
use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;

/**
 * device.verify: re-checks a fact on every device of the run, polling until it holds or timeout_minutes pass.
 * checks: protection_state (expect: protected|unprotected|... = effective protection state), online (within_minutes, default 20),
 * patch_clean (no critical update missing in the latest scan). Read-only.
 */
final class DeviceVerifyAction extends BaseAction
{
    public const CHECKS = ['protection_state', 'online', 'patch_clean'];

    public function key(): string { return 'device.verify'; }
    public function label(): string { return 'Verify a device fact'; }
    public function risk(): string { return 'read'; }
    public function describe(): string { return 'Params: check (protection_state|online|patch_clean), expect (for protection_state), within_minutes (online), timeout_minutes (default 30), device_ids.'; }

    public function validate(array $params): array
    {
        $errors = [];
        if (! in_array($params['check'] ?? null, self::CHECKS, true)) {
            $errors[] = 'device.verify: check must be one of '.implode(', ', self::CHECKS).'.';
        }
        if (($params['check'] ?? null) === 'protection_state' && empty($params['expect'])) {
            $errors[] = 'device.verify: protection_state needs "expect".';
        }

        return $errors;
    }

    public function execute(ActionContext $context): ActionResult
    {
        $targets = $context->targets();
        if ($targets === []) {
            return ActionResult::done(['all_ok' => true, 'failing_device_ids' => []], 'No devices to verify.');
        }
        $state = $context->state + ['started' => now()->timestamp];
        $failing = $this->failing((string) $context->param('check'), $context, $targets);
        if ($failing === []) {
            return ActionResult::done(['all_ok' => true, 'failing_device_ids' => []], 'Verified on '.count($targets).' device(s).', count($targets), 0);
        }
        $deadline = $state['started'] + 60 * max(1, min(1440, (int) $context->param('timeout_minutes', 30)));
        if (now()->timestamp < $deadline) {
            return ActionResult::waiting($state, 30, count($failing).' device(s) do not match yet.');
        }

        return ActionResult::failed('Verification failed on '.count($failing).' of '.count($targets).' device(s).', false, ['all_ok' => false, 'failing_device_ids' => $failing]);
    }

    public function simulate(ActionContext $context): ActionResult
    {
        return ActionResult::done(['simulated' => true, 'all_ok' => true, 'failing_device_ids' => [], 'would' => 'verify '.(string) $context->param('check')], 'Dry run: verification assumed to pass.');
    }

    /** @param list<string> $targets @return list<string> */
    private function failing(string $check, ActionContext $context, array $targets): array
    {
        $bad = [];
        if ($check === 'protection_state') {
            $states = DeviceProtectionState::query()->whereIn('device_id', $targets)->pluck('effective_state', 'device_id');
            foreach ($targets as $id) {
                if (($states[$id] ?? null) !== (string) $context->param('expect')) {
                    $bad[] = $id;
                }
            }
        } elseif ($check === 'online') {
            $since = now()->subMinutes(max(1, (int) $context->param('within_minutes', 20)));
            $seen = Device::query()->whereIn('id', $targets)->pluck('last_seen_at', 'id');
            foreach ($targets as $id) {
                $at = $seen[$id] ?? null;
                if ($at === null || \Illuminate\Support\Carbon::parse($at)->lt($since)) {
                    $bad[] = $id;
                }
            }
        } else {
            $scans = PatchDeviceScan::query()->whereIn('device_id', $targets)->get()->keyBy('device_id');
            foreach ($targets as $id) {
                if (! isset($scans[$id]) || (int) $scans[$id]->missing_critical > 0) {
                    $bad[] = $id;
                }
            }
        }

        return $bad;
    }
}

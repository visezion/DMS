<?php

namespace App\Services\Automation\Actions;

use App\Models\Device;
use App\Models\PackageVersion;
use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;
use App\Services\Packages\PackagePayloadBuilder;
use App\Services\Packages\PackagePayloadException;
use App\Services\Patch\PatchJobs;

/** package.deploy: queues the install job of an existing, non-deprecated package version on the run's devices (same payloads as the Software pages) and waits for the results. */
final class PackageDeployAction extends BaseAction
{
    public function key(): string { return 'package.deploy'; }
    public function label(): string { return 'Deploy an approved software package version'; }
    public function risk(): string { return 'change'; }
    public function describe(): string { return 'Params: package_version_id, public_base_url (default: the console URL), device_ids.'; }

    public function validate(array $params): array
    {
        return $this->requireKeys($params, ['package_version_id']);
    }

    public function execute(ActionContext $context): ActionResult
    {
        $state = $context->state;
        $jobs = app(PatchJobs::class);
        if (! isset($state['job_ids'])) {
            $version = PackageVersion::query()->find((string) $context->param('package_version_id'));
            if (! $version || $version->is_deprecated) {
                return ActionResult::failed('The package version does not exist or is deprecated, so it is not approved for deployment.', false);
            }
            try {
                $built = app(PackagePayloadBuilder::class)->buildInstall($version, (string) $context->param('public_base_url', (string) config('app.url')), 24, 'group');
            } catch (PackagePayloadException $e) {
                return ActionResult::failed($e->getMessage(), false);
            }
            $ids = [];
            foreach (Device::query()->whereIn('id', $context->targets())->get() as $device) {
                $ids[$device->id] = $jobs->queue($device, $built['job_type'], $built['payload'], $context->humanActorId(), 1440, 100)->id;
            }
            if ($ids === []) {
                return ActionResult::done(['job_ids' => [], 'failed_device_ids' => []], 'No devices to deploy to.');
            }
            $state = ['job_ids' => $ids];
        }

        $failed = [];
        $waiting = 0;
        foreach ($state['job_ids'] as $deviceId => $jobId) {
            $out = $jobs->outcome($jobId);
            if ($out['state'] === 'waiting') {
                $waiting++;
            } elseif ($out['state'] !== 'success') {
                $failed[] = $deviceId;
            }
        }
        if ($waiting > 0) {
            return ActionResult::waiting($state, 60, "{$waiting} device(s) still installing.");
        }
        $total = count($state['job_ids']);
        $output = ['job_ids' => $state['job_ids'], 'failed_device_ids' => $failed];
        if (count($failed) === $total) {
            return ActionResult::failed('The install failed on every device.', false, $output);
        }

        return ActionResult::done($output, count($failed) > 0 ? count($failed).' of '.$total.' device(s) failed.' : 'Installed on all devices.', $total, count($failed));
    }
}

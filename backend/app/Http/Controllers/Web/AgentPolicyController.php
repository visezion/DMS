<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AgentPolicy;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Services\AgentPolicy\AgentPolicyService;
use App\Services\Security\ActionConfirmation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Minimal admin surface for the signed `set_agent_policy` job (forms on the device and group pages).
 * Routes: jobs.write to propose/send; remediation.approve to confirm a definition that is still pending. Enabling or widening run_command asks for the admin's own password.
 */
class AgentPolicyController extends Controller
{
    public function store(Request $request, AgentPolicyService $service): RedirectResponse
    {
        $data = $request->validate([
            'scope_type' => ['required', 'in:group,device'],
            'scope_id' => ['required', 'uuid'],
            'run_command_enabled' => ['nullable', 'boolean'],
            'run_command_allowlist_sha256' => ['nullable', 'string', 'max:40000'],
            'download_origins' => ['nullable', 'string', 'max:8000'],
            'require_package_signature' => ['nullable', 'boolean'],
            'inventory_full_interval_minutes' => ['nullable', 'integer'],
            'inventory_collect_interval_seconds' => ['nullable', 'integer'],
            'confirm_password' => ['nullable', 'string', 'max:255'],
        ]);

        if ($data['scope_type'] === 'device') {
            Device::query()->findOrFail($data['scope_id']);
        } else {
            DeviceGroup::query()->findOrFail($data['scope_id']);
        }

        try {
            $policy = $service->propose($data['scope_type'], $data['scope_id'], [
                'run_command_enabled' => $request->boolean('run_command_enabled'),
                'run_command_allowlist_sha256' => $data['run_command_allowlist_sha256'] ?? '',
                'download_origins' => $data['download_origins'] ?? '',
                'require_package_signature' => $request->boolean('require_package_signature'),
                'inventory_full_interval_minutes' => $data['inventory_full_interval_minutes'] ?? null,
                'inventory_collect_interval_seconds' => $data['inventory_collect_interval_seconds'] ?? null,
            ], $request->user(), $request->input('confirm_password'));
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['agent_policy' => $exception->getMessage()])->withInput();
        }

        if ($policy->status === 'pending') {
            return back()->with('status', 'Policy saved but NOT sent: it is waiting for confirmation with a password.');
        }

        $result = $service->publish($policy, $request->user());

        return back()->with('status', "Agent policy saved and sent as signed set_agent_policy to {$result['jobs']} device(s).");
    }

    public function approve(Request $request, string $policyId, AgentPolicyService $service): RedirectResponse
    {
        $request->validate(ActionConfirmation::rule());
        $policy = AgentPolicy::query()->findOrFail($policyId);
        try {
            $policy = $service->approve($policy, $request->user(), $request->input('note'), $request->input('confirm_password'));
            $result = $service->publish($policy, $request->user());
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['agent_policy' => $exception->getMessage()]);
        }

        return back()->with('status', "Agent policy confirmed and sent to {$result['jobs']} device(s).");
    }

    public function reject(Request $request, string $policyId, AgentPolicyService $service): RedirectResponse
    {
        $policy = AgentPolicy::query()->findOrFail($policyId);
        try {
            $service->reject($policy, $request->user(), $request->input('note'));
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['agent_policy' => $exception->getMessage()]);
        }

        return back()->with('status', 'Agent policy rejected.');
    }

    public function publish(Request $request, string $policyId, AgentPolicyService $service): RedirectResponse
    {
        $policy = AgentPolicy::query()->findOrFail($policyId);
        try {
            $result = $service->publish($policy, $request->user());
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['agent_policy' => $exception->getMessage()]);
        }

        return back()->with('status', "Agent policy re-sent to {$result['jobs']} device(s) (revision {$result['revision']}).");
    }
}

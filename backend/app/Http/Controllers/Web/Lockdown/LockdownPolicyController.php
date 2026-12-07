<?php

namespace App\Http\Controllers\Web\Lockdown;

use App\Models\DeviceGroup;
use App\Models\Device;
use App\Models\Lockdown\LockdownApproval;
use App\Models\Lockdown\LockdownRevision;
use App\Models\Policy;
use App\Services\Lockdown\EnforceReadiness;
use App\Services\Security\ActionConfirmation;
use App\Services\Lockdown\LockdownCatalog;
use App\Services\Lockdown\LockdownConfig;
use App\Services\Lockdown\LockdownException;
use App\Services\Lockdown\LockdownFleetView;
use App\Services\Lockdown\LockdownPolicyService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Lockdown policies: create from a preset, see the revisions, enforce with a password, decide older approvals, go back to audit.
 */
class LockdownPolicyController extends LockdownController
{
    public function index(Request $request, LockdownPolicyService $service, LockdownFleetView $view): View
    {
        $user = $this->actor($request);

        return view('admin.lockdown.policies', [
            'cards' => $view->policyCards(),
            'usbPolicies' => $service->deviceControlPolicies(),
            'presets' => array_values(array_filter(LockdownCatalog::presets(), fn (array $p) => empty($p['requires_approval']))),
            'groups' => DeviceGroup::query()->orderBy('name')->limit(500)->get(['id', 'name']),
            'devices' => Device::query()->orderBy('hostname')->limit(500)->get(['id', 'hostname']),
            'approvals' => $view->pendingApprovals(),
            'can' => [
                'audit' => $user->hasPermission('app_control.audit'),
                'enforce' => $user->hasPermission('app_control.enforce'),
                'killswitch' => $user->hasPermission('app_control.killswitch'),
                'device_control' => $user->hasPermission('device_control.edit'),
            ],
            'userId' => $user->id,
        ]);
    }

    public function show(Request $request, string $policyId, LockdownPolicyService $service, EnforceReadiness $readiness): View
    {
        $user = $this->actor($request);
        $policy = Policy::query()->findOrFail($policyId);
        $current = $service->current($policy);
        abort_if($current === null, 404);
        $config = $current['config'];

        return view('admin.lockdown.policy', [
            'policy' => $policy,
            'config' => $config,
            'mode' => LockdownConfig::mode($config),
            'revision' => LockdownConfig::revision($config),
            'gate' => $readiness->forPolicy($policy->id, array_merge($config, ['mode' => 'audit'])),
            'required_hours' => LockdownConfig::minAuditHours($config),
            'revisions' => LockdownRevision::query()->where('policy_id', $policy->id)->orderByDesc('revision')->orderByDesc('created_at')->limit(30)->get(),
            'approvals' => LockdownApproval::query()->where('policy_id', $policy->id)->orderByDesc('created_at')->limit(20)->get(),
            'can' => [
                'enforce' => $user->hasPermission('app_control.enforce'),
                'killswitch' => $user->hasPermission('app_control.killswitch'),
            ],
            'userId' => $user->id,
        ]);
    }

    public function store(Request $request, LockdownPolicyService $service): RedirectResponse
    {
        $user = $this->actor($request);
        $data = $request->validate([
            'preset' => ['required', 'string', 'max:64'],
            'target' => ['required', 'regex:/^(device|group):[0-9a-fA-F-]{36}$/'],
        ]);
        [$targetType, $targetId] = explode(':', $data['target'], 2);
        $preset = LockdownCatalog::find($data['preset']);
        abort_if($preset === null, 404);
        $this->abortUnlessCan($request, $preset['rule_type'] === 'device_control' ? 'device_control.edit' : 'app_control.audit');

        return $this->attempt($request, function () use ($service, $data, $user, $request, $targetType, $targetId): string {
            $policy = $service->createFromPreset($data['preset'], $targetType, $targetId, $user, $this->actorType($request));

            return 'Policy "'.$policy->name.'" created and sent to the PCs.';
        }, 'Policy created.');
    }

    public function requestEnforce(Request $request, string $policyId, LockdownPolicyService $service): RedirectResponse
    {
        $user = $this->actor($request);
        $policy = Policy::query()->findOrFail($policyId);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
            'confirm' => ['required', 'in:ENFORCE'],
        ] + ActionConfirmation::rule(), ['confirm.in' => 'Type ENFORCE to confirm.', 'confirm.required' => 'Type ENFORCE to confirm.']);

        app(ActionConfirmation::class)->require($user, $data['confirm_password'], 'lockdown.enforce', 'policy', (string) $policy->id);

        return $this->attempt($request, function () use ($service, $policy, $data, $user, $request): string {
            $approval = $service->requestEnforce($policy, $user, $this->actorType($request), $data['reason'] ?? null, true);

            return 'Enforce is on ('.$approval->display_id.'). The policy was published and the PCs start blocking at their next check-in.';
        }, 'Enforce is on.');
    }

    public function backToAudit(Request $request, string $policyId, LockdownPolicyService $service): RedirectResponse
    {
        $user = $this->actor($request);
        $policy = Policy::query()->findOrFail($policyId);

        return $this->attempt($request, function () use ($service, $policy, $user, $request): string {
            $count = $service->revertPolicyToAudit($policy, $user, $this->actorType($request), (string) $request->input('reason', ''));

            return 'Back to audit. The kill switch was sent to '.$count.' PC'.($count === 1 ? '' : 's').'; they stop blocking at their next check-in.';
        }, 'Back to audit.');
    }

    public function approve(Request $request, string $approvalId, LockdownPolicyService $service): RedirectResponse
    {
        return $this->decide($request, $approvalId, $service, true);
    }

    public function reject(Request $request, string $approvalId, LockdownPolicyService $service): RedirectResponse
    {
        return $this->decide($request, $approvalId, $service, false);
    }

    private function decide(Request $request, string $approvalId, LockdownPolicyService $service, bool $approve): RedirectResponse
    {
        $user = $this->actor($request);
        $approval = LockdownApproval::query()->findOrFail($approvalId);
        if ($approve) {
            $request->validate(ActionConfirmation::rule());
            app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'lockdown.approve', 'lockdown_approval', (string) $approval->id);
        }

        return $this->attempt($request, function () use ($service, $approval, $user, $request, $approve): string {
            $done = $service->decide($approval, $user, $this->actorType($request), $approve);

            return $approve ? 'Approved ('.$done->display_id.'). The policy was published and goes to the PCs at their next check-in.' : 'Request '.$done->display_id.' rejected.';
        }, 'Done.');
    }
}

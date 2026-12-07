<?php

namespace App\Http\Controllers\Web\Lockdown;

use App\Models\Policy;
use App\Services\Lockdown\LockdownConfig;
use App\Services\Security\ActionConfirmation;
use App\Services\Lockdown\LockdownFleetView;
use App\Services\Lockdown\LockdownPolicyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\View\View;

/**
 * Fleet page "Application control": per-device mode and audit progress, apps the fleet would have blocked with the
 * "Allow this app" action, the policies that are ready to enforce, and the older approvals still waiting.
 */
class LockdownFleetController extends LockdownController
{
    public function index(Request $request, LockdownFleetView $view): View
    {
        $user = $this->actor($request);

        return view('admin.lockdown.index', [
            'devices' => $view->devices(),
            'apps' => $view->topApps(),
            'cards' => $view->policyCards(),
            'approvals' => $view->pendingApprovals(),
            'can' => $this->can($user),
            'userId' => $user->id,
        ]);
    }

    public function allowApp(Request $request, LockdownPolicyService $service): RedirectResponse
    {
        $user = $this->actor($request);
        $data = $request->validate([
            'policy_id' => ['required', 'uuid'],
            'kind' => ['required', 'in:hash,path'],
            'sha256' => ['nullable', 'string', 'max:64'],
            'path' => ['nullable', 'string', 'max:260'],
            'name' => ['nullable', 'string', 'max:120'],
        ]);
        $policy = Policy::query()->findOrFail($data['policy_id']);

        $current = $service->current($policy);
        abort_if($current === null, 404);
        // Adding an app while the policy enforces is an enforce-level change: it needs the enforce permission and the admin's own password.
        $this->abortUnlessCan($request, LockdownConfig::mode($current['config']) === 'enforce' ? 'app_control.enforce' : 'app_control.audit');

        $enforcing = LockdownConfig::mode($current['config']) === 'enforce';
        if ($enforcing) {
            $request->validate(ActionConfirmation::rule());
            app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'lockdown.allow_app', 'policy', (string) $policy->id);
        }

        return $this->attempt($request, function () use ($service, $policy, $data, $user, $request, $enforcing): string {
            $result = $service->allowApp($policy, [
                'kind' => $data['kind'],
                'sha256' => $data['sha256'] ?? null,
                'path' => $data['path'] ?? null,
                'name' => $data['name'] ?? null,
            ], $user, $this->actorType($request), $enforcing);

            return match ($result['status']) {
                'already_allowed' => 'That app is already allowed.',
                'applied' => $enforcing ? 'App allowed. The updated policy goes to the PCs at their next check-in ('.$result['approval']->display_id.').' : 'App allowed. The updated policy goes to the PCs at their next check-in; nothing is blocked while the policy audits.',
                default => 'App allowed. The updated policy goes to the PCs at their next check-in; nothing is blocked while the policy audits.',
            };
        }, 'App allowed.');
    }

    /**
     * @return array<string,bool>
     */
    private function can($user): array
    {
        return [
            'audit' => $user->hasPermission('app_control.audit'),
            'enforce' => $user->hasPermission('app_control.enforce'),
            'killswitch' => $user->hasPermission('app_control.killswitch'),
            'device_control' => $user->hasPermission('device_control.edit'),
        ];
    }
}

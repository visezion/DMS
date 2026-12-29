<?php

namespace App\Http\Controllers\Web\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Models\ProtectionRecoveryOperation;
use App\Models\User;
use App\Services\Packages\PackagePayloadBuilder;
use App\Services\Security\ActionConfirmation;
use App\Services\Protection\MaintenanceTaskBuilder;
use App\Services\Protection\NativeInstallFacts;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionApprovalGuard;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionSettings;
use App\Services\Protection\Queries\ProtectionCommandQuery;
use App\Services\Protection\Queries\ProtectionPolicyQuery;
use App\Services\Protection\RecoveryCodeService;
use App\Support\Protection\ActionRunner;
use App\Support\Protection\ReviewStore;
use App\Support\Protection\TargetResolver;
use App\Support\Protection\UiOperations;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

/**
 * The one entry point for everything that creates protection commands from the pages.
 *
 *   start    an action button was pressed: resolve the targets; operations that need confirmation get a review token
 *            and the operator is sent to the review page, the others run at once
 *   review   shows the exact number of devices, the impact, the operation's inputs and the reason field
 *   confirm  validates the review form and submits through ProtectionCommandService (idempotent per review)
 *
 * plus cancelling a command and deciding approvals. Several action types share these routes, so the controller checks
 * ProtectionActionCatalog::permission($action) itself.
 */
class ProtectionActionController extends ProtectionWebController
{
    public function start(Request $request, TargetResolver $targets, ActionRunner $runner, ProtectionSettings $settings): RedirectResponse
    {
        $op = UiOperations::find($request->input('op'));
        if ($op === null) {
            return $this->failure($request, ProtectionException::validation(['op' => ['Choose an action first.']]), 'admin.protection.devices');
        }
        $this->abortUnlessAction($request, $op->action);
        if (! $op->supported()) {
            return $this->failure($request, ProtectionException::rule('unsupported_in_build', $op->label.' is not available: '.strtolower((string) $op->unsupported), 422), 'admin.protection.devices');
        }

        $user = $this->actor($request);

        try {
            if ($op->key === 'set_local_password' && $settings->localPasswordRecord() === null) {
                throw ProtectionException::rule('local_password_not_configured', 'No local console password is stored yet. Set it in Protection Settings first.');
            }

            $resolved = $targets->fromRequest($request);

            // One PC and a harmless operation run at once; several PCs always get the review page first (nothing is sent before it).
            if (! $op->review && count($resolved->ids) <= 1) {
                $flash = $runner->run($op, $resolved->ids, UiOperations::params($op, []), null, $user);

                return redirect()->to($this->returnUrl($request))->with('protection_batch', $flash);
            }

            // Initial values for the review form that the page the operator came from may have supplied.
            $values = $request->only(array_diff(UiOperations::inputKeys($op), ['reason', 'expires_in_minutes', 'stagger_seconds', 'public_base_url']));

            $token = ReviewStore::put($request->session(), $user->id, [
                'op' => $op->key,
                'device_ids' => $resolved->ids,
                'description' => $resolved->description,
                'sample' => $resolved->sample,
                'kind' => $resolved->kind,
                'group_id' => $resolved->groupId,
                'return_to' => $this->returnUrl($request),
                'values' => $values,
            ]);
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.devices');
        }

        return redirect()->route('admin.protection.actions.review', ['token' => $token]);
    }

    public function review(Request $request, string $token, ProtectionSettings $settings, MaintenanceTaskBuilder $tasks, ProtectionPolicyQuery $policies): View|RedirectResponse
    {
        $user = $this->actor($request);
        $payload = ReviewStore::get($request->session(), $user->id, $token);
        $op = $payload !== null ? UiOperations::find($payload['op'] ?? null) : null;
        if ($payload === null || $op === null) {
            return redirect()->route('admin.protection.devices')->with('protection_error', [
                'message' => 'This review has expired or was already used. Select the devices and choose the action again.',
                'code' => 'review_expired', 'errors' => [], 'details' => [],
            ]);
        }
        $this->abortUnlessAction($request, $op->action);

        $values = array_replace(UiOperations::defaults($op), (array) ($payload['values'] ?? []), (array) $request->old());
        $base = $tasks->artifactBaseUrl();

        return view('admin.protection.actions.review', [
            'can' => $this->access($request)->flags(),
            'op' => $op,
            'token' => $token,
            'payload' => $payload,
            'v' => $values,
            'count' => count($payload['device_ids']),
            'skipped' => app(ProtectionCommandService::class)->previewSkips($op->action, array_values(array_map('strval', (array) $payload['device_ids'])), $op->provider),
            'expiryDefault' => $settings->defaultCommandExpiryMinutes(),
            'artifactBase' => $base,
            'artifactBaseLocal' => PackagePayloadBuilder::isLocalOnlyHost($base),
            'releases' => $op->key === 'engine_install'
                ? ProtectionEngineRelease::query()->where('status', '!=', ProtectionEngineRelease::STATUS_RETIRED)->orderByDesc('created_at')->limit(50)->get(['id', 'version', 'channel', 'platform', 'status'])
                : collect(),
            'packageOptions' => $op->key === 'maintenance_now' ? $this->packageOptions() : [],
            'nativeInstall' => $op->key === 'native_install' ? $this->nativeInstallReview(array_values(array_map('strval', (array) $payload['device_ids']))) : null,
            'nativeAdvice' => in_array($op->key, ['configure_volume', 'configure_persistent'], true)
                ? \App\Support\Protection\NativeTargetAdvisor::assess(array_values(array_map('strval', (array) $payload['device_ids'])))
                : null,
            'policyVersion' => $op->key === 'configure_policy' ? $this->policyVersionInfo((string) ($values['policy_version_id'] ?? ''), $policies) : null,
        ]);
    }

    public function confirm(Request $request, string $token, ActionRunner $runner, TargetResolver $targets): RedirectResponse
    {
        $user = $this->actor($request);
        $payload = ReviewStore::get($request->session(), $user->id, $token);
        $op = $payload !== null ? UiOperations::find($payload['op'] ?? null) : null;
        if ($payload === null || $op === null) {
            return redirect()->route('admin.protection.devices')->with('protection_error', [
                'message' => 'This review has expired or was already used. Select the devices and choose the action again.',
                'code' => 'review_expired', 'errors' => [], 'details' => [],
            ]);
        }
        $this->abortUnlessAction($request, $op->action);

        $rules = UiOperations::rules($op);
        if ($op->alwaysNeedsApproval()) {
            $rules += ActionConfirmation::rule();
        }
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return redirect()->route('admin.protection.actions.review', ['token' => $token])->withErrors($validator)->withInput($request->except(['_token', 'confirm_password']));
        }
        $input = $validator->validated();

        // Dangerous actions (always-approval) are confirmed with the acting admin's own password and then run at once.
        // A wrong password changes nothing: the review stays open.
        if ($op->alwaysNeedsApproval()) {
            try {
                app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'protection.'.$op->action, 'protection_action', $op->action);
            } catch (ValidationException $e) {
                return redirect()->route('admin.protection.actions.review', ['token' => $token])->withErrors($e->errors())->withInput($request->except(['_token', 'confirm_password']));
            }
        }

        // "Every member of this group" is submitted with the group as the target, so the membership must still be what
        // the operator reviewed.
        $groupId = is_string($payload['group_id'] ?? null) && $op->key !== 'maintenance_cancel' ? $payload['group_id'] : null;
        if ($groupId !== null) {
            try {
                $current = $targets->byFilters(['group_id' => $groupId], 'filter')->ids;
            } catch (ProtectionException) {
                $current = [];
            }
            $reviewed = array_values($payload['device_ids']);
            if (count($current) !== count($reviewed) || array_diff($current, $reviewed) !== []) {
                ReviewStore::forget($request->session(), $token);

                return redirect()->to($this->returnUrl($request, 'admin.protection.groups', (string) ($payload['return_to'] ?? '')))->with('protection_error', [
                    'message' => 'The group changed since you reviewed it (it had '.count($reviewed).' devices, now '.count($current).'). Nothing was sent. Choose the action again to review the current members.',
                    'code' => 'group_changed', 'errors' => [], 'details' => [],
                ]);
            }
        }

        try {
            $flash = $runner->run(
                $op,
                $payload['device_ids'],
                UiOperations::params($op, $input),
                isset($input['reason']) ? (string) $input['reason'] : null,
                $user,
                [
                    'expires_in_minutes' => $input['expires_in_minutes'] ?? null,
                    'stagger_seconds' => $input['stagger_seconds'] ?? null,
                    'public_base_url' => $input['public_base_url'] ?? null,
                    'wave_size' => $input['wave_size'] ?? null,
                    'wave_gap_minutes' => $input['wave_gap_minutes'] ?? null,
                ],
                'ui:'.$token,
                $groupId,
                $op->alwaysNeedsApproval(),
            );
        } catch (ProtectionException $e) {
            return redirect()
                ->route('admin.protection.actions.review', ['token' => $token])
                ->withInput($request->except(['_token']))
                ->with('protection_error', self::errorFlash($e));
        }

        ReviewStore::forget($request->session(), $token);

        return redirect()->to($this->returnUrl($request, 'admin.protection.devices', (string) ($payload['return_to'] ?? '')))->with('protection_batch', $flash);
    }

    /**
     * A batch of commands and what became of each of them (follow-up page after a bulk request).
     */
    public function batch(Request $request, string $batchId, ProtectionCommandQuery $commands): View
    {
        abort_unless(Str::isUuid($batchId), 404);
        $base = ProtectionCommand::query()->where('batch_id', $batchId);
        $first = (clone $base)->orderBy('created_at')->first();
        abort_if($first === null, 404);

        $paginator = $this->linkable($commands->paginate(['batch_id' => $batchId], 50, $this->pageNumber($request)), $request);
        $approval = $first->approval_request_id !== null ? ApprovalRequest::query()->find($first->approval_request_id) : null;

        $access = $this->access($request);

        return view('admin.protection.batch', [
            'can' => $access->flags(),
            'ops' => UiOperations::picker($access),
            'batchId' => $batchId,
            'action' => $first->action,
            'reason' => $first->reason,
            'requestedBy' => $first->requested_by !== null ? User::query()->whereKey($first->requested_by)->value('name') : null,
            'createdAt' => $first->created_at,
            'byStatus' => (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($v) => (int) $v)->all(),
            'total' => (clone $base)->count(),
            'approval' => $approval,
            'commands' => $paginator,
            'actionPermission' => ProtectionActionCatalog::permission($first->action),
        ]);
    }

    public function cancel(Request $request, string $commandId, ProtectionCommandService $service): RedirectResponse
    {
        abort_unless(Str::isUuid($commandId), 404);
        $command = ProtectionCommand::query()->find($commandId);
        abort_if($command === null, 404);
        // Cancelling needs the permission the action itself needs.
        $this->abortUnlessAction($request, $command->action);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        try {
            $service->cancel($command, $this->actor($request)->id, trim((string) ($data['reason'] ?? '')) !== '' ? trim((string) $data['reason']) : 'Canceled by operator.');
        } catch (ProtectionException $e) {
            return $this->failure($request, $e);
        }

        return redirect()->back(302, [], route('admin.protection.devices'))->with('status', 'The command was canceled.');
    }

    public function approve(Request $request, string $approvalId, ProtectionCommandService $commands, RecoveryCodeService $recovery): RedirectResponse
    {
        return $this->decide($request, $approvalId, true, $commands, $recovery);
    }

    public function reject(Request $request, string $approvalId, ProtectionCommandService $commands, RecoveryCodeService $recovery): RedirectResponse
    {
        return $this->decide($request, $approvalId, false, $commands, $recovery);
    }

    // ------------------------------------------------------------------------------------------------

    private function decide(Request $request, string $approvalId, bool $approve, ProtectionCommandService $commands, RecoveryCodeService $recovery): RedirectResponse
    {
        abort_unless(Str::isUuid($approvalId), 404);
        $approval = ApprovalRequest::query()->find($approvalId);
        abort_if($approval === null || ! in_array($approval->request_type, ProtectionApprovalGuard::REQUEST_TYPES, true), 404);

        // The approval says which permission decides it (protection.recovery for uninstalls and emergency codes).
        $this->abortUnlessCan($request, (string) ($approval->required_role ?: ProtectionActionCatalog::PERM_RECOVERY));
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']] + ($approve ? ActionConfirmation::rule() : []));
        $note = isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null;
        $user = $this->actor($request);

        // Approving a request that was left pending needs the deciding admin's own password (the requester may approve).
        if ($approve) {
            app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'protection.approval', 'approval_request', (string) $approval->id);
        }

        try {
            if ($approval->request_type === 'protection_recovery') {
                $operation = ProtectionRecoveryOperation::query()->find($approval->request_ref_id);
                abort_if($operation === null, 404);
                $approve ? $recovery->approve($operation, $user, $note) : $recovery->reject($operation, $user, $note);
                $status = $approve
                    ? 'Recovery request approved. The person who asked can repeat the request with their password to receive the code.'
                    : 'Recovery request rejected.';
            } elseif ($approve) {
                $released = $commands->approve($approval, $user, $note);
                $status = 'Approved: '.count($released).' command(s) released for delivery.';
            } else {
                $status = 'Rejected: '.$commands->reject($approval, $user, $note).' command(s) canceled.';
            }
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.recovery');
        }

        return redirect()->back(302, [], route('admin.protection.recovery'))->with('status', $status);
    }

    /**
     * What the review page of an install shows about the chosen devices: how many passed the pre-flight, which are blocked
     * (and why), and the largest estimate among the ready ones.
     *
     * @param  list<string>  $deviceIds
     * @return array<string,mixed>
     */
    private function nativeInstallReview(array $deviceIds): array
    {
        $devices = Device::query()->whereIn('id', $deviceIds)->get();
        $states = DeviceProtectionState::query()->whereIn('device_id', $deviceIds)->get()->keyBy('device_id');
        $ready = 0;
        $blocked = [];
        $minutes = 0;
        $temp = 0;
        foreach ($devices as $device) {
            $block = NativeInstallFacts::installBlock($device, $states->get($device->id));
            if ($block !== null && $block[0] !== 'native_install_in_progress') {
                $blocked[] = ['hostname' => $device->hostname, 'code' => $block[0], 'reason' => $block[1]];
                continue;
            }
            $ready++;
            $estimate = NativeInstallFacts::preflight($device->id)['estimate'] ?? null;
            $minutes = max($minutes, (int) ($estimate['minutes'] ?? 0));
            $temp = max($temp, (int) ($estimate['temp_mb'] ?? 0));
        }

        return [
            'ready' => $ready,
            'blocked' => array_slice($blocked, 0, 10),
            'blocked_total' => count($blocked),
            'minutes' => $minutes > 0 ? $minutes : null,
            'temp_mb' => $temp > 0 ? $temp : null,
        ];
    }

    /**
     * @return list<array{id:string,label:string}>
     */
    private function packageOptions(): array
    {
        $versions = PackageVersion::query()->orderByDesc('created_at')->limit(300)->get(['id', 'package_id', 'version', 'channel']);
        $names = PackageModel::query()->whereIn('id', $versions->pluck('package_id')->unique()->all())->pluck('name', 'id');

        return $versions->map(fn (PackageVersion $v) => [
            'id' => (string) $v->id,
            'label' => trim(($names[$v->package_id] ?? 'Package').' '.$v->version.($v->channel ? ' ('.$v->channel.')' : '')),
        ])->all();
    }

    /**
     * @return array{label:string,summary:array<string,mixed>}|null
     */
    private function policyVersionInfo(string $versionId, ProtectionPolicyQuery $policies): ?array
    {
        if (! Str::isUuid($versionId)) {
            return null;
        }
        $rule = PolicyRule::query()->where('policy_version_id', $versionId)->where('rule_type', 'workstation_protection')->first();
        $version = PolicyVersion::query()->find($versionId);
        $policy = $version !== null ? \App\Models\Policy::query()->find($version->policy_id) : null;
        if ($rule === null || $version === null || $policy === null) {
            return null;
        }

        return [
            'label' => $policy->name.' - version '.$version->version_number,
            'summary' => $policies->summary(is_array($rule->rule_config) ? $rule->rule_config : []),
        ];
    }
}

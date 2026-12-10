<?php

namespace App\Http\Controllers\Web\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Models\ProtectionRecoveryOperation;
use App\Models\User;
use App\Services\Protection\ProtectionApprovalGuard;
use App\Services\Protection\ProtectionSettings;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionRecoveryQuery;
use App\Services\Protection\RecoveryCodeService;
use App\Services\Security\ActionConfirmation;
use Illuminate\Validation\ValidationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Recovery Management: key coverage, the approvals inbox, the recovery code response and the audit view of issued codes.
 *
 * The 10-digit response exists only in the body of the response to the POST that asked for it: it is not redirected,
 * not flashed into the session, not part of any URL, never logged and never stored (the service audits the request
 * with the last three digits of the challenge only). The response carries `Cache-Control: no-store`.
 */
class ProtectionRecoveryController extends ProtectionWebController
{
    public const PURPOSE_LABELS = [
        'thaw_next_restart' => 'Thaw for the next restart',
        'unlock_console_60m' => 'Unlock the local console for 60 minutes',
        'emergency_recovery' => 'Emergency recovery (needs your password)',
    ];

    public function index(Request $request, ProtectionRecoveryQuery $recovery, ProtectionSettings $settings): View
    {
        $access = $this->access($request);
        $data = [
            'can' => $access->flags(),
            'coverage' => $recovery->keyCoverage(),
            'approvals' => $this->pendingApprovals($access),
            'groups' => $this->groupOptions(),
            'purposes' => self::PURPOSE_LABELS,
        ];

        if ($access->recovery()) {
            $filters = [];
            if (in_array($request->query('purpose'), ProtectionStatus::RECOVERY_PURPOSES, true)) {
                $filters['purpose'] = \App\Support\QueryText::get($request, 'purpose');
            }
            if (in_array($request->query('status'), ['issued', 'pending_approval', 'approved', 'rejected', 'expired'], true)) {
                $filters['status'] = \App\Support\QueryText::get($request, 'status');
            }
            $deviceId = strtolower(trim(\App\Support\QueryText::get($request, 'device_id', '')));
            if (Str::isUuid($deviceId)) {
                $filters['device_id'] = $deviceId;
            }

            $operations = $this->linkable($recovery->operations($filters, 25, $this->pageNumber($request)), $request);
            $userIds = collect($operations->items())->pluck('requested_by')->merge(collect($operations->items())->pluck('approved_by'))->filter()->unique()->values()->all();
            $data += [
                'filters' => $filters,
                'operations' => $operations,
                'users' => $userIds === [] ? collect() : User::query()->whereIn('id', $userIds)->pluck('name', 'id'),
            ];
        }

        return view('admin.protection.recovery', $data);
    }

    /**
     * (device, challenge, purpose, reason) -> response code. Emergency recovery needs the admin's own password and is issued at once.
     */
    public function respond(Request $request, RecoveryCodeService $recovery): View|Response|RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'device_id' => ['nullable', 'uuid'],
            'device' => ['nullable', 'string', 'max:100'],
            'challenge' => ['required', 'string', 'max:32'],
            'purpose' => ['required', Rule::in(ProtectionStatus::RECOVERY_PURPOSES)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm_password' => ['nullable', 'string', 'max:255'],
        ]);
        if ($validator->fails()) {
            return redirect()->back(302, [], route('admin.protection.recovery'))
                ->withErrors($validator)
                ->withInput($request->except(['challenge', 'confirm_password']));
        }
        $data = $validator->validated();
        $confirmed = in_array($data['purpose'], RecoveryCodeService::APPROVAL_PURPOSES, true);

        try {
            $device = $this->resolveDevice($data['device_id'] ?? null, $data['device'] ?? null);
            if ($confirmed) {
                app(ActionConfirmation::class)->require($this->actor($request), $request->input('confirm_password'), 'protection.recovery.'.$data['purpose'], 'device', $device->id);
            }
            $result = $recovery->respond($device, (string) $data['challenge'], (string) $data['purpose'], (string) $data['reason'], $this->actor($request), $confirmed);
        } catch (ValidationException $e) {
            return redirect()->back(302, [], route('admin.protection.recovery'))
                ->withErrors($e->errors())
                ->withInput($request->except(['challenge', 'confirm_password']));
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.recovery');
        }

        $response = response()->view('admin.protection.recovery-response', [
            'can' => $this->access($request)->flags(),
            'status' => $result['status'],
            'code' => $result['status'] === 'issued' ? $result['code'] : null,
            'purpose' => (string) $data['purpose'],
            'purposeLabel' => self::PURPOSE_LABELS[$data['purpose']] ?? $data['purpose'],
            'device' => $device,
            'operation' => $result['operation'],
        ]);

        // A code must not survive in a browser or proxy cache.
        return $response->header('Cache-Control', 'no-store, private, max-age=0')->header('Pragma', 'no-cache');
    }

    /**
     * Forgets the stored recovery key so that the next key the engine delivers is stored (RECOVERY_GUIDE R9).
     */
    public function forgetKey(Request $request, string $deviceId, RecoveryCodeService $recovery): RedirectResponse
    {
        $validator = Validator::make($request->all(), ['reason' => ['required', 'string', 'min:5', 'max:500']]);
        if ($validator->fails()) {
            return redirect()->route('admin.protection.devices.show', $deviceId)->withErrors($validator, 'forgetKey');
        }

        try {
            $device = Device::query()->find($deviceId) ?? throw ProtectionException::notFound('Device not found.');
            $result = $recovery->forgetKey($device, (string) $validator->validated()['reason'], $this->actor($request));
        } catch (ProtectionException $e) {
            return $this->failure($request, $e, 'admin.protection.devices.show', ['deviceId' => $deviceId]);
        }

        return redirect()->route('admin.protection.devices.show', $device->id)->with('status', sprintf(
            'Recovery key %s forgotten. The next key the device delivers is stored; it last offered %s.',
            $result['forgotten_key_id'],
            $result['refused_key_id']
        ));
    }

    // ------------------------------------------------------------------------------------------------

    private function resolveDevice(?string $deviceId, ?string $text): Device
    {
        $key = trim((string) ($deviceId ?: $text));
        if ($key === '') {
            throw ProtectionException::validation(['device' => ['Choose the device the challenge came from.']]);
        }

        if (Str::isUuid($key)) {
            return Device::query()->find(strtolower($key)) ?? throw ProtectionException::validation(['device' => ['No device with that id was found.']]);
        }

        $matches = Device::query()->whereRaw('LOWER(hostname) = ?', [mb_strtolower($key)])->limit(2)->get();
        if ($matches->count() > 1) {
            throw ProtectionException::validation(['device' => ['More than one device is called "'.$key.'". Open the device in Protected Devices and ask from there.']]);
        }

        return $matches->first() ?? throw ProtectionException::validation(['device' => ['No device named "'.$key.'" was found.']]);
    }

    /**
     * Approvals waiting for a decision: engine uninstalls and other protection batches, and emergency recovery codes.
     * Everyone with `protection.view` sees them; only holders of the approval's permission get the buttons.
     *
     * @return list<array<string,mixed>>
     */
    private function pendingApprovals(\App\Support\Protection\ProtectionAccess $access): array
    {
        $approvals = ApprovalRequest::query()
            ->whereIn('request_type', ProtectionApprovalGuard::REQUEST_TYPES)
            ->where('status', 'pending')
            ->orderBy('created_at')
            ->limit(50)
            ->get();
        if ($approvals->isEmpty()) {
            return [];
        }

        $batchRefs = $approvals->where('request_type', 'protection_batch')->pluck('request_ref_id')->all();
        $batchStats = $batchRefs === [] ? collect() : ProtectionCommand::query()
            ->whereIn('batch_id', $batchRefs)
            ->selectRaw('batch_id, action, count(*) as total')
            ->groupBy('batch_id', 'action')
            ->get()
            ->groupBy('batch_id');
        $operations = ProtectionRecoveryOperation::query()
            ->whereIn('id', $approvals->where('request_type', 'protection_recovery')->pluck('request_ref_id')->all())
            ->get()
            ->keyBy('id');
        $names = User::query()->whereIn('id', $approvals->pluck('requested_by')->filter()->unique()->all())->pluck('name', 'id');

        return $approvals->map(function (ApprovalRequest $approval) use ($access, $batchStats, $operations, $names): array {
            $isBatch = $approval->request_type === 'protection_batch';
            $operation = $isBatch ? null : $operations->get($approval->request_ref_id);
            $stats = $isBatch ? ($batchStats->get($approval->request_ref_id) ?? collect()) : collect();

            return [
                'id' => $approval->id,
                'kind' => $isBatch ? 'batch' : 'recovery',
                'action' => $isBatch ? (string) ($stats->first()->action ?? '') : 'emergency_recovery',
                'devices' => $isBatch ? (int) $stats->sum('total') : null,
                'batch_id' => $isBatch ? (string) $approval->request_ref_id : null,
                'hostname' => $operation?->device_hostname,
                'challenge_last3' => $operation?->challenge_last3,
                'reason' => $approval->reason,
                'risk' => $approval->risk_level,
                'required_permission' => (string) $approval->required_role,
                'requested_by' => $approval->requested_by !== null ? ($names[$approval->requested_by] ?? 'User '.$approval->requested_by) : 'System',
                'created_at' => $approval->created_at,
                'expires_at' => $approval->expires_at,
                'can_decide' => $access->can((string) $approval->required_role),
            ];
        })->all();
    }
}

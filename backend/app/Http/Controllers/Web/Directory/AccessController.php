<?php

namespace App\Http\Controllers\Web\Directory;

use App\Models\Device;
use App\Models\Identity\DirectoryUser;
use App\Models\Identity\TempAdminGrant;
use App\Models\User;
use App\Services\Identity\TempAdminService;
use App\Services\Security\ActionConfirmation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AccessController extends DirectoryController
{
    public function __construct(private readonly TempAdminService $access)
    {
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $grants = TempAdminGrant::query()->latest('created_at')->limit(100)->get();

        return view('admin.directory.access', [
            'grants' => $grants,
            'devices' => Device::query()->whereIn('id', $grants->pluck('device_id'))->get(['id', 'hostname'])->keyBy('id'),
            'users' => User::query()->whereIn('id', $grants->pluck('requested_by')->merge($grants->pluck('decided_by'))->filter())->get(['id', 'name', 'email'])->keyBy('id'),
            'allDevices' => Device::query()->orderBy('hostname')->limit(1000)->get(['id', 'hostname']),
            'people' => DirectoryUser::query()->where('state', 'active')->orderBy('username')->limit(1000)->get(['id', 'username', 'display_name']),
            'canRequest' => $user->hasPermission('directory.access.manage'),
            'canApprove' => $user->hasPermission('directory.access.approve'),
            'me' => $user->id,
        ]);
    }

    public function request(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'uuid'], 'account' => ['nullable', 'string', 'max:130'], 'directory_user_id' => ['nullable', 'uuid'],
            'minutes' => ['required', 'integer', 'min:1', 'max:1440'], 'reason' => ['required', 'string', 'max:1000'], 'ticket' => ['nullable', 'string', 'max:120'],
        ] + ActionConfirmation::rule(), [], [
            'device_id' => trans('validation.labels.field_computer'), 'account' => trans('validation.labels.field_account'), 'directory_user_id' => trans('validation.labels.field_person'),
            'minutes' => trans('validation.labels.field_minutes'), 'reason' => trans('validation.labels.field_reason'), 'ticket' => trans('validation.labels.field_ticket'),
        ]);
        $device = Device::query()->findOrFail($data['device_id']);
        app(ActionConfirmation::class)->require($request->user(), $data['confirm_password'], 'access.grant', 'device', (string) $device->id);

        $now = $request->user()->hasPermission('directory.access.approve');
        $args = [$device, (string) ($data['account'] ?? ''), (int) $data['minutes'], $data['reason'], $data['ticket'] ?? null, $request->user(), $data['directory_user_id'] ?? null];

        return $this->attempt(fn () => $now ? $this->access->grantNow(...$args) : $this->access->request(...$args),
            $now ? 'Done. The computer applies the rights the next time it checks in.' : 'Request sent. Someone with approval rights confirms it with their password.');
    }

    public function decide(Request $request, string $id): RedirectResponse
    {
        $grant = TempAdminGrant::query()->findOrFail($id);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']] + ActionConfirmation::rule());
        app(ActionConfirmation::class)->require($request->user(), $data['confirm_password'], 'access.decision', 'temp_admin_grant', (string) $grant->id);

        return $this->attempt(fn () => $this->access->decide($grant, $request->user(), $data['decision'] === 'approve', $data['note'] ?? null), $data['decision'] === 'approve' ? 'Approved. The computer applies it the next time it checks in.' : 'Rejected.');
    }

    public function revoke(Request $request, string $id): RedirectResponse
    {
        $grant = TempAdminGrant::query()->findOrFail($id);

        return $this->attempt(fn () => $this->access->revoke($grant, $request->user()), 'Revoke requested. The computer removes the rights the next time it checks in (a computer that is on and connected does so within a minute or two).');
    }
}

<?php

namespace App\Http\Controllers\Web\Directory;

use App\Models\ConnectorInstance;
use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryOu;
use App\Models\Identity\DirectoryUser;
use App\Models\Identity\LapsAccount;
use App\Models\Identity\TempAdminGrant;
use Illuminate\Contracts\View\View;

class OverviewController extends DirectoryController
{
    public function index(): View
    {
        return view('admin.directory.index', [
            'counts' => [
                'users' => DirectoryUser::query()->where('state', 'active')->count(),
                'users_inactive' => DirectoryUser::query()->whereIn('state', ['suspended', 'disabled'])->count(),
                'groups' => DirectoryGroup::query()->count(),
                'computers' => DirectoryComputer::query()->where('state', '!=', 'deleted')->count(),
                'computers_linked' => DirectoryComputer::query()->whereNotNull('device_id')->count(),
                'ous' => DirectoryOu::query()->count(),
                'laps' => LapsAccount::query()->count(),
                'grants_active' => TempAdminGrant::query()->where('status', 'active')->count(),
                'grants_pending' => TempAdminGrant::query()->where('status', 'requested')->count(),
            ],
            'sources' => ConnectorInstance::query()->withoutGlobalScopes()->whereIn('connector', ['ldap', 'oidc'])->orderBy('name')->get(['id', 'name', 'connector', 'state', 'last_error']),
        ]);
    }
}

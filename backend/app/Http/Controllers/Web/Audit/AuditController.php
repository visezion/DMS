<?php

namespace App\Http\Controllers\Web\Audit;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Permission;
use Illuminate\View\View;

class AuditController extends Controller
{
    public function audit(): View
    {
        return view('admin.audit', [
            'logs' => AuditLog::query()->latest('id')->paginate(40),
            'users' => \App\Models\User::query()->orderBy('name')->get(['id', 'name']),
            'permissions' => Permission::query()->orderBy('slug')->get(['id', 'slug']),
        ]);
    }
}

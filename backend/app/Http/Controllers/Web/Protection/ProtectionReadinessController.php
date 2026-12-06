<?php

namespace App\Http\Controllers\Web\Protection;

use App\Http\Controllers\Controller;
use App\Services\Protection\NativeReadiness;
use Illuminate\View\View;

/** What still keeps DMS Native Protection experimental, from this installation's own records. */
class ProtectionReadinessController extends Controller
{
    public function index(NativeReadiness $readiness): View
    {
        $criteria = $readiness->criteria();

        return view('admin.protection.readiness', ['criteria' => $criteria, 'met' => count(array_filter($criteria, fn ($c) => $c['ok']))]);
    }
}

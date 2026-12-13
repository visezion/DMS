<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Services\Printing\PrintingOverview;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The PCs behind one number of "PCs by printer sync status" on the Printing overview. Read only. */
final class PrintingPcsController extends Controller
{
    public const LIMIT = 200;

    public function index(Request $request, PrintingOverview $overview): View
    {
        $data = $request->validate(['status' => ['nullable', 'string', 'in:'.implode(',', PrintingOverview::STATUSES)]]);
        $status = (string) ($data['status'] ?? 'failed');
        $result = $overview->devicesWithStatus($status, self::LIMIT);

        return view('admin.printing.pcs', [
            'status' => $status,
            'rows' => $result['rows'],
            'total' => $result['total'],
            'limit' => self::LIMIT,
            'counts' => $result['by_status'],
        ]);
    }
}

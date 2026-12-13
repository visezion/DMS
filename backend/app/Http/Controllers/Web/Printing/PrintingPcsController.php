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

    /** The order in which the page looks for a status with PCs when none is asked for. */
    public const OPEN_ORDER = ['failed', 'partial', 'refused', 'idle', 'queued', 'applied'];

    public function index(Request $request, PrintingOverview $overview): View
    {
        $data = $request->validate(['status' => ['nullable', 'string', 'in:'.implode(',', PrintingOverview::STATUSES)]]);
        $requested = isset($data['status']) ? (string) $data['status'] : null;
        $status = $requested ?? 'failed';
        $result = $overview->devicesWithStatus($status, self::LIMIT);
        // Without a requested status the page opens on the first status that has PCs (problems first), never on an empty tab.
        if ($requested === null && (int) ($result['by_status'][$status] ?? 0) === 0) {
            foreach (self::OPEN_ORDER as $candidate) {
                if ((int) ($result['by_status'][$candidate] ?? 0) > 0) {
                    $status = $candidate;
                    $result = $overview->devicesWithStatus($status, self::LIMIT);
                    break;
                }
            }
        }

        return view('admin.printing.pcs', [
            'status' => $status,
            'rows' => $result['rows'],
            'total' => $result['total'],
            'limit' => self::LIMIT,
            'counts' => $result['by_status'],
        ]);
    }
}

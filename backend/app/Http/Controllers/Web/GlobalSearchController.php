<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Helpdesk\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The record part of the quick search (Ctrl+K): PCs by host name or serial number and helpdesk tickets by number or subject.
 * Both models are tenant scoped, a source is only searched when the person may open its pages (devices.read, helpdesk.view), and each
 * source returns at most five rows. The answer holds only what the result line shows (name, a short hint, the link).
 */
class GlobalSearchController extends Controller
{
    private const LIMIT = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $user = $request->user();
        $results = [];
        if (mb_strlen($q) < 2 || mb_strlen($q) > 80 || $user === null) {
            return response()->json(['results' => []]);
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        if ($user->hasPermission('devices.read')) {
            Device::query()
                ->where(fn ($w) => $w->where('hostname', 'like', $like)->orWhere('serial_number', 'like', $like))
                ->orderBy('hostname')->limit(self::LIMIT)->get(['id', 'hostname', 'serial_number', 'os_name'])
                ->each(function (Device $d) use (&$results): void {
                    $results[] = [
                        'type' => 'device', 'label' => (string) $d->hostname, 'hint' => trim((string) ($d->serial_number ?: $d->os_name)),
                        'url' => route('admin.devices.show', ['deviceId' => $d->id]),
                    ];
                });
        }

        if ($user->hasPermission('helpdesk.view')) {
            // A ticket number is searched as the reference people see ("TKT-00012"): a start of it ("TKT", "TKT-0001") or just
            // the digits ("12") finds it; the answer stays limited and tenant scoped.
            $ranges = [];
            $anyNumber = false;
            if (preg_match('/^(T(?:K(?:T-?)?)?)?(\d*)$/', strtoupper($q), $ref) === 1 && ($ref[1] !== '' || $ref[2] !== '')) {
                $prefix = $ref[1];
                $digits = $ref[2];
                if ($digits === '') {
                    $anyNumber = true;
                } elseif (strlen($digits) <= 9 && ($prefix === '' || str_starts_with($prefix, 'TKT'))) {
                    $len = strlen($digits);
                    if ($len <= 5) {
                        // The five digit form with leading zeros: "0001" is the start of 00010 to 00019.
                        $span = 10 ** (5 - $len);
                        $ranges[] = [(int) $digits * $span, (int) $digits * $span + $span - 1];
                    }
                    if ($digits[0] !== '0') {
                        for ($k = 0; $k <= 4 && $len + $k <= 9; $k++) {
                            $ranges[] = [(int) $digits * 10 ** $k, ((int) $digits + 1) * 10 ** $k - 1];
                        }
                    }
                    if ($digits[0] === '0' && $len > 5) {
                        $ranges = [];
                    }
                }
            }
            Ticket::query()
                ->where(function ($w) use ($like, $ranges, $anyNumber): void {
                    $w->where('subject', 'like', $like);
                    if ($anyNumber) {
                        $w->orWhere('number', '>', 0);
                    }
                    foreach ($ranges as [$lo, $hi]) {
                        $w->orWhereBetween('number', [$lo, $hi]);
                    }
                })
                ->orderByDesc('created_at')->limit(self::LIMIT)->get()
                ->each(function (Ticket $t) use (&$results): void {
                    $results[] = [
                        'type' => 'ticket', 'label' => $t->reference().' '.$t->subject, 'hint' => Ticket::statusLabel($t->status),
                        'url' => route('admin.helpdesk.show', ['ticketId' => $t->id]),
                    ];
                });
        }

        return response()->json(['results' => $results]);
    }
}

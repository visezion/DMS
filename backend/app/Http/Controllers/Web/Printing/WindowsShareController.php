<?php

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Models\ConnectorInstance;
use App\Models\Printing\Printer;
use App\Services\Printing\PrinterService;
use App\Services\Printing\Server\PrintServerException;
use App\Services\Printing\Server\SmbShareLister;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Shared printers of a Windows or Samba print server, read from the DMS server (smbclient, read only) and added as printers
 * (kind smb) by ticking them. Nothing is changed on the print server.
 */
class WindowsShareController extends Controller
{
    public function __construct(private readonly SmbShareLister $lister, private readonly PrinterService $printers)
    {
    }

    public function index(string $serverId): View|RedirectResponse
    {
        $server = $this->server($serverId);
        try {
            $list = $this->lister->list($server);
        } catch (PrintServerException $e) {
            return redirect()->route('admin.printing.servers')->with('printing_error', $e->getMessage());
        }

        return view('admin.printing.windows-shares', [
            'server' => $server,
            'shares' => $list['shares'],
            'dropped' => $list['dropped'],
            'unusable' => $list['unusable'] ?? [],
            'have' => Printer::query()->where('connector_instance_id', $server->id)->pluck('queue_name')->filter()->map(fn ($q) => strtolower((string) $q))->all(),
        ]);
    }

    /** Adds the ticked shares as printers. The list is read from the server again: only real printer shares become printers. */
    public function add(string $serverId, Request $request): RedirectResponse
    {
        $server = $this->server($serverId);
        $data = $request->validate(['shares' => ['required', 'array', 'min:1', 'max:200'], 'shares.*' => ['string', 'max:80']], [], ['shares' => 'shared printers']);
        try {
            $onServer = collect($this->lister->list($server)['shares'])->keyBy(fn ($s) => $s['name'])->all();
        } catch (PrintServerException $e) {
            return redirect()->route('admin.printing.servers')->with('printing_error', $e->getMessage());
        }
        $existing = Printer::query()->where('connector_instance_id', $server->id)->pluck('queue_name')->filter()->map(fn ($q) => strtolower((string) $q))->all();
        $added = 0;
        foreach (array_values(array_unique(array_map('strval', $data['shares']))) as $share) {
            if (! isset($onServer[$share]) || in_array(strtolower($share), $existing, true)) {
                continue;
            }
            try {
                $this->printers->create([
                    'name' => $this->freeName($share), 'kind' => 'smb',
                    'connector_instance_id' => (string) $server->id, 'queue_name' => $share, 'enabled' => true,
                ], $request->user()?->id);
                $added++;
            } catch (ValidationException) {
                // A name the printer rules refuse is skipped; the rest are still added.
            }
        }
        if ($added === 0) {
            return redirect()->route('admin.printing.windows-shares', ['serverId' => $server->id])->with('printing_error', 'No printer was added. The shares are already printers, or are not on the print server.');
        }

        return redirect()->route('admin.printing.printers.index')->with('status', $added.($added === 1 ? ' printer added. Choose who gets it.' : ' printers added. Choose who gets them.'));
    }

    private function freeName(string $share): string
    {
        $base = Str::limit($share, 60, '');
        $name = $base;
        for ($n = 2; Printer::query()->where('name', $name)->exists() && $n < 100; $n++) {
            $name = $base.' '.$n;
        }

        return $name;
    }

    private function server(string $id): ConnectorInstance
    {
        return ConnectorInstance::query()->where('connector', 'smb_print_server')->findOrFail($id);
    }
}

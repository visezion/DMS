<?php

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Models\ConnectorInstance;
use App\Models\Printing\Printer;
use App\Services\Printing\PrinterService;
use App\Services\Printing\Server\PrintQueueService;
use App\Services\Printing\Server\PrintServerException;
use App\Services\Printing\Server\PrintServerValidation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Queues on a print server (over SSH): import (read only), add queues as printers, create and remove a queue. Creating and
 * removing change the server, so they need the admin password again and are recorded in print_server_changes.
 */
class PrintQueueController extends Controller
{
    public function __construct(private readonly PrintQueueService $queues, private readonly PrinterService $printers)
    {
    }

    public function import(string $serverId, Request $request): RedirectResponse
    {
        $server = $this->server($serverId);
        try {
            $list = $this->queues->import($server, $request->user()?->id);
        } catch (PrintServerException $e) {
            return back()->with('printing_error', $e->getMessage());
        }

        return back()->with('queues_import', ['server' => (string) $server->id, 'queues' => $list])
            ->with('status', count($list) === 0 ? 'The print server has no queue yet.' : count($list).' queue(s) found on the print server. Nothing was changed.');
    }

    /** Adds queues of the server as printers (one click per queue, or all). The list is read from the server again: only real queues become printers. */
    public function addPrinters(string $serverId, Request $request): RedirectResponse
    {
        $server = $this->server($serverId);
        $data = $request->validate(['queues' => ['nullable', 'array', 'max:200'], 'queues.*' => ['string', 'max:80'], 'all' => ['nullable', 'boolean']]);
        try {
            $onServer = $this->queues->import($server, $request->user()?->id);
        } catch (PrintServerException $e) {
            return back()->with('printing_error', $e->getMessage());
        }
        $wanted = $request->boolean('all') ? array_keys($onServer) : array_values(array_unique(array_map('strval', $data['queues'] ?? [])));
        $existing = Printer::query()->where('connector_instance_id', $server->id)->pluck('queue_name')->all();
        $added = 0;
        $skipped = 0;
        foreach ($wanted as $queue) {
            if (! array_key_exists($queue, $onServer) || ! PrintServerValidation::queue($queue) || in_array($queue, $existing, true)) {
                $skipped++;

                continue;
            }
            try {
                $this->printers->create([
                    'name' => $queue, 'kind' => $server->connector === 'cups' ? 'ipp' : 'smb',
                    'connector_instance_id' => (string) $server->id, 'queue_name' => $queue, 'enabled' => true,
                ], $request->user()?->id);
                $added++;
            } catch (ValidationException) {
                $skipped++;
            }
        }
        if ($added === 0) {
            return back()->with('printing_error', 'No printer was added. The queues are already printers, or are not on the server.');
        }

        return back()->with('status', $added.' printer(s) added from the print server'.($skipped > 0 ? ' ('.$skipped.' skipped).' : '.').' Choose who gets them in the printer list.');
    }

    public function create(string $serverId, Request $request): RedirectResponse
    {
        $server = $this->server($serverId);
        $data = $request->validate([
            'queue' => ['required', 'string', 'max:80'],
            'device_uri' => ['required', 'string', 'max:300'],
            'description' => ['nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:120'],
            'admin_password' => ['required', 'string', 'max:255'],
        ]);
        if (! $this->passwordOk($request, (string) $data['admin_password'])) {
            return back()->withErrors(['queue_create' => 'Admin password is incorrect.'])->withInput($request->except('admin_password'));
        }
        try {
            $this->queues->createQueue($server, (string) $data['queue'], (string) $data['device_uri'], (string) ($data['description'] ?? ''), (string) ($data['location'] ?? ''), $request->user()?->id);
        } catch (PrintServerException $e) {
            return back()->withErrors(['queue_create' => $e->getMessage()])->withInput($request->except('admin_password'));
        }

        return back()->with('status', 'Queue '.$data['queue'].' created on the print server. Use "Add as printer" to send it to PCs.');
    }

    public function remove(string $serverId, Request $request): RedirectResponse
    {
        $server = $this->server($serverId);
        $data = $request->validate(['queue' => ['required', 'string', 'max:80'], 'admin_password' => ['required', 'string', 'max:255']]);
        if (! $this->passwordOk($request, (string) $data['admin_password'])) {
            return back()->withErrors(['queue_remove' => 'Admin password is incorrect.']);
        }
        if (Printer::query()->where('connector_instance_id', $server->id)->where('queue_name', $data['queue'])->exists()) {
            return back()->withErrors(['queue_remove' => 'A DMS printer still uses this queue. Delete that printer first.']);
        }
        try {
            $this->queues->removeQueue($server, (string) $data['queue'], $request->user()?->id);
        } catch (PrintServerException $e) {
            return back()->withErrors(['queue_remove' => $e->getMessage()]);
        }

        return back()->with('status', 'Queue '.$data['queue'].' removed from the print server.');
    }

    private function server(string $id): ConnectorInstance
    {
        return ConnectorInstance::query()->whereIn('connector', ['cups', 'smb_print_server'])->findOrFail($id);
    }

    private function passwordOk(Request $request, string $password): bool
    {
        $user = $request->user();

        return $user !== null && Hash::check($password, (string) $user->password);
    }
}

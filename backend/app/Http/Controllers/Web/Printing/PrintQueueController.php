<?php

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Models\ConnectorInstance;
use App\Models\Printing\Printer;
use App\Services\Printing\PrinterService;
use App\Services\Printing\Server\PrintQueueService;
use App\Services\Printing\Server\PrintServerException;
use App\Services\Printing\Server\PrintServerValidation;
use Illuminate\Http\JsonResponse;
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
        PrinterService::rememberQueueNames((string) $server->id, array_map('strval', array_keys($list)));

        return back()->with('queues_import', ['server' => (string) $server->id, 'queues' => $list])
            ->with('status', count($list) === 0 ? 'The print server has no queue yet.' : count($list).' queue(s) found on the print server. Nothing was changed.');
    }

    /** Adds queues of the server as printers (one click per queue, or all). The list is read from the server again: only real queues become printers. */
    public function addPrinters(string $serverId, Request $request): RedirectResponse
    {
        $server = $this->server($serverId);
        $data = $request->validate(['queues' => ['nullable', 'array', 'max:200'], 'queues.*' => ['string', 'max:80'], 'all' => ['nullable', 'boolean'], 'group_id' => ['nullable', 'uuid'], 'admin_password' => ['nullable', 'string', 'max:255']]);
        $groupId = (string) ($data['group_id'] ?? '');
        if ($groupId !== '') {
            // Giving printers to a group is printing.deploy, as on the printer page and the bulk give.
            $user = $request->user();
            abort_unless($user instanceof \App\Models\User && $user->hasPermission('printing.deploy'), 403);
            // Refuse a foreign group or a big group without the password before anything is created.
            $this->printers->assignMany([], $groupId, $request->user()?->id);
            $this->printers->confirmReach($groupId, (string) ($data['admin_password'] ?? ''), $request->user(), 'admin_password');
        }
        try {
            $onServer = $this->queues->import($server, $request->user()?->id);
        } catch (PrintServerException $e) {
            return back()->with('printing_error', $e->getMessage());
        }
        $wanted = $request->boolean('all') ? array_keys($onServer) : array_values(array_unique(array_map('strval', $data['queues'] ?? [])));
        $existing = Printer::query()->where('connector_instance_id', $server->id)->pluck('queue_name')->all();
        PrinterService::rememberQueueNames((string) $server->id, array_map('strval', array_keys($onServer)));
        $added = 0;
        $skipped = 0;
        $created = [];
        foreach ($wanted as $queue) {
            if (! array_key_exists($queue, $onServer) || ! PrintServerValidation::queue($queue) || in_array($queue, $existing, true)) {
                $skipped++;

                continue;
            }
            try {
                $created[] = $this->printers->create([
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

        $left = $skipped > 0 ? ' ('.$skipped.' skipped)' : '';
        if ($groupId !== '') {
            try {
                $result = $this->printers->assignMany($created, $groupId, $request->user()?->id);
                $text = $added.' printer(s) added and given to "'.$result['group'].'"'.$left.'. PCs that are on get them at their next check-in.';
            } catch (\Throwable $e) {
                // The printers exist: say so, and that the group still has to be given (nothing is half hidden).
                report($e);

                return redirect()->route('admin.printing.printers.index')
                    ->with('printing_error', $added.' printer(s) added, but they could not be given to the group. Tick them and use the Give to group button.')
                    ->with('printers_new', array_map(fn ($p) => (string) $p->id, $created));
            }
        } else {
            $text = $added.' printer(s) added from the print server'.$left.'. Choose who gets them: tick them and use the Give to group button.';
        }

        return redirect()->route('admin.printing.printers.index')->with('status', $text)->with('printers_new', array_map(fn ($p) => (string) $p->id, $created));
    }

    /** "Load queue names" on the printer form: reads the queues of one print server (read only) and remembers the names for 15 minutes. */
    public function names(Request $request): JsonResponse
    {
        $data = $request->validate(['server_id' => ['required', 'uuid']]);
        $server = $this->server((string) $data['server_id']);
        if (PrinterService::queueReason($server) !== 'ok') {
            return response()->json(['error' => 'DMS cannot list the queues of this print server. Turn on SSH in the server settings first.'], 422);
        }
        try {
            $list = $this->queues->import($server, $request->user()?->id);
        } catch (PrintServerException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        $names = array_map('strval', array_keys($list));
        PrinterService::rememberQueueNames((string) $server->id, $names);

        return response()->json(['queues' => array_slice($names, 0, 500)]);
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

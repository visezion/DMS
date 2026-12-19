<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\PrintProfile;
use App\Models\Printing\PrintProfileAssignment;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Services\Integrations\ConnectorManager;

/**
 * The "Set up printing" checklist of the Printing overview: one live step per thing an admin has to do, each with a
 * link that fixes it. Read only; nothing here changes state. Same shape as the Imaging setup checklist.
 */
final class PrintingSetupChecklist
{
    public function __construct(
        private readonly PrintingSettings $settings,
        private readonly ConnectorManager $connectors,
        private readonly PaperCutStatus $papercut,
    ) {
    }

    /**
     * @return array{steps:list<array<string,mixed>>,summary:array{done:int,total:int,next:?array<string,mixed>}}
     */
    public function build(): array
    {
        $servers = ConnectorInstance::query()->whereIn('connector', ['cups', 'smb_print_server'])->get();
        $noServer = $this->settings->noPrintServer();
        $printerCount = Printer::query()->count();
        $steps = [];

        $steps[] = $this->step('enabled', 'Printing is turned on', $this->settings->enabled(),
            $this->settings->enabled() ? 'DMS sends printers to PCs.' : 'Printing is off, so no printer is sent to any PC.',
            route('admin.printing.settings', ['enable' => 1]), 'Turn it on');

        $hasServer = $servers->isNotEmpty();
        $steps[] = $this->step('server', 'A print server is added', $hasServer || $noServer,
            $hasServer ? $servers->count().($servers->count() === 1 ? ' print server added.' : ' print servers added.') : ($noServer ? 'You said you only use direct network printers.' : 'Add the CUPS or Samba server that shares your printers, or say you only use direct network printers.'),
            route('admin.printing.servers'), 'Add a print server');

        $reach = $this->reachability($servers);
        $steps[] = $this->step('reachable', 'The print server is reachable', $reach['done'], $reach['detail'], $reach['url'], 'Check the print server');

        $steps[] = $this->step('printers', 'Printers are added', $printerCount > 0,
            $printerCount > 0 ? $printerCount.' printer(s) added.' : 'Add a printer, or import the queues of your print server in one click.',
            route('admin.printing.printers.create'), 'Add a printer');

        // Printers reach groups directly or through a print profile; both count.
        $groupAssignments = PrinterAssignment::query()->where('target_type', 'group')->count()
            + PrintProfileAssignment::query()->where('target_type', 'group')->count();
        $deviceAssignments = PrinterAssignment::query()->where('target_type', 'device')->count()
            + PrintProfileAssignment::query()->where('target_type', 'device')->count();
        $steps[] = $this->step('assigned', 'Printers are assigned to a group', $groupAssignments > 0,
            $groupAssignments > 0 ? $groupAssignments.' group assignment(s).' : ($deviceAssignments > 0 ? 'Only single PCs get printers now. A group keeps new PCs in step automatically.' : 'Make a print profile (printers with their settings) and give it to a group, or give one printer to a group.'),
            $this->assignUrl($printerCount), 'Choose who gets a printer');

        $pcs = $this->pcs();
        $steps[] = $this->step('pcs', 'PCs are ready', $pcs['ready'] > 0 && $pcs['refused'] === 0, $pcs['detail'], $pcs['url'], $pcs['action']);

        if ($this->settings->printerAuthority() === 'papercut_print_deploy') {
            // PaperCut Print Deploy puts the printers on PCs, so DMS needs no print server, printers or assignments of its own:
            // those steps do not apply and are not counted.
            foreach ($steps as $i => $s) {
                if (in_array($s['key'], ['server', 'reachable', 'printers', 'assigned'], true)) {
                    $steps[$i]['optional'] = true;
                    $steps[$i]['done'] = true;
                    $steps[$i]['detail'] = 'PaperCut Print Deploy manages the printers, so DMS does not add or remove printers on PCs. This step does not apply.';
                }
            }
        }

        $steps[] = $this->papercutStep();

        $required = array_values(array_filter($steps, fn (array $s) => ! $s['optional']));
        $done = count(array_filter($required, fn (array $s) => $s['done']));
        $next = collect($required)->first(fn (array $s) => ! $s['done']);

        return ['steps' => $steps, 'summary' => ['done' => $done, 'total' => count($required), 'next' => $next]];
    }

    /** Where "Choose who gets a printer" goes: the profiles list (profiles are the recommended way), the printers list when printers are given one by one. */
    private function assignUrl(int $printerCount): string
    {
        if ($printerCount === 0) {
            return route('admin.printing.printers.create');
        }
        if (! PrintProfile::query()->exists() && PrinterAssignment::query()->exists()) {
            return route('admin.printing.printers.index');
        }

        return route('admin.printing.profiles.index');
    }
    /**
     * @param  \Illuminate\Support\Collection<int,ConnectorInstance>  $servers
     * @return array{done:bool,detail:string,url:string}
     */
    private function reachability($servers): array
    {
        $list = route('admin.printing.servers');
        if ($servers->isEmpty()) {
            return ['done' => $this->settings->noPrintServer(), 'detail' => $this->settings->noPrintServer() ? 'No print server to reach.' : 'Add a print server first.', 'url' => $list];
        }
        $enabled = $servers->where('enabled', true);
        if ($enabled->isEmpty()) {
            return ['done' => false, 'detail' => 'Every print server is turned off. Turn one on.', 'url' => $list];
        }
        $bad = $enabled->filter(fn (ConnectorInstance $i) => $i->state !== ConnectorInstance::STATE_ENABLED);
        if ($bad->isNotEmpty()) {
            $first = $bad->first();
            $why = $first->last_error !== null && $first->last_error !== '' ? ': '.mb_substr(\App\Support\IntegrationErrorText::explain($this->connectors->scrub($first, (string) $first->last_error))['plain'], 0, 160) : '.';

            return ['done' => false, 'detail' => 'A print server does not answer'.($why === '.' ? '.' : $why), 'url' => $list.'#server-'.$first->id];
        }

        return ['done' => true, 'detail' => $enabled->count().($enabled->count() === 1 ? ' print server answers.' : ' print servers answer.'), 'url' => $list];
    }

    /** @return array{ready:int,refused:int,detail:string,url:string,action:string} */
    private function pcs(): array
    {
        $scan = app(PrintPcReadiness::class)->scan();
        $windows = $scan['windows'];
        $ready = $scan['ready'];
        $tooOld = $this->settings->enabled() ? app(PrintSyncService::class)->onlyMeant($scan['too_old']) : [];
        // Same count as the overview: PCs whose agent is too old (worked out now) plus PCs refused for another stored reason.
        $other = PrintDeviceSync::query()->where('status', 'refused')->whereNotNull('refusal')
            ->where('refusal', 'not like', '%Printing needs agent%')->where('refusal', 'not like', '%does not run Windows%')
            ->pluck('device_id')->map(fn ($id) => (string) $id)->all();
        $refused = count($tooOld) + count(array_diff($other, array_keys($tooOld)));
        $detail = $windows === 0
            ? 'No Windows PC is enrolled yet.'
            : $ready.' of '.$windows.' Windows PC(s) can get printers (the rest need a newer agent)'.($refused > 0 ? '; '.$refused.' PC(s) were refused (see the list below for why).' : '.');

        // The button goes where the actual problem is fixed.
        if ($windows === 0) {
            [$url, $action] = [route('admin.enroll-devices'), 'Enrol a PC'];
        } elseif ($refused > 0) {
            [$url, $action] = [route('admin.printing.index').'#refusals', 'See the PCs'];
        } elseif ($ready < $windows) {
            [$url, $action] = [route('admin.agent'), 'Update the agent'];
        } else {
            [$url, $action] = [route('admin.printing.index').'#refusals', 'See the PCs'];
        }

        return ['ready' => $ready, 'refused' => $refused, 'detail' => $detail, 'url' => $url, 'action' => $action];
    }

    /** @return array<string,mixed> */
    private function papercutStep(): array
    {
        $instance = ConnectorInstance::query()->where('connector', 'papercut')->first();
        if ($instance === null) {
            return $this->step('papercut', 'PaperCut (connector, client package, username check)', false, 'Only if you use PaperCut: connect it so DMS can show its status. The PaperCut client itself is set up on the PaperCut client page.',
                route('admin.integrations.create', ['connector' => 'papercut']), 'Connect PaperCut', true);
        }
        // The same checks as the PaperCut card and the PaperCut client page; the next one that is not ok is the link.
        $health = app(PaperCutHealth::class)->build();
        $problems = array_values(array_map(fn (array $c) => (string) $c['label'], array_filter($health['checks'], fn (array $c) => $c['ok'] === false)));
        $next = $health['next'];

        $step = $this->step('papercut', 'PaperCut (connector, client package, username check)', $health['ok'],
            $health['ok'] ? 'PaperCut works end to end.' : 'To finish:',
            (string) ($next['fix_url'] ?? route('admin.integrations.edit', ['id' => $instance->id])),
            'Finish PaperCut', true);
        $step['items'] = $problems;

        return $step;
    }

    /** @return array<string,mixed> */
    private function step(string $key, string $title, bool $done, string $detail, string $url, string $action, bool $optional = false): array
    {
        $todo = [
            'enabled' => 'turn printing on',
            'server' => 'add a print server',
            'reachable' => 'make sure the print server answers',
            'printers' => 'add printers',
            'assigned' => 'assign printers to a group',
            'pcs' => 'get the PCs ready',
            'papercut' => 'connect PaperCut',
        ][$key] ?? $title;

        return ['key' => $key, 'title' => $title, 'todo' => $todo, 'done' => $done, 'detail' => $detail, 'url' => $url, 'action' => $action, 'optional' => $optional];
    }
}

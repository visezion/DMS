<?php

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Integrations\ConnectorRegistry;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\PackageVersion;
use App\Models\Printing\Printer;
use App\Models\Printing\PrintServerChange;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Integrations\ConnectorManager;
use App\Services\Printing\PaperCutStatus;
use App\Services\Printing\PrintingOverview;
use App\Services\Printing\PrintingSetupChecklist;
use App\Services\Printing\PrintingSettings;
use App\Services\Printing\PrintSyncService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The Printing pages: overview, print servers, settings and "sync now" for one PC. */
class PrintingController extends Controller
{
    public function index(PrintingOverview $overview, PrintingSetupChecklist $checklist, PaperCutStatus $papercut, Request $request): View
    {
        $instance = ConnectorInstance::query()->where('connector', 'papercut')->first();
        $list = $checklist->build();

        return view('admin.printing.index', [
            'summary' => $overview->summary(),
            'setup' => $list['steps'],
            'setupSummary' => $list['summary'],
            'noServer' => app(PrintingSettings::class)->noPrintServer(),
            'papercutInstance' => $instance,
            'papercutStatus' => $instance !== null ? $papercut->get($instance->tenant_id) : null,
            'papercutPackage' => app(PrintingSettings::class)->papercutPackageVersionId(),
            'can' => $this->can($request),
        ]);
    }

    public function servers(ConnectorManager $connectors, Request $request): View
    {
        $counts = Printer::query()->whereNotNull('connector_instance_id')->selectRaw('connector_instance_id, count(*) as c')->groupBy('connector_instance_id')->pluck('c', 'connector_instance_id');
        $servers = ConnectorInstance::query()->whereIn('connector', ['cups', 'smb_print_server'])->orderBy('name')->get()->map(function (ConnectorInstance $i) use ($connectors, $counts) {
            $view = $connectors->viewModel($i);
            $config = $view['config']; // never the secrets: only whether one is stored is known

            return [
                'instance' => $i,
                'host' => (string) ($config['host'] ?? ''),
                // "SSH on" only once the host key is pinned: before that DMS cannot talk to the server at all.
                'ssh' => (bool) ($config['ssh_enabled'] ?? false) && trim((string) ($config['ssh_host_key_sha256'] ?? '')) !== '',
                'ssh_waiting' => (bool) ($config['ssh_enabled'] ?? false) && trim((string) ($config['ssh_host_key_sha256'] ?? '')) === '',
                'has_key' => (bool) ($view['secrets_set']['ssh_private_key'] ?? false),
                // Why queues can or cannot be imported: ok, ssh_off, host_key or windows (the table shows the reason and the fix).
                'reason' => \App\Services\Printing\PrinterService::queueReason($i),
                'printers' => (int) ($counts[$i->id] ?? 0),
                'answers' => $i->state === ConnectorInstance::STATE_ENABLED,
                'error' => $i->enabled && $i->state !== ConnectorInstance::STATE_ENABLED && (string) $i->last_error !== ''
                    ? mb_substr($connectors->scrub($i, (string) $i->last_error), 0, 160) : '',
            ];
        });

        $ids = $servers->pluck('instance.id')->all();
        $existing = Printer::query()->whereIn('connector_instance_id', $ids)->get(['connector_instance_id', 'queue_name'])->groupBy('connector_instance_id')->map(fn ($g) => $g->pluck('queue_name')->filter()->values()->all())->all();

        return view('admin.printing.servers', [
            'servers' => $servers,
            'noServer' => app(PrintingSettings::class)->noPrintServer(),
            'queueNames' => $existing,
            'changes' => PrintServerChange::query()->whereIn('connector_instance_id', $ids)->orderByDesc('created_at')->limit(15)->get(),
            'can' => $this->can($request),
        ]);
    }

    public function settings(PrintingSettings $settings, Request $request): View
    {
        $versions = PackageVersion::query()->orderByDesc('created_at')->limit(300)->get(['id', 'package_id', 'version']);
        $names = \App\Models\PackageModel::query()->whereIn('id', $versions->pluck('package_id')->unique()->all())->pluck('name', 'id');
        $papercut = ConnectorInstance::query()->where('connector', 'papercut')->first();

        return view('admin.printing.settings', [
            'enabled' => $settings->enabled() || $request->boolean('enable'),
            'enablePending' => ! $settings->enabled() && $request->boolean('enable'),
            'authority' => $settings->printerAuthority(),
            'packageVersionId' => $settings->papercutPackageVersionId(),
            'versions' => $versions->map(fn ($v) => ['id' => (string) $v->id, 'label' => ($names[$v->package_id] ?? 'Package').' '.$v->version, 'papercut' => stripos((string) ($names[$v->package_id] ?? ''), 'papercut') !== false])->all(),
            'papercut' => $papercut,
            'papercutAvailable' => app(ConnectorRegistry::class)->has('papercut'),
            'can' => $this->can($request),
        ]);
    }

    public function updateSettings(Request $request, PrintingSettings $settings, PrintSyncService $sync): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'printer_authority' => ['required', Rule::in(\App\Services\Printing\PrintingRules::AUTHORITIES)],
            'papercut_package_version_id' => ['nullable', 'uuid'],
        ]);
        $versionId = $data['papercut_package_version_id'] ?? null;
        if ($versionId !== null && $versionId !== '' && ! PackageVersion::query()->whereKey($versionId)->exists()) {
            return back()->withErrors(['papercut_package_version_id' => 'That package version was not found.'])->withInput();
        }
        $by = $request->user()?->id;
        $before = ['enabled' => $settings->enabled(), 'printer_authority' => $settings->printerAuthority(), 'papercut_package_version_id' => $settings->papercutPackageVersionId()];
        $settings->setEnabled($request->boolean('enabled'), $by);
        $settings->setPrinterAuthority($data['printer_authority'], $by);
        $settings->setPapercutPackageVersionId($versionId ?: null, $by);
        $after = ['enabled' => $settings->enabled(), 'printer_authority' => $settings->printerAuthority(), 'papercut_package_version_id' => $settings->papercutPackageVersionId()];
        app(AuditLogger::class)->log('printing.settings.updated', 'printing_settings', 'tenant', $before, $after, $by);
        if ($before !== $after) {
            // Every PC that has printing state gets a fresh look: the desired state depends on these settings.
            $sync->markDirty(\App\Models\Printing\PrintDeviceSync::query()->pluck('device_id')->all());
        }

        return back()->with('status', 'Printing settings saved.');
    }

    /** Sync now for one PC: marks it and queues its print_sync (one job, no fan-out). */
    public function syncDevice(string $deviceId, Request $request, PrintSyncService $sync): RedirectResponse
    {
        $device = Device::query()->findOrFail($deviceId);
        $refusal = $sync->refusal($device);
        if ($refusal !== null) {
            return back()->with('printing_error', app(PrintingOverview::class)->reason($refusal));
        }
        $queued = $sync->syncNow([(string) $device->id]);
        app(AuditLogger::class)->log('printing.sync.requested', 'device', (string) $device->id, null, ['queued' => $queued], $request->user()?->id);

        return back()->with('status', $queued > 0 ? 'Printer sync started on this PC.' : 'Nothing to change on this PC right now.');
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        $u = $request->user();

        return [
            'manage' => $u instanceof User && $u->hasPermission('printing.manage'),
            'deploy' => $u instanceof User && $u->hasPermission('printing.deploy'),
            'integrations' => $u instanceof User && $u->hasPermission('settings.manage'),
        ];
    }
}

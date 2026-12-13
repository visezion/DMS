<?php

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Models\ConnectorInstance;
use App\Models\DeviceGroup;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Packages\PackagePayloadException;
use App\Services\Printing\PaperCutClientBundle;
use App\Services\Printing\PaperCutClientDeployment;
use App\Services\Printing\PrintingFieldLabels;
use App\Services\Printing\PrintingRules;
use App\Services\Printing\PrintingSettings;
use App\Services\Printing\PrintSyncService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Printing, PaperCut client: three steps on one page. 1. Upload a ZIP of the organization's own PaperCut client folder ("win");
 * DMS checks it and makes the package. 2. The PaperCut server the client talks to (read from the ZIP, can be changed). 3. Install it
 * on groups. DMS ships no PaperCut files.
 */
class PrintingPapercutClientController extends Controller
{
    public function show(Request $request, PrintingSettings $settings, PaperCutClientDeployment $deployment): View
    {
        $versionId = $settings->papercutPackageVersionId();
        $version = $versionId !== null ? PackageVersion::query()->find($versionId) : null;
        $package = $version !== null ? PackageModel::query()->find($version->package_id) : null;
        $assigned = $version !== null ? array_fill_keys($deployment->groupIdsFor([$version->id]), true) : [];
        $groups = DeviceGroup::query()->orderBy('name')->get(['id', 'name']);
        $members = DB::table('device_group_memberships')->whereIn('device_group_id', $groups->pluck('id')->all())
            ->selectRaw('device_group_id, count(*) as c')->groupBy('device_group_id')->pluck('c', 'device_group_id');
        $connector = ConnectorInstance::query()->where('connector', 'papercut')->first();
        $server = $settings->papercutClientServer();

        return view('admin.printing.papercut-client', [
            'version' => $version,
            'package' => $package,
            'madeHere' => PaperCutClientBundle::isClientVersion($version),
            'product' => PaperCutClientBundle::isClientVersion($version) ? (string) $version->install_args['papercut_client']['product'] : null,
            'server' => $server,
            'serverFromConnector' => $server === null && $connector !== null ? (string) (($connector->config ?? [])['server_host'] ?? '') : '',
            'groups' => $groups->map(fn (DeviceGroup $g) => ['id' => (string) $g->id, 'name' => (string) $g->name, 'members' => (int) ($members[$g->id] ?? 0), 'assigned' => isset($assigned[$g->id])])->all(),
            'status' => $version !== null ? $deployment->status($version) : [],
            'printingOn' => $settings->enabled(),
            'can' => $this->can($request),
        ]);
    }

    public function upload(Request $request, PaperCutClientBundle $bundle, PrintingSettings $settings, PrintSyncService $sync, AuditLogger $audit): RedirectResponse
    {
        $request->validate([
            'client_zip' => ['required', 'file', 'max:'.(int) config('dms.max_package_artifact_kb', 1048576)],
        ], [
            'client_zip.required' => 'Choose the ZIP of the PaperCut client folder.',
            'client_zip.uploaded' => 'The upload did not arrive. The ZIP may be larger than the upload limit of the web server.',
        ], PrintingFieldLabels::translate(['client_zip' => 'PaperCut client ZIP']));
        $path = (string) $request->file('client_zip')->getRealPath();
        try {
            $info = $bundle->inspect($path);
            $version = $bundle->store($path, $info);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['client_zip' => $e->getMessage()]);
        }

        $by = $request->user()?->id;
        $before = $settings->papercutPackageVersionId();
        $settings->setPapercutPackageVersionId($version->id, $by);
        $serverNote = '';
        if ($settings->papercutClientServer() === null && ($info['config']['server-name'] !== '' || $info['config']['server-ip'] !== '') && $info['config']['server-port'] !== '') {
            $settings->setPapercutClientServer($info['config'], $by);
            $serverNote = ' The PaperCut server was read from its config.properties.';
        }
        $audit->log('printing.papercut_client.uploaded', 'package_version', $version->id, ['papercut_package_version_id' => $before], [
            'papercut_package_version_id' => $version->id, 'product' => $info['product'], 'version' => $info['version'], 'build' => $info['build'],
        ], $by);
        $sync->markDirty(\App\Models\Printing\PrintDeviceSync::query()->pluck('device_id')->all());

        return redirect()->route('admin.printing.papercut-client')
            ->with('status', 'PaperCut "'.$info['product'].' Client '.$info['version'].'" is ready to install.'.$serverNote);
    }

    public function saveServer(Request $request, PrintingSettings $settings, PrintSyncService $sync, AuditLogger $audit): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'server_name' => ['nullable', 'string', 'max:253'],
            'server_ip' => ['nullable', 'string', 'max:253'],
            'server_port' => ['required', 'integer', 'min:1', 'max:65535'],
        ], [], PrintingFieldLabels::translate(['server_name' => 'PaperCut server name', 'server_ip' => 'IP address', 'server_port' => 'PaperCut port']));
        // Every field is checked together, so a wrong port and a wrong IP address are both shown at once.
        $validator->after(function ($v) use ($request): void {
            $name = trim((string) $request->input('server_name', ''));
            $ip = trim((string) $request->input('server_ip', ''));
            if ($name === '' && $ip === '') {
                $v->errors()->add('server_name', 'Enter the name or the IP address of the PaperCut server.');

                return;
            }
            if ($name !== '' && ! $v->errors()->has('server_name') && ! PrintingRules::host($name)) {
                $v->errors()->add('server_name', 'The name or IP address is not valid. Use letters, digits, dots and dashes only.');
            }
            if ($ip !== '' && ! $v->errors()->has('server_ip') && (! PrintingRules::host($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)) {
                $v->errors()->add('server_ip', 'The IP address is not valid. Use four numbers from 0 to 255 separated by dots.');
            }
        });
        $data = $validator->validate();
        $server = ['server-name' => trim((string) ($data['server_name'] ?? '')), 'server-ip' => trim((string) ($data['server_ip'] ?? '')), 'server-port' => (string) (int) $data['server_port']];
        if (! PrintingRules::paperCutConfig($server)) {
            return back()->withErrors(['server_name' => 'The name or IP address is not valid. Use letters, digits, dots and dashes only.'])->withInput();
        }
        $by = $request->user()?->id;
        $before = $settings->papercutClientServer();
        $settings->setPapercutClientServer($server, $by);
        $audit->log('printing.papercut_client.server', 'printing_settings', 'tenant', $before, $server, $by);
        if ($before !== $server) {
            $sync->markDirty(\App\Models\Printing\PrintDeviceSync::query()->pluck('device_id')->all());
        }

        return back()->with('status', 'PaperCut server saved.');
    }

    public function deploy(Request $request, PrintingSettings $settings, PaperCutClientDeployment $deployment): RedirectResponse
    {
        $data = $request->validate([
            'group_ids' => ['required', 'array', 'min:1', 'max:200'],
            'group_ids.*' => ['uuid'],
        ], ['group_ids.required' => 'Tick at least one group.']);
        $versionId = $settings->papercutPackageVersionId();
        $version = $versionId !== null ? PackageVersion::query()->find($versionId) : null;
        if ($version === null) {
            return back()->withErrors(['group_ids' => 'Upload the PaperCut client first.']);
        }
        $groupIds = DeviceGroup::query()->whereIn('id', $data['group_ids'])->pluck('id')->map(fn ($id) => (string) $id)->all();
        if ($groupIds === []) {
            return back()->withErrors(['group_ids' => 'Those groups were not found.']);
        }
        $base = rtrim($request->getSchemeAndHttpHost().$request->getBaseUrl(), '/');
        try {
            $stats = $deployment->deploy($version, $groupIds, $base, $request->user()?->id);
        } catch (PackagePayloadException $e) {
            return back()->withErrors(['group_ids' => $e->getMessage()]);
        }

        $message = 'The PaperCut client goes to '.$stats['groups'].' group(s), '.$stats['runs'].' PC(s) now. PCs that join these groups later get it too.';
        if ($stats['skipped'] > 0) {
            $message .= ' '.$stats['skipped'].' group(s) already had it.';
        }

        return back()->with('status', $message);
    }

    /** @return array{manage:bool,deploy:bool,upload:bool,install:bool} */
    private function can(Request $request): array
    {
        $u = $request->user();
        $packages = $u instanceof User && $u->hasPermission('packages.write');

        return [
            'manage' => $u instanceof User && $u->hasPermission('printing.manage'),
            'deploy' => $u instanceof User && $u->hasPermission('printing.deploy'),
            'upload' => $packages && $u->hasPermission('printing.manage'),
            'install' => $packages && $u->hasPermission('printing.deploy'),
        ];
    }
}

<?php

namespace App\Http\Controllers\Web\Network;

use App\Http\Controllers\Controller;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\Network\NetworkAddress;
use App\Models\Network\NetworkOui;
use App\Models\Network\NetworkSnmpCredential;
use App\Models\Network\NetworkSubnet;
use App\Models\Network\NetworkSwitch;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Integrations\ConnectorManager;
use App\Services\Network\Ipv4Cidr;
use App\Services\Network\NetBoxSync;
use App\Services\Network\NetworkActions;
use App\Services\Network\NetworkInventory;
use App\Services\Network\NetworkJobs;
use App\Services\Network\NetworkRules;
use App\Services\Network\OuiRegistry;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** The Network pages: overview, subnets, unknown devices, switches and ports, address search and settings. Plain language, one action per button. */
class NetworkController extends Controller
{
    public function index(NetworkInventory $inventory, OuiRegistry $oui, Request $request): View
    {
        return view('admin.network.index', [
            'stats' => $inventory->subnetStats(),
            'unknownCount' => $inventory->unknownCount(),
            'conflicts' => $inventory->conflictsQuery()->limit(10)->get(),
            'switches' => NetworkSwitch::query()->orderBy('name')->get(),
            'addressCount' => NetworkAddress::query()->count(),
            'ouiCount' => $oui->count(),
            'can' => $this->can($request),
        ]);
    }

    public function subnets(NetworkInventory $inventory, Request $request): View
    {
        // Sweeps still waiting for or running on their computer (results arrive only when the sweep is done).
        $running = \App\Models\DmsJob::query()->where('job_type', 'network_discover')->whereIn('status', ['queued', 'running'])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->latest()->limit(20)->get()
            ->filter(fn ($job) => (bool) data_get($job->payload, 'sweep.enabled'));
        $hosts = \App\Models\Device::query()->whereIn('id', $running->pluck('target_id')->all())->pluck('hostname', 'id');

        return view('admin.network.subnets', [
            'stats' => $inventory->subnetStats(),
            'sensors' => $this->onlineDevices(),
            'can' => $this->can($request),
            'runningSweeps' => $running->map(fn ($job) => ['cidr' => (string) data_get($job->payload, 'sweep.cidr'), 'host' => $hosts[$job->target_id] ?? null, 'since' => $job->created_at])->values(),
        ]);
    }

    public function unknown(NetworkInventory $inventory, Request $request): View
    {
        return view('admin.network.unknown', [
            'unknown' => $inventory->unknownQuery()->paginate(50),
            'ignored' => NetworkAddress::query()->where('status', NetworkRules::STATUS_IGNORED)->orderByDesc('last_seen_at')->limit(50)->get(),
            'assetsAvailable' => NetworkActions::assetsAvailable(),
            'can' => $this->can($request),
            'canEnroll' => (bool) $request->user()?->hasPermission('devices.write'),
        ]);
    }

    public function switches(Request $request): View
    {
        return view('admin.network.switches', [
            'switches' => NetworkSwitch::query()->orderBy('name')->get(),
            // One grouped query for the modern rack view: ports up and total per switch.
            'portStats' => \App\Models\Network\NetworkPort::query()->selectRaw("switch_id, count(*) as total, sum(case when oper_status = 'up' then 1 else 0 end) as up")->groupBy('switch_id')->get()->keyBy('switch_id'),
            'credentials' => NetworkSnmpCredential::query()->orderBy('name')->get(['id', 'name', 'version']),
            'probes' => $this->onlineDevices(),
            'can' => $this->can($request),
        ]);
    }

    public function showSwitch(string $switchId, NetworkInventory $inventory, Request $request): View
    {
        $switch = NetworkSwitch::query()->findOrFail($switchId);

        return view('admin.network.switch', [
            'switch' => $switch,
            'topology' => $inventory->topology($switch),
            'credentials' => NetworkSnmpCredential::query()->orderBy('name')->get(['id', 'name', 'version']),
            'probes' => $this->onlineDevices(),
            'can' => $this->can($request),
        ]);
    }

    public function search(Request $request, NetworkInventory $inventory): View
    {
        $term = trim((string) $request->query('q', ''));

        $results = $inventory->search($term);
        // Enrolled computers by name; the ones that already show up through an address are not listed twice.
        $devices = $inventory->searchDevices($term)->reject(fn ($d) => $results->contains('device_id', $d->id))->values();

        return view('admin.network.search', ['term' => $term, 'results' => $results, 'devices' => $devices, 'can' => $this->can($request)]);
    }

    public function settings(Request $request, OuiRegistry $oui, ConnectorManager $connectors): View
    {
        $monitoring = [];
        $statusId = (string) $request->query('status', '');
        $instances = ConnectorInstance::query()->whereIn('connector', ['netbox', 'librenms', 'zabbix'])->orderBy('name')->get();
        $shown = $instances->firstWhere('id', $statusId);
        if ($shown instanceof ConnectorInstance && in_array($shown->connector, ['librenms', 'zabbix'], true) && $shown->enabled) {
            try {
                $monitoring = app(\App\Integrations\ConnectorRegistry::class)->make($shown->connector)->devices($connectors->context($shown));
            } catch (Throwable $e) {
                $monitoring = [];
                session()->flash('network_error', $connectors->scrub($shown, $e->getMessage()));
            }
        }

        return view('admin.network.settings', [
            'ouiCount' => $oui->count(),
            'credentials' => NetworkSnmpCredential::query()->orderBy('name')->get(['id', 'name', 'version', 'created_at']),
            'integrations' => $instances,
            'monitoring' => $monitoring,
            'shown' => $shown,
            'can' => $this->can($request),
        ]);
    }

    // ---- subnets ----

    public function storeSubnet(Request $request): RedirectResponse
    {
        return $this->attempt(function () use ($request): string {
            // The network is checked together with the other fields, so a bad network and a bad VLAN are both reported at once.
            $data = $request->validate([
                'cidr' => ['required', 'string', 'max:18', function (string $attribute, mixed $value, \Closure $fail): void {
                    try {
                        Ipv4Cidr::parse((string) $value);
                    } catch (InvalidArgumentException $e) {
                        $fail($e->getMessage());
                    }
                }],
                'name' => ['nullable', 'string', 'max:190'], 'vlan_id' => ['nullable', 'integer', 'min:1', 'max:4094'], 'gateway' => ['nullable', 'ip'], 'site' => ['nullable', 'string', 'max:120'],
            ], [], $this->subnetLabels());
            $cidr = Ipv4Cidr::parse($data['cidr']);
            if (NetworkSubnet::query()->where('cidr', (string) $cidr)->exists()) {
                throw new RuntimeException('This subnet is already in the list.');
            }
            $subnet = NetworkSubnet::query()->create([
                'cidr' => (string) $cidr, 'network_int' => $cidr->network, 'prefix' => $cidr->prefix, 'name' => $data['name'] ?? null, 'vlan_id' => $data['vlan_id'] ?? null,
                'gateway' => $data['gateway'] ?? null, 'site' => $data['site'] ?? null, 'origin' => 'manual',
            ]);
            $this->audit('network.subnet.created', $subnet, null, ['cidr' => $subnet->cidr], $request);

            return 'Subnet '.$subnet->cidr.' added.';
        });
    }

    public function updateSubnet(Request $request, string $subnetId): RedirectResponse
    {
        return $this->attempt(function () use ($request, $subnetId): string {
            $subnet = NetworkSubnet::query()->findOrFail($subnetId);
            $data = $request->validate([
                'name' => ['nullable', 'string', 'max:190'], 'vlan_id' => ['nullable', 'integer', 'min:1', 'max:4094'], 'gateway' => ['nullable', 'ip'], 'site' => ['nullable', 'string', 'max:120'],
                'description' => ['nullable', 'string', 'max:2000'], 'sweep_enabled' => ['nullable', 'boolean'], 'sweep_agent_device_id' => ['nullable', 'uuid'],
                'sweep_interval_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            ], [], $this->subnetLabels());
            $before = ['sweep_enabled' => (bool) $subnet->sweep_enabled];
            $changes = array_intersect_key($data, array_flip(['name', 'vlan_id', 'gateway', 'site', 'description']));

            // Turning a sweep on or changing who runs it is a probe decision: it needs network.probe as well.
            $touchesSweep = $request->has('sweep_enabled') || $request->filled('sweep_agent_device_id') || $request->filled('sweep_interval_hours');
            if ($touchesSweep) {
                $user = $request->user();
                if (! ($user instanceof User && $user->hasPermission(NetworkRules::PERM_PROBE))) {
                    throw new RuntimeException('Turning on a sweep needs the network probe permission.');
                }
                $enabled = $request->boolean('sweep_enabled');
                if ($enabled && $subnet->prefix < 24) {
                    throw new RuntimeException('A sweep is never larger than a /24. Add the /24 you want swept as its own subnet.');
                }
                if ($enabled && ! NetworkRules::isPrivateIpv4(NetworkRules::intToIp((int) $subnet->network_int))) {
                    throw new RuntimeException('Only private address ranges can be swept.');
                }
                $changes['sweep_enabled'] = $enabled;
                $changes['sweep_agent_device_id'] = $data['sweep_agent_device_id'] ?? $subnet->sweep_agent_device_id;
                $changes['sweep_interval_hours'] = $data['sweep_interval_hours'] ?? $subnet->sweep_interval_hours;
            }
            $subnet->forceFill($changes)->save();
            $this->audit('network.subnet.updated', $subnet, $before, ['sweep_enabled' => (bool) $subnet->sweep_enabled] + $changes, $request);

            return 'Saved.';
        });
    }

    public function deleteSubnet(Request $request, string $subnetId): RedirectResponse
    {
        return $this->attempt(function () use ($request, $subnetId): string {
            $subnet = NetworkSubnet::query()->findOrFail($subnetId);
            NetworkAddress::query()->where('subnet_id', $subnet->id)->update(['subnet_id' => null]);
            $this->audit('network.subnet.deleted', $subnet, ['cidr' => $subnet->cidr], null, $request);
            $subnet->delete();

            return 'Subnet removed from the list. The addresses that were seen stay.';
        });
    }

    public function discoverSubnet(Request $request, string $subnetId, NetworkJobs $jobs): RedirectResponse
    {
        return $this->attempt(function () use ($request, $subnetId, $jobs): string {
            $subnet = NetworkSubnet::query()->findOrFail($subnetId);
            $sensor = $request->filled('device_id') ? Device::query()->findOrFail((string) $request->input('device_id')) : ($subnet->sweep_agent_device_id ? Device::query()->find($subnet->sweep_agent_device_id) : null);
            if ($sensor === null) {
                throw new RuntimeException('Choose a computer on this subnet to do the scan.');
            }
            $job = $jobs->queueDiscover($sensor, $subnet->sweep_enabled ? $subnet : null, $request->user()?->id);
            $this->audit('network.discover.queued', $subnet, null, ['device_id' => $sensor->id, 'sweep' => (bool) $subnet->sweep_enabled, 'job_id' => $job->id], $request);

            return $subnet->sweep_enabled ? 'Sweep queued: '.$subnet->cidr.', '.$sensor->hostname : 'Discovery queued (it reads its own network information, nothing is sent): '.$sensor->hostname;
        });
    }

    public function discoverDevice(Request $request, string $deviceId, NetworkJobs $jobs): RedirectResponse
    {
        return $this->attempt(function () use ($request, $deviceId, $jobs): string {
            $device = Device::query()->findOrFail($deviceId);
            $jobs->queueDiscover($device, null, $request->user()?->id);

            return 'Discovery queued: '.$device->hostname;
        });
    }

    // ---- unknown devices ----

    public function ignore(Request $request, string $addressId, NetworkActions $actions): RedirectResponse
    {
        return $this->attempt(function () use ($request, $addressId, $actions): string {
            $actions->ignore(NetworkAddress::query()->findOrFail($addressId), $request->user(), $request->input('note'));

            return 'Ignored. It will not be listed as unknown any more.';
        });
    }

    public function unignore(Request $request, string $addressId, NetworkActions $actions): RedirectResponse
    {
        return $this->attempt(function () use ($request, $addressId, $actions): string {
            $actions->unignore(NetworkAddress::query()->findOrFail($addressId), $request->user());

            return 'Listed as unknown again.';
        });
    }

    public function createAsset(Request $request, string $addressId, NetworkActions $actions): RedirectResponse
    {
        return $this->attempt(function () use ($request, $addressId, $actions): string {
            $data = $request->validate(['kind' => ['nullable', 'string', 'max:32'], 'name' => ['nullable', 'string', 'max:190']]);
            $actions->createAsset(NetworkAddress::query()->findOrFail($addressId), $request->user(), $data['kind'] ?? 'other', $data['name'] ?? null);

            return 'Asset record created.';
        });
    }

    // ---- switches ----

    public function storeSwitch(Request $request): RedirectResponse
    {
        return $this->attempt(function () use ($request): string {
            $data = $this->validateSwitch($request);
            if (NetworkSwitch::query()->where('address', $data['address'])->exists()) {
                throw new RuntimeException('A switch with this address is already in the list.');
            }
            $switch = NetworkSwitch::query()->create($data);
            $this->audit('network.switch.created', $switch, null, ['address' => $switch->address], $request);

            return 'Switch added. Use "Poll now" to read it.';
        });
    }

    public function updateSwitch(Request $request, string $switchId): RedirectResponse
    {
        return $this->attempt(function () use ($request, $switchId): string {
            $switch = NetworkSwitch::query()->findOrFail($switchId);
            $switch->forceFill($this->validateSwitch($request, $switch))->save();
            $this->audit('network.switch.updated', $switch, null, ['address' => $switch->address], $request);

            return 'Saved.';
        });
    }

    public function deleteSwitch(Request $request, string $switchId): RedirectResponse
    {
        // Going back would open the removed switch's own page (404): the list is shown instead.
        return $this->attempt(function () use ($request, $switchId): string {
            $switch = NetworkSwitch::query()->findOrFail($switchId);
            \App\Models\Network\NetworkPort::query()->where('switch_id', $switch->id)->delete();
            \App\Models\Network\NetworkMacPort::query()->where('switch_id', $switch->id)->delete();
            $this->audit('network.switch.deleted', $switch, ['address' => $switch->address], null, $request);
            $switch->delete();

            return 'Switch removed.';
        }, route('admin.network.switches'));
    }

    public function pollSwitch(Request $request, string $switchId, NetworkJobs $jobs): RedirectResponse
    {
        return $this->attempt(function () use ($request, $switchId, $jobs): string {
            $switch = NetworkSwitch::query()->findOrFail($switchId);
            $job = $jobs->queueSwitchPoll($switch, $request->user()?->id);
            $this->audit('network.switch.poll_queued', $switch, null, ['job_id' => $job->id], $request);

            return 'Poll queued. The result appears here when the computer that talks to the switch reports back.';
        });
    }

    /** @return array<string,string> */
    private function subnetLabels(): array
    {
        return [
            'cidr' => trans('validation.labels.field_network'), 'name' => trans('validation.labels.field_name'), 'vlan_id' => trans('validation.labels.field_vlan'),
            'gateway' => trans('validation.labels.field_gateway'), 'site' => trans('validation.labels.field_site'), 'sweep_interval_hours' => trans('validation.labels.field_sweep_hours'),
            'sweep_agent_device_id' => trans('validation.labels.field_sweep_computer'),
        ];
    }

    /** @return array<string,mixed> */
    private function validateSwitch(Request $request, ?NetworkSwitch $existing = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'address' => ['required', 'ip', function (string $attribute, mixed $value, \Closure $fail): void {
                if (filter_var($value, FILTER_VALIDATE_IP) !== false && ! NetworkRules::isUsableIpv4((string) $value)) {
                    $fail('Use a normal IPv4 address (not loopback, link-local, multicast or broadcast).');
                }
            }],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'snmp_credential_id' => ['nullable', 'uuid', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && $value !== '' && ! NetworkSnmpCredential::query()->whereKey($value)->exists()) {
                    $fail('These SNMP credentials no longer exist.');
                }
            }],
            'probe_device_id' => ['nullable', 'uuid'], 'poll_interval_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'enabled' => ['nullable', 'boolean'],
        ], [], [
            'name' => trans('validation.labels.field_name'), 'address' => trans('validation.labels.field_switch_address'), 'port' => trans('validation.labels.field_snmp_port'),
            'snmp_credential_id' => trans('validation.labels.field_snmp_credentials'), 'probe_device_id' => trans('validation.labels.field_probe_computer'),
            'poll_interval_minutes' => trans('validation.labels.field_poll_minutes'),
        ]);

        return [
            'name' => $data['name'], 'address' => $data['address'], 'port' => (int) ($data['port'] ?? 161),
            'snmp_credential_id' => $data['snmp_credential_id'] ?? null, 'probe_device_id' => $data['probe_device_id'] ?? null,
            'poll_interval_minutes' => max((int) config('network.min_poll_interval_minutes', 5), (int) ($data['poll_interval_minutes'] ?? 60)),
            'enabled' => $request->boolean('enabled', $existing?->enabled ?? true),
        ];
    }

    // ---- credentials, OUI, NetBox ----

    public function storeCredential(Request $request): RedirectResponse
    {
        return $this->attempt(function () use ($request): string {
            $base = $request->validate(['name' => ['required', 'string', 'max:120'], 'version' => ['required', Rule::in(['v2c', 'v3'])]], [], ['name' => trans('validation.labels.field_name')]);
            if ($base['version'] === 'v2c') {
                $d = $request->validate(['community' => ['required', 'string', 'min:3', 'max:128']], [], ['community' => trans('validation.labels.field_community')]);
                $secrets = ['community' => $d['community']];
            } else {
                $d = $request->validate([
                    'user' => ['required', 'string', 'max:64'], 'auth_protocol' => ['required', Rule::in(['sha1', 'sha256', 'sha384', 'sha512'])], 'auth_secret' => ['required', 'string', 'min:8', 'max:128'],
                    'priv_protocol' => ['required', Rule::in(['aes128', 'aes192', 'aes256'])], 'priv_secret' => ['required', 'string', 'min:8', 'max:128'], 'context' => ['nullable', 'string', 'max:64'],
                ], [], ['user' => trans('validation.labels.field_snmp_user'), 'auth_protocol' => trans('validation.labels.field_auth_protocol'), 'auth_secret' => trans('validation.labels.field_auth_passphrase'), 'priv_protocol' => trans('validation.labels.field_priv_protocol'), 'priv_secret' => trans('validation.labels.field_priv_passphrase'), 'context' => trans('validation.labels.field_context')]);
                $secrets = $d;
            }
            $credential = NetworkSnmpCredential::query()->create(['name' => $base['name'], 'version' => $base['version'], 'secrets' => $secrets, 'created_by' => $request->user()?->id]);
            $this->audit('network.credential.created', $credential, null, ['name' => $credential->name, 'version' => $credential->version], $request);

            return 'Credentials saved (encrypted, they will not be shown again).';
        });
    }

    public function deleteCredential(Request $request, string $credentialId): RedirectResponse
    {
        return $this->attempt(function () use ($request, $credentialId): string {
            $credential = NetworkSnmpCredential::query()->findOrFail($credentialId);
            if (NetworkSwitch::query()->where('snmp_credential_id', $credential->id)->exists()) {
                throw new RuntimeException('A switch still uses these credentials.');
            }
            $this->audit('network.credential.deleted', $credential, ['name' => $credential->name], null, $request);
            $credential->delete();

            return 'Credentials removed.';
        });
    }

    public function importOui(Request $request, OuiRegistry $oui): RedirectResponse
    {
        return $this->attempt(function () use ($request, $oui): string {
            $request->validate(['oui_file' => ['required', 'file', 'max:'.(int) config('network.oui_max_upload_kb', 12288)]]);
            $count = $oui->import((string) file_get_contents($request->file('oui_file')->getRealPath()));
            app(AuditLogger::class)->log('network.oui.imported', 'network_oui', 'list', null, ['entries' => $count], $request->user()?->id);

            return "Vendor list imported: {$count} entries.";
        });
    }

    public function netboxSync(Request $request, NetBoxSync $sync): RedirectResponse
    {
        return $this->attempt(function () use ($request, $sync): string {
            $instance = ConnectorInstance::query()->where('connector', 'netbox')->where('enabled', true)->first();
            if ($instance === null) {
                throw new RuntimeException('Set up and enable the NetBox integration first (Settings > Integrations).');
            }
            $s = $sync->run($instance);
            app(AuditLogger::class)->log('network.netbox.synced', 'connector_instance', (string) $instance->id, null, $s, $request->user()?->id);

            return "NetBox sync done: {$s['pulled']} subnet(s) pulled, {$s['pushed_prefixes']} prefix(es) and {$s['pushed_addresses']} address(es) pushed.";
        });
    }

    // ---- helpers ----

    /** @return list<Device> */
    private function onlineDevices(): array
    {
        $cutoff = now()->subMinutes((int) config('network.online_after_minutes', 20));

        return Device::query()->whereNotNull('last_seen_at')->where('last_seen_at', '>=', $cutoff)->orderBy('hostname')->limit(300)->get(['id', 'hostname'])->all();
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        $u = $request->user();

        return [
            'manage' => $u instanceof User && $u->hasPermission(NetworkRules::PERM_MANAGE),
            'probe' => $u instanceof User && $u->hasPermission(NetworkRules::PERM_PROBE),
        ];
    }

    private function audit(string $action, object $entity, ?array $before, ?array $after, Request $request): void
    {
        app(AuditLogger::class)->log($action, Str::snake(class_basename($entity)), (string) $entity->id, $before, $after, $request->user()?->id);
    }

    /** @param  string|null  $successUrl  where to go after success; back to the page by default */
    private function attempt(Closure $action, ?string $successUrl = null): RedirectResponse
    {
        try {
            $message = $action();
        } catch (RuntimeException|InvalidArgumentException $e) {
            return back()->with('network_error', $e->getMessage());
        }

        return ($successUrl !== null ? redirect()->to($successUrl) : back())->with('status', is_string($message) ? $message : 'Done.');
    }
}

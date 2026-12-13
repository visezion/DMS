<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageVersion;
use App\Models\Printing\PrintDeviceSync;
use Illuminate\Support\Facades\DB;

/**
 * "Does PaperCut work end to end?" in one place: an ordered list of checks from the connector to the PCs, and the same
 * picture for one PC. Read only, tenant scoped like the rest (models carry the tenant scope), and it never calls the PaperCut
 * server: the status is the cached one that Refresh status and the scheduled tick write.
 */
final class PaperCutHealth
{
    public function __construct(
        private readonly PrintingSettings $settings,
        private readonly PaperCutStatus $status,
        private readonly PaperCutClientDeployment $deployment,
    ) {
    }

    /**
     * Each check: key, ok (true/false, null = not applicable or unknown), label, detail (a fixed sentence, may hold numbers),
     * value (a name or address to show as is, or ''), fix_label and fix_url (only when not ok).
     *
     * @return array{checks:list<array<string,mixed>>,ok:bool,todo:int,next:?array<string,mixed>}
     */
    public function build(): array
    {
        $instance = ConnectorInstance::query()->where('connector', 'papercut')->orderBy('created_at')->first();
        $status = $instance !== null && $instance->enabled ? $this->status->get($instance->tenant_id) : null;
        $versionId = $this->settings->papercutPackageVersionId();
        $version = $versionId !== null ? PackageVersion::query()->find($versionId) : null;
        $groupIds = $version !== null ? $this->deployment->groupIdsFor([$version->id]) : [];
        $client = route('admin.printing.papercut-client');
        $checks = [];

        // a. The connector.
        $connectorUrl = $instance === null ? route('admin.integrations.create', ['connector' => 'papercut']) : route('admin.integrations.edit', ['id' => $instance->id]);
        $checks[] = $this->check('connector', $instance !== null && $instance->enabled, 'PaperCut is connected',
            $instance === null ? 'Add the PaperCut connector so DMS can show its status.' : ($instance->enabled ? 'The PaperCut connector is on.' : 'The PaperCut connector is turned off.'),
            '', $instance === null ? 'Connect PaperCut' : 'Open the connector', $connectorUrl);

        // b. The server answers (cached status, no network call here).
        if ($instance === null || ! $instance->enabled) {
            $checks[] = $this->check('server', null, 'The PaperCut server answers', 'Connect PaperCut first.', '', null, null);
        } elseif ($status === null) {
            $checks[] = $this->check('server', false, 'The PaperCut server answers', 'The status has not been read yet. Use Refresh status.', '', 'Refresh status', route('admin.printing.index').'#papercut');
        } elseif (! $status['ok']) {
            $checks[] = $this->check('server', false, 'The PaperCut server answers', 'PaperCut does not answer.', (string) ($status['error'] ?? ''), 'Open the connector', $connectorUrl);
        } else {
            $checks[] = $this->check('server', true, 'The PaperCut server answers', 'The last check worked.', '', null, null);
        }

        // c. The client folder.
        $checks[] = $this->check('client', $version !== null, 'The PaperCut client is uploaded',
            $version !== null ? 'The client package is ready.' : 'Upload the client folder of your PaperCut server.', '', 'Upload the client', $client);

        // d. The server address the PCs get, and whether it is the connector's.
        $own = $this->settings->papercutClientServer();
        $connectorHost = $instance !== null ? trim((string) (($instance->config ?? [])['server_host'] ?? '')) : '';
        $address = $this->organisationAddress($instance);
        if ($address === null) {
            $checks[] = $this->check('address', false, 'The PCs know the PaperCut server', 'Set the server name or IP address the PaperCut client connects to.', '', 'Set the address', $client.'#server');
        } else {
            $differs = $own !== null && $connectorHost !== ''
                && ! in_array(strtolower($connectorHost), [strtolower($own['server-name']), strtolower($own['server-ip'])], true);
            $detail = $own === null ? 'The address of the PaperCut connector is used.' : ($differs ? 'This differs from the connector address. That is fine if the PCs reach PaperCut another way.' : 'The PCs connect to this address.');
            $checks[] = $this->check('address', true, 'The PCs know the PaperCut server', $detail, $address['text'], null, null);
        }

        // e. Groups.
        $checks[] = $version === null
            ? $this->check('groups', null, 'Groups are chosen for the client', 'Upload the client first.', '', null, null)
            : $this->check('groups', $groupIds !== [], 'Groups are chosen for the client',
                $groupIds !== [] ? count($groupIds).' group(s) get the client.' : 'Choose the groups of PCs that get the client.', '', 'Choose groups', $client.'#groups');

        // f. Installs (the numbers the client page already works out).
        $rows = $version !== null ? $this->deployment->status($version) : [];
        if ($groupIds === [] || $rows === []) {
            $checks[] = $this->check('installed', null, 'The client is installed on the PCs', 'No PC has been asked to install it yet.', '', null, null);
        } else {
            $installed = array_sum(array_column($rows, 'installed'));
            $failed = array_sum(array_column($rows, 'failed'));
            $waiting = array_sum(array_column($rows, 'waiting'));
            $checks[] = $this->check('installed', $failed === 0 && $waiting === 0 && $installed > 0, 'The client is installed on the PCs',
                $installed.' installed, '.$failed.' failed, '.$waiting.' waiting', '', $failed > 0 ? 'See why' : 'See the PCs', $client.'#groups');
        }

        // g. The PCs wrote the client settings: the PaperCut result each PC reported with its last print sync (papercut_status).
        // The PCs counted: those in the client's groups, plus those a print profile sent PaperCut settings to (they reported a
        // result although no client group reaches them; seen on the TESTPC lab, where the checklist said "no group" instead).
        $members = $groupIds === [] ? [] : DB::table('device_group_memberships')->whereIn('device_group_id', $groupIds)->pluck('device_id')->all();
        $reported = PrintDeviceSync::query()->whereIn('papercut_status', ['configured', 'failed', 'not_installed'])->pluck('device_id')->all();
        if ($groupIds === [] && $reported === []) {
            $checks[] = $this->check('settings', null, 'The PCs wrote the PaperCut client settings', 'No group gets the client yet.', '', null, null);
        } elseif (! $this->settings->enabled()) {
            $checks[] = $this->check('settings', false, 'The PCs wrote the PaperCut client settings', 'Printing is turned off, so no settings are sent.', '', 'Turn printing on', route('admin.printing.settings', ['enable' => 1]));
        } else {
            $deviceIds = array_values(array_unique(array_map('strval', array_merge($members, $reported))));
            $by = $deviceIds === [] ? collect() : PrintDeviceSync::query()->whereIn('device_id', $deviceIds)->pluck('papercut_status');
            $done = $by->filter(fn ($s) => $s === 'configured')->count();
            $bad = $by->filter(fn ($s) => in_array($s, ['failed', 'not_installed'], true))->count();
            // PCs where PaperCut is off (a profile turns it off, or nothing was sent) are neither done nor waiting.
            $off = $by->filter(fn ($s) => in_array($s, ['removed', 'not_managed'], true))->count();
            $wait = max(0, count($deviceIds) - $done - $bad - $off);
            if ($deviceIds === []) {
                $checks[] = $this->check('settings', null, 'The PCs wrote the PaperCut client settings', 'These groups have no PC yet.', '', null, null);
            } else {
                $checks[] = $this->check('settings', $bad === 0 && $wait === 0, 'The PCs wrote the PaperCut client settings',
                    $done.' done, '.$bad.' failed, '.$wait.' waiting', '', 'See the PCs', route('admin.printing.index').'#refusals');
            }
        }

        // h. Printers in error on the PaperCut server (from the cached status).
        $errors = $status['printers_in_error'] ?? null;
        $checks[] = $status === null || ! $status['ok'] || $errors === null
            ? $this->check('printers', null, 'No printer is in error on PaperCut', 'Not known until the status is read.', '', null, null)
            : $this->check('printers', $errors === 0, 'No printer is in error on PaperCut', $errors === 0 ? 'No printer is in error.' : $errors.' printer(s) are in error on the PaperCut server.', '', 'Open the connector', $connectorUrl);

        $todo = array_values(array_filter($checks, fn (array $c) => $c['ok'] === false));

        return ['checks' => $checks, 'ok' => $todo === [], 'todo' => count($todo), 'next' => $todo[0] ?? null];
    }

    /**
     * PaperCut on one PC, or null when PaperCut is not in use for it (no connector, no profile that turns it on, no client package
     * for one of its groups).
     *
     * @return array<string,mixed>|null
     */
    public function forDevice(Device $device): ?array
    {
        $instance = ConnectorInstance::query()->where('connector', 'papercut')->orderBy('created_at')->first();
        $profile = app(PrintProfileResolver::class)->forDevice($device)['papercut'] ?? null;
        $versionId = $this->settings->papercutPackageVersionId();
        $groupIds = DB::table('device_group_memberships')->where('device_id', $device->id)->pluck('device_group_id')->map(fn ($id) => (string) $id)->all();
        $packageJobs = $versionId === null ? collect() : DmsJob::query()->where('target_type', 'group')->whereIn('job_type', PaperCutClientDeployment::INSTALL_TYPES)
            ->whereIn('target_id', $groupIds)->get(['id', 'payload'])
            ->filter(fn (DmsJob $j) => (string) ((is_array($j->payload) ? $j->payload : [])['package_version_id'] ?? '') === $versionId);
        $connectorOn = $instance !== null && $instance->enabled;
        $profileOn = $profile !== null && $profile['mode'] === 'on';
        if (! $connectorOn && ! $profileOn && $packageJobs->isEmpty()) {
            return null;
        }
        $off = $profile !== null && $profile['mode'] === 'off';

        // The newest install run of the client for this PC, also from a "Re-run" on the PC page (a new job aimed at the PC).
        $rerunJobIds = $packageJobs->isEmpty() ? [] : DmsJob::query()->where('target_type', 'device')->where('target_id', $device->id)
            ->whereIn('job_type', PaperCutClientDeployment::INSTALL_TYPES)->get(['id', 'payload'])
            ->filter(fn (DmsJob $j) => (string) ((is_array($j->payload) ? $j->payload : [])['package_version_id'] ?? '') === $versionId)->pluck('id')->all();
        $run = $packageJobs->isEmpty() ? null : JobRun::query()->whereIn('job_id', array_merge($packageJobs->pluck('id')->all(), $rerunJobIds))->where('device_id', $device->id)->orderByDesc('updated_at')->first(['status', 'result_payload']);
        $runStatus = $run === null ? null : strtolower((string) $run->status);
        $install = match (true) {
            $packageJobs->isEmpty() => 'none',
            $runStatus === 'success' => 'installed',
            in_array($runStatus, ['failed', 'timeout', 'cancelled', 'expired'], true) => 'failed',
            default => 'waiting',
        };

        $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
        $sent = $this->settings->papercutPackageVersionId() !== null || $profileOn;
        $settings = match (true) {
            $off => 'off',
            ! $sent => 'none',
            $sync === null || $sync->papercut_status === null => 'waiting',
            $sync->papercut_status === 'configured' => 'ok',
            in_array($sync->papercut_status, ['failed', 'not_installed'], true) => 'failed',
            default => 'waiting',
        };
        $settingsMessage = match (true) {
            $settings !== 'failed' => '',
            $sync?->papercut_status === 'not_installed' => 'The PaperCut client is not installed on this PC, so its settings cannot be written.',
            default => (string) ($sync?->papercut_message ?? ''),
        };

        // Which server the PC gets, and where that comes from.
        $server = null;
        $source = null;
        if (! $off) {
            if ($profileOn && ($profile['server'] ?? null) !== null) {
                $server = self::format($profile['server']);
                $source = 'profile';
            } elseif ($versionId !== null || $profileOn) {
                $own = $this->settings->papercutClientServer();
                $org = $this->organisationAddress($instance);
                $server = $org['text'] ?? null;
                $source = $server === null ? null : ($own !== null ? 'organization' : 'connector');
            }
        }

        return [
            'install' => $install,
            'install_message' => $run !== null && $install === 'failed' ? PaperCutClientDeployment::failureText(is_array($run->result_payload) ? $run->result_payload : []) : '',
            'settings' => $settings,
            'settings_message' => $settingsMessage,
            'settings_at' => $sync?->papercut_at,
            'server' => $server,
            'source' => $source,
            'profile' => $source === 'profile' || $off ? $profile['profile'] ?? null : null,
            'off' => $off,
            'url' => route('admin.printing.papercut-client'),
        ];
    }

    /** @return array{text:string}|null the address the PCs get when no profile says otherwise (client page first, then the connector) */
    private function organisationAddress(?ConnectorInstance $instance): ?array
    {
        $own = $this->settings->papercutClientServer();
        if ($own !== null) {
            return ['text' => self::format($own)];
        }
        if ($instance === null || ! $instance->enabled) {
            return null;
        }
        $config = (array) $instance->config;
        $host = trim((string) ($config['server_host'] ?? ''));
        $name = trim((string) ($config['server_name'] ?? ''));
        $port = (string) ((int) ($config['client_port'] ?? 9191) ?: 9191);
        $isIp = preg_match('/^[0-9]{1,3}(\.[0-9]{1,3}){3}$/D', $host) === 1;
        $candidate = ['server-name' => $name !== '' ? $name : ($isIp ? '' : $host), 'server-ip' => $isIp ? $host : '', 'server-port' => $port];
        if (! PrintingRules::paperCutConfig($candidate) || ($candidate['server-name'] === '' && $candidate['server-ip'] === '')) {
            return null;
        }

        return ['text' => self::format($candidate)];
    }

    /** @param array<string,string> $server */
    private static function format(array $server): string
    {
        $host = ($server['server-name'] ?? '') !== '' ? $server['server-name'] : ($server['server-ip'] ?? '');

        return $host.':'.($server['server-port'] ?? '9191');
    }

    /** @return array<string,mixed> */
    private function check(string $key, ?bool $ok, string $label, string $detail, string $value, ?string $fixLabel, ?string $fixUrl): array
    {
        $row = ['key' => $key, 'ok' => $ok, 'label' => $label, 'detail' => $detail, 'value' => $value];
        if ($ok === false && $fixLabel !== null && $fixUrl !== null) {
            $row['fix_label'] = $fixLabel;
            $row['fix_url'] = $fixUrl;
        }

        return $row;
    }
}

<?php

namespace App\Services\Printing;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Models\Printing\Printer;
use Illuminate\Support\Facades\DB;

/**
 * Stores what a PC reported for its print_sync job: one status per printer (print_device_states, upsert by local name, rows the
 * PC no longer reports are removed) and the outcome on print_device_syncs. Only for the PC the job was addressed to, and only for
 * the job the sync row currently waits for: the late result of a superseded job changes nothing. Unknown fields are ignored and no
 * free text is trusted (statuses are an allowlist, messages are trimmed and stripped of control characters).
 */
class PrintResultIngestor
{
    private const PRINTER_STATUSES = ['installed', 'pending_logon', 'refused_wpp', 'conflict_existing', 'failed'];
    private const REMOVED_STATUSES = ['removed', 'pending_removal_logon', 'failed'];
    private const OK_STATUSES = ['installed', 'pending_logon'];
    private const SETTINGS_STATUSES = ['applied', 'unchanged', 'partial', 'not_supported', 'not_installed', 'failed'];
    private const DEFAULT_STATUSES = ['set', 'unchanged', 'removed', 'not_managed', 'failed'];
    private const MAX_ENTRIES = 300;

    /**
     * @param  string  $runStatus  the run status the agent reported (success, failed, running, ...)
     */
    public function ingestJobResult(Device $device, DmsJob $job, array $result, string $runStatus = 'success'): void
    {
        if ($job->job_type !== PrintingRules::JOB_SYNC || (string) $job->target_id !== (string) $device->id) {
            return;
        }
        $runStatus = strtolower($runStatus);
        if (in_array($runStatus, ['running', 'pending', 'queued', 'cancelled'], true)) {
            return;
        }
        $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
        if ($sync === null || (string) $sync->last_job_id !== (string) $job->id) {
            return; // a superseded or unknown job
        }
        $hash = is_array($job->payload) ? (string) ($job->payload['desired_hash'] ?? '') : '';
        if ($hash === '') {
            return;
        }

        if ($runStatus !== 'success' && $runStatus !== 'completed') {
            $sync->forceFill(['status' => 'failed', 'last_result_at' => now(), 'next_attempt_at' => now()->addMinutes(PrintSyncService::backoffMinutes((int) $sync->attempts))])->save();

            return;
        }

        $printers = $this->printers($result['printers'] ?? null);
        $removed = $this->removed($result['removed'] ?? null);
        $papercut = is_array($result['papercut'] ?? null) ? (string) ($result['papercut']['status'] ?? '') : '';
        $outcome = $this->outcome($printers, $removed, $papercut);
        $printers = $this->markAgentTooOld($device, $printers);
        $default = $this->defaultPrinter($device, $job, $result['default_printer'] ?? null);
        $papercutResult = $this->papercutResult($job, $result['papercut'] ?? null);

        DB::transaction(function () use ($device, $sync, $hash, $printers, $removed, $outcome, $default, $papercutResult): void {
            $this->storeStates($device, $printers, $removed);
            $applied = in_array($outcome, ['applied', 'partial'], true);
            $sync->forceFill([
                'status' => $outcome,
                'applied_hash' => $applied ? $hash : $sync->applied_hash,
                'attempts' => $applied ? 0 : (int) $sync->attempts,
                'next_attempt_at' => $applied ? null : now()->addMinutes(PrintSyncService::backoffMinutes((int) $sync->attempts)),
                'last_result_at' => now(),
                'refusal' => null,
                'default_printer_status' => $default['status'],
                'default_printer_message' => $default['message'] === '' ? null : $default['message'],
                'papercut_status' => $papercutResult['status'],
                'papercut_message' => $papercutResult['message'],
                'papercut_at' => $papercutResult['status'] === null ? null : now(),
            ])->save();
        });
    }

    private const PAPERCUT_STATUSES = ['configured', 'removed', 'not_managed', 'not_installed', 'failed'];

    /**
     * What the PC reported about the PaperCut client settings. "unchanged" means the PC already had what DMS sent, so it is stored as
     * that state: configured when DMS sent a server, removed when it sent "off", not_managed when it sent nothing.
     *
     * @return array{status: ?string, message: ?string}
     */
    private function papercutResult(DmsJob $job, mixed $reported): array
    {
        if (! is_array($reported) || ! is_string($reported['status'] ?? null) || $reported['status'] === '') {
            return ['status' => null, 'message' => null];
        }
        $status = $reported['status'];
        if ($status === 'unchanged') {
            $sent = is_array($job->payload) ? ($job->payload['papercut'] ?? null) : null;
            $status = ! is_array($sent) ? 'not_managed' : (($sent['present'] ?? false) === true ? 'configured' : 'removed');
        }
        $status = in_array($status, self::PAPERCUT_STATUSES, true) ? $status : 'failed';
        $message = self::text($reported['message'] ?? '');

        return ['status' => $status, 'message' => $message === '' ? null : $message];
    }

    /**
     * Printers whose profile gives them settings, on a PC whose agent is too old to apply them: settings_status agent_too_old.
     *
     * @param  list<array<string,mixed>>  $printers
     * @return list<array<string,mixed>>
     */
    private function markAgentTooOld(Device $device, array $printers): array
    {
        if (PrintingRules::agentAtLeast($device->agent_version, PrintingRules::SETTINGS_MIN_AGENT_VERSION)) {
            return $printers;
        }
        $wanted = [];
        foreach (app(PrintProfileResolver::class)->forDevice($device)['printers'] as $key => $row) {
            if ($row['printer']->kind !== 'smb' && ($row['settings'] !== [] || $row['ticket_id'] !== null)) {
                $wanted[$key] = true;
            }
        }
        foreach ($printers as $i => $p) {
            if ($p['key'] !== null && isset($wanted[$p['key']])) {
                $printers[$i]['settings_status'] = 'agent_too_old';
                $printers[$i]['settings_message'] = 'Settings need agent '.PrintingRules::SETTINGS_MIN_AGENT_VERSION.' or newer. The printer itself is installed.';
            }
        }

        return $printers;
    }

    /** @return array{status:?string,message:string} what the PC reported about the default printer (null: not part of this job) */
    private function defaultPrinter(Device $device, DmsJob $job, mixed $reported): array
    {
        $sent = is_array($job->payload) && array_key_exists('default_printer', $job->payload);
        if (! $sent) {
            $wanted = app(PrintProfileResolver::class)->forDevice($device)['default'] ?? null;

            return $wanted === null ? ['status' => null, 'message' => '']
                : ['status' => 'agent_too_old', 'message' => 'Setting the default printer needs agent '.PrintingRules::SETTINGS_MIN_AGENT_VERSION.' or newer.'];
        }
        if (! is_array($reported)) {
            return ['status' => 'failed', 'message' => 'The PC did not report the default printer.'];
        }
        $status = (string) ($reported['status'] ?? '');

        return ['status' => in_array($status, self::DEFAULT_STATUSES, true) ? $status : 'failed', 'message' => self::text($reported['message'] ?? '')];
    }

    /** @return list<array{key:?string,name:string,status:string,message:string}> */
    private function printers(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? array_slice($list, 0, self::MAX_ENTRIES) : [] as $row) {
            if (! is_array($row) || ! PrintingRules::name($row['name'] ?? null)) {
                continue;
            }
            $status = (string) ($row['status'] ?? '');
            [$settingsStatus, $settingsMessage] = $this->settings($row['settings'] ?? null);
            $out[] = [
                'key' => is_string($row['key'] ?? null) && preg_match('/^[0-9a-f-]{36}$/Di', $row['key']) === 1 ? strtolower($row['key']) : null,
                'name' => (string) $row['name'],
                'status' => in_array($status, self::PRINTER_STATUSES, true) ? $status : 'failed',
                'message' => self::text($row['message'] ?? ''),
                'settings_status' => $settingsStatus,
                'settings_message' => $settingsMessage,
            ];
        }

        return $out;
    }

    /** Settings keys the agent names in not_supported, in plain words. */
    private const SETTING_LABELS = [
        'color' => 'colour', 'duplex' => 'two-sided', 'paper_size' => 'paper size', 'orientation' => 'orientation', 'collate' => 'collate',
        'quality' => 'print quality', 'pages_per_sheet' => 'pages per sheet', 'input_bin' => 'paper tray', 'media_type' => 'paper type',
        'vendor' => 'vendor options', 'print_ticket' => 'parts of the PrintTicket',
    ];

    /**
     * The settings part of one printer result: status from the allowlist, and a message that names the settings the printer does
     * not offer in plain words.
     *
     * @return array{0:?string,1:string}
     */
    private function settings(mixed $value): array
    {
        if (! is_array($value)) {
            return [null, ''];
        }
        $status = (string) ($value['status'] ?? '');
        $status = in_array($status, self::SETTINGS_STATUSES, true) ? $status : 'failed';
        $message = self::text($value['message'] ?? '');
        $missing = [];
        foreach (is_array($value['not_supported'] ?? null) ? array_slice($value['not_supported'], 0, 30) : [] as $key) {
            if (is_string($key) && preg_match('/^[a-z_]{1,40}$/D', $key) === 1) {
                $missing[] = self::SETTING_LABELS[$key] ?? str_replace('_', ' ', $key);
            } elseif (is_string($key) && PrintSettings::ref(['ns' => 'urn:x', 'name' => $key]) !== null) {
                $missing[] = $key;
            }
        }
        if ($missing !== []) {
            $message = trim($message.' Not offered by this printer: '.implode(', ', array_unique($missing)).'.');
        }

        return [$status, mb_substr($message, 0, 500)];
    }

    /** @return list<array{name:string,status:string,message:string}> */
    private function removed(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? array_slice($list, 0, self::MAX_ENTRIES) : [] as $row) {
            if (! is_array($row) || ! PrintingRules::name($row['name'] ?? null)) {
                continue;
            }
            $status = (string) ($row['status'] ?? '');
            $out[] = ['name' => (string) $row['name'], 'status' => in_array($status, self::REMOVED_STATUSES, true) ? $status : 'failed', 'message' => self::text($row['message'] ?? '')];
        }

        return $out;
    }

    /** applied: nothing went wrong; partial: some printers are not in place; failed: nothing worked. */
    private function outcome(array $printers, array $removed, string $papercut): string
    {
        $bad = 0;
        $good = 0;
        foreach ($printers as $p) {
            in_array($p['status'], self::OK_STATUSES, true) ? $good++ : $bad++;
        }
        foreach ($removed as $r) {
            $r['status'] === 'failed' ? $bad++ : $good++;
        }
        if ($papercut === 'failed') {
            $bad++;
        }
        if ($bad === 0) {
            return 'applied';
        }

        return $good === 0 ? 'failed' : 'partial';
    }

    /**
     * @param  list<array{key:?string,name:string,status:string,message:string}>  $printers
     * @param  list<array{name:string,status:string,message:string}>  $removed
     */
    private function storeStates(Device $device, array $printers, array $removed): void
    {
        $known = Printer::query()->whereIn('id', array_values(array_filter(array_column($printers, 'key'))))->pluck('id')->map(fn ($id) => (string) $id)->all();
        $seen = [];
        foreach ($printers as $p) {
            $seen[$p['name']] = true;
            $this->upsert($device, in_array($p['key'], $known, true) ? $p['key'] : null, $p['name'], $p['status'], $p['message'], $p['settings_status'] ?? null, $p['settings_message'] ?? '');
        }
        foreach ($removed as $r) {
            if ($r['status'] === 'removed') {
                continue; // gone: the row is pruned below
            }
            $seen[$r['name']] = true;
            $this->upsert($device, null, $r['name'], $r['status'], $r['message']);
        }
        $stale = PrintDeviceState::query()->where('device_id', $device->id)->get(['id', 'local_name'])
            ->reject(fn (PrintDeviceState $s) => isset($seen[$s->local_name]))->pluck('id')->all();
        if ($stale !== []) {
            PrintDeviceState::query()->whereIn('id', $stale)->delete();
        }
    }

    private function upsert(Device $device, ?string $printerId, string $name, string $status, string $message, ?string $settingsStatus = null, string $settingsMessage = ''): void
    {
        PrintDeviceState::query()->updateOrCreate(
            ['device_id' => $device->id, 'local_name' => $name],
            [
                'tenant_id' => $device->tenant_id, 'printer_id' => $printerId, 'status' => $status, 'message' => $message === '' ? null : $message, 'observed_at' => now(),
                'settings_status' => $settingsStatus, 'settings_message' => $settingsMessage === '' ? null : $settingsMessage,
            ],
        );
    }

    private static function text(mixed $value): string
    {
        $s = is_scalar($value) ? (string) $value : '';
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';

        return mb_substr(trim($s), 0, 500);
    }
}

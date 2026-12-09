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
    private const MAX_ENTRIES = 300;

    /**
     * @param  string  $runStatus  the run status the agent reported (success, failed, running, ...)
     */
    public function ingestJobResult(Device $device, DmsJob $job, array $result, string $runStatus = 'success'): void
    {
        if (! PrintingRules::isPrintJobType($job->job_type) || (string) $job->target_id !== (string) $device->id) {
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

        DB::transaction(function () use ($device, $sync, $hash, $printers, $removed, $outcome): void {
            $this->storeStates($device, $printers, $removed);
            $applied = in_array($outcome, ['applied', 'partial'], true);
            $sync->forceFill([
                'status' => $outcome,
                'applied_hash' => $applied ? $hash : $sync->applied_hash,
                'attempts' => $applied ? 0 : (int) $sync->attempts,
                'next_attempt_at' => $applied ? null : now()->addMinutes(PrintSyncService::backoffMinutes((int) $sync->attempts)),
                'last_result_at' => now(),
                'refusal' => null,
            ])->save();
        });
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
            $out[] = [
                'key' => is_string($row['key'] ?? null) && preg_match('/^[0-9a-f-]{36}$/Di', $row['key']) === 1 ? strtolower($row['key']) : null,
                'name' => (string) $row['name'],
                'status' => in_array($status, self::PRINTER_STATUSES, true) ? $status : 'failed',
                'message' => self::text($row['message'] ?? ''),
            ];
        }

        return $out;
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
            $this->upsert($device, in_array($p['key'], $known, true) ? $p['key'] : null, $p['name'], $p['status'], $p['message']);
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

    private function upsert(Device $device, ?string $printerId, string $name, string $status, string $message): void
    {
        PrintDeviceState::query()->updateOrCreate(
            ['device_id' => $device->id, 'local_name' => $name],
            ['tenant_id' => $device->tenant_id, 'printer_id' => $printerId, 'status' => $status, 'message' => $message === '' ? null : $message, 'observed_at' => now()],
        );
    }

    private static function text(mixed $value): string
    {
        $s = is_scalar($value) ? (string) $value : '';
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';

        return mb_substr(trim($s), 0, 500);
    }
}

<?php

namespace App\Services\Backup;

use App\Models\Backup\DeviceBackupKey;
use App\Models\Backup\EndpointBackupPolicy;
use App\Models\Backup\EndpointBackupRun;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\OpenSslKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Optional endpoint file backup with restic (BSD-2-Clause). DMS does not bundle restic: the policy names the binary's path on the PCs and its SHA-256, and
 * the agent refuses to run anything else. Only user data is backed up (folders named in the policy; the agent refuses Windows, Program Files and
 * DMS's own folders). On DMS Freeze PCs the data must live in persistent folders or on a data volume, otherwise the next restart discards it anyway.
 *
 * Repository credentials never travel in the clear and are never stored on the PC: the server seals them to the device's own public key
 * ("dms-backup-v1": P-256 ECDH + HKDF-SHA256 + AES-256-GCM, the same construction as dms-laps-v1 in the other direction). The device creates that key
 * pair itself (job action "init"), keeps the private half protected on the PC, and only this device can open the credentials in its job.
 * Job type: backup_run, created only here (the generic job endpoint refuses it), with action init | run | snapshots | restore.
 */
class EndpointBackupService
{
    public const JOB_TYPE = 'backup_run';
    public const SCHEME = 'dms-backup-v1';

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public static function isBackupJobType(?string $type): bool
    {
        return strtolower(trim((string) $type)) === self::JOB_TYPE;
    }

    /**
     * @param  array<string,mixed>  $in
     * @param  array<string,string>  $env  storage credentials for the repository, e.g. AWS_ACCESS_KEY_ID (kept encrypted, delivered sealed)
     */
    public function createPolicy(array $in, array $env, User $actor): EndpointBackupPolicy
    {
        $paths = $this->lines($in['paths'] ?? '');
        if ($paths === []) {
            throw new InvalidArgumentException('Name at least one folder to back up.');
        }
        foreach ($paths as $p) {
            if (($problem = self::pathProblem($p)) !== null) {
                throw new InvalidArgumentException("Folder '$p': $problem");
            }
        }
        $sha = strtolower(trim((string) ($in['restic_sha256'] ?? '')));
        if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            throw new InvalidArgumentException('Give the SHA-256 of the restic executable (64 hex characters). DMS does not bundle restic.');
        }
        $resticPath = trim((string) ($in['restic_path'] ?? ''));
        if (preg_match('~^[A-Za-z]:[\\\\/]~', $resticPath) !== 1 || str_contains($resticPath, '..') || ! str_ends_with(strtolower($resticPath), 'restic.exe')) {
            throw new InvalidArgumentException('The restic path must be an absolute Windows path ending in restic.exe (for example C:\\Program Files\\restic\\restic.exe).');
        }
        $repository = trim((string) ($in['repository'] ?? ''));
        if (! self::looksLikeRepository($repository)) {
            throw new InvalidArgumentException('Give the restic repository (for example s3:https://s3.example.org/bucket/pcs or \\\\nas\\backups\\pcs).');
        }
        $restoreRoot = trim((string) ($in['restore_root'] ?? 'C:\\DMS-Restore'));
        if (self::pathProblem($restoreRoot) !== null) {
            throw new InvalidArgumentException('The restore folder is not acceptable: '.self::pathProblem($restoreRoot));
        }
        foreach ($env as $k => $v) {
            if (preg_match('/^[A-Z][A-Z0-9_]{1,40}$/', (string) $k) !== 1 || preg_match('/[\r\n\0]/', (string) $v) === 1) {
                throw new InvalidArgumentException('Invalid storage credential name or value.');
            }
        }
        $policy = EndpointBackupPolicy::query()->create([
            'name' => mb_substr(trim((string) ($in['name'] ?? 'Endpoint backup')), 0, 190), 'enabled' => true,
            'target_type' => in_array($in['target_type'] ?? 'group', ['group', 'device'], true) ? $in['target_type'] : 'group', 'target_id' => (string) $in['target_id'],
            'paths' => $paths, 'excludes' => $this->lines($in['excludes'] ?? ''), 'interval_hours' => max(1, min(720, (int) ($in['interval_hours'] ?? 24))),
            'keep_last' => max(1, min(365, (int) ($in['keep_last'] ?? 14))), 'repository' => $repository,
            'credentials' => ['repository_password' => Str::random(40), 'env' => $env],
            'restic_path' => $resticPath, 'restic_sha256' => $sha, 'restore_root' => $restoreRoot, 'created_by' => $actor->id,
        ]);
        $this->audit->log('endpoint_backup.policy.create', 'endpoint_backup_policy', $policy->id, null, ['name' => $policy->name, 'paths' => $paths, 'repository' => $repository, 'target' => $policy->target_type.':'.$policy->target_id], $actor->id);

        return $policy;
    }

    /**
     * A restic repository is a backend address (s3:, sftp:, rest:, b2:, azure:, gs:, swift:, rclone:), a network share (\\server\share)
     * or a folder path (D:\Backups or /srv/backups). Free text such as "not a repo" was accepted before (GUI test).
     */
    public static function looksLikeRepository(string $repository): bool
    {
        if ($repository === '' || preg_match('/[\r\n\0"<>|*?]/', $repository) === 1) {
            return false;
        }
        if (preg_match('~^(?:s3|b2|azure|gs|swift|rest|rclone|sftp):\S+$~i', $repository) === 1) {
            return true;
        }

        // A share or a folder: spaces are allowed inside a name, but it must start like a path.
        return preg_match('~^(?:\\\\\\\\[^\\\\/]+[\\\\/].+|[A-Za-z]:[\\\\/].+|/[^\s].*)$~', $repository) === 1;
    }

    /** Folders the agent will back up must be user-data folders on a fixed drive; the agent re-checks this independently. */
    public static function pathProblem(string $p): ?string
    {
        $p = trim($p);
        if (preg_match('~^[A-Za-z]:[\\\\/].+~', $p) !== 1) {
            return 'must be an absolute path such as D:\\Data or C:\\Users\\Public\\Persistent.';
        }
        if (str_contains($p, '..') || preg_match('/[*?"<>|\0]/', $p) === 1) {
            return 'contains characters that are not allowed.';
        }
        $n = strtolower(str_replace('/', '\\', rtrim($p, '\\')));
        foreach (['c:\\windows', 'c:\\program files', 'c:\\program files (x86)', 'c:\\programdata\\dms', 'c:\\$recycle.bin', 'c:\\system volume information', 'c:\\dmsrecovery', 'c:\\dmsnative'] as $deny) {
            if ($n === $deny || str_starts_with($n, $deny.'\\')) {
                return 'is a system or DMS folder; back up user data only.';
            }
        }
        if (preg_match('~^[a-z]:$~', $n) === 1) {
            return 'is a whole drive; name the data folders.';
        }

        return null;
    }

    /**
     * Queues one action for one device. Without a device key a key-exchange (init) job is queued first and the requested action is not (call again after it ran).
     *
     * @param  array<string,mixed>  $extra  snapshots: none; restore: snapshot_id, include (optional path inside the snapshot)
     */
    public function queue(Device $device, ?EndpointBackupPolicy $policy, string $action, array $extra, ?User $actor): EndpointBackupRun
    {
        if (! in_array($action, ['init', 'run', 'snapshots', 'restore'], true)) {
            throw new InvalidArgumentException('Unknown action.');
        }
        $key = DeviceBackupKey::query()->where('device_id', $device->id)->first();
        if ($action !== 'init' && ! $key) {
            $action = 'init';
        }
        $payload = ['action' => $action];
        if ($action !== 'init') {
            if (! $policy) {
                throw new InvalidArgumentException('A backup policy is required.');
            }
            $payload += [
                'policy_id' => $policy->id, 'repository' => $policy->repository, 'restic_path' => $policy->restic_path, 'restic_sha256' => $policy->restic_sha256,
                'paths' => $policy->paths, 'excludes' => (array) $policy->excludes, 'keep_last' => $policy->keep_last, 'key_id' => $key->key_id,
                'sealed_credentials' => $this->seal(json_encode((array) $policy->credentials, JSON_UNESCAPED_SLASHES), $key, $device->id),
            ];
            if ($action === 'restore') {
                $snapshot = (string) ($extra['snapshot_id'] ?? '');
                if (preg_match('/^[0-9a-f]{8,64}$/', $snapshot) !== 1) {
                    throw new InvalidArgumentException('Give a snapshot id (hexadecimal).');
                }
                $include = trim((string) ($extra['include'] ?? ''));
                if ($include !== '' && (str_contains($include, '..') || preg_match('~^[A-Za-z]:[\\\\/]~', $include) !== 1)) {
                    throw new InvalidArgumentException('The file or folder to restore must be an absolute path inside the snapshot.');
                }
                $payload += ['snapshot_id' => $snapshot, 'include' => $include !== '' ? $include : null, 'restore_root' => $policy->restore_root];
            }
        }

        return DB::transaction(function () use ($device, $policy, $action, $payload, $actor): EndpointBackupRun {
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(), 'job_type' => self::JOB_TYPE, 'status' => 'queued', 'priority' => 80, 'payload' => $payload, 'target_type' => 'device', 'target_id' => $device->id,
                'created_by' => $actor?->id, 'expires_at' => now()->addHours($action === 'run' ? 12 : 2),
            ]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
            $run = EndpointBackupRun::query()->create(['tenant_id' => $device->tenant_id, 'policy_id' => $policy?->id, 'device_id' => $device->id, 'job_id' => $job->id, 'action' => $action, 'status' => 'queued', 'requested_by' => $actor?->id]);
            $this->audit->log('endpoint_backup.'.$action, 'device', $device->id, null, ['job_id' => $job->id, 'policy' => $policy?->name], $actor?->id);

            return $run;
        });
    }

    /** Queues a backup for every enabled policy's devices that are due. @return int jobs queued */
    public function tick(): int
    {
        $queued = 0;
        foreach (EndpointBackupPolicy::query()->where('enabled', true)->get() as $policy) {
            $deviceIds = $policy->target_type === 'device' ? [$policy->target_id]
                : DB::table('device_group_memberships')->where('device_group_id', $policy->target_id)->pluck('device_id')->all();
            foreach (Device::query()->whereIn('id', $deviceIds)->get() as $device) {
                $base = EndpointBackupRun::query()->where('device_id', $device->id)->where('policy_id', $policy->id);
                // Something already waiting for this PC (a key exchange or a run)? Do not stack another one.
                if ((clone $base)->whereIn('action', ['init', 'run'])->where('status', 'queued')->where('created_at', '>', now()->subHours(12))->exists()) {
                    continue;
                }
                $last = (clone $base)->where('action', 'run')->orderByDesc('created_at')->first();
                if ($last && $last->status !== 'failed' && $last->created_at->gt(now()->subHours($policy->interval_hours))) {
                    continue;
                }
                if ($last && $last->status === 'failed' && $last->created_at->gt(now()->subHour())) {
                    continue; // a failed run is retried after an hour, not every minute
                }
                $this->queue($device, $policy, 'run', [], null);
                $queued++;
            }
        }

        return $queued;
    }

    /** Stores what the agent reported. Called from the JobRun hook; never throws into the agent's upload. */
    public function ingest(JobRun $run, DmsJob $job): void
    {
        $record = EndpointBackupRun::query()->withoutGlobalScopes()->where('job_id', $job->id)->first();
        if (! $record) {
            return;
        }
        $result = is_array($run->result_payload) ? $run->result_payload : [];
        $ok = $run->status === 'success';
        if ($ok && $record->action === 'init') {
            $pub = (string) ($result['public_key'] ?? '');
            $kid = (string) ($result['key_id'] ?? '');
            if ($pub === '' || preg_match('/^[0-9a-f]{8,32}$/', $kid) !== 1 || self::publicKeyPem($pub) === null) {
                $ok = false;
                $result = ['error' => 'E_BAD_KEY', 'message' => 'The computer sent no usable key.'];
            } else {
                DeviceBackupKey::query()->withoutGlobalScopes()->updateOrCreate(['device_id' => $record->device_id], ['tenant_id' => $record->tenant_id, 'key_id' => $kid, 'public_key_b64' => $pub]);
                $this->audit->log('endpoint_backup.key_registered', 'device', $record->device_id, null, ['key_id' => $kid], null, $record->device_id);
            }
        }
        $record->forceFill([
            'status' => $ok ? 'success' : 'failed', 'finished_at' => now(),
            'result' => array_diff_key($result, ['sealed' => true, 'log' => true]),
            'error' => $ok ? null : mb_substr((string) ($result['message'] ?? $result['error'] ?? $run->last_error ?? 'The computer reported a failure.'), 0, 500),
        ])->save();
        // The sealed credentials are of no further use once the job has run: remove them from the stored job.
        $payload = is_array($job->payload) ? $job->payload : [];
        if (isset($payload['sealed_credentials'])) {
            $payload['sealed_credentials'] = '[removed]';
            $job->forceFill(['payload' => $payload])->save();
        }
        $this->audit->log('endpoint_backup.'.$record->action.'.result', 'device', $record->device_id, null, ['ok' => $ok, 'job_id' => $job->id], null, $record->device_id);
    }

    /** "v1.<kid>.<b64u ephemeral SPKI>.<b64u nonce>.<b64u ct>.<b64u tag>", AAD = "dms-backup-v1|kid|device id|restic". */
    public function seal(string $plaintext, DeviceBackupKey $key, string $deviceId): string
    {
        return self::sealTo($plaintext, $key, $deviceId, self::SCHEME, 'restic');
    }

    /**
     * The one sealing construction for everything the server sends to a PC's own key (backup credentials, the BIOS password): only the scheme
     * name and the purpose differ, and both are bound into the key and the authenticated data, so a blob made for one use never opens for another.
     */
    public static function sealTo(string $plaintext, DeviceBackupKey $key, string $deviceId, string $scheme, string $purpose): string
    {
        $devicePem = self::publicKeyPem($key->public_key_b64) ?? throw new RuntimeException('The device key is not valid.');
        $ephemeral = OpenSslKeys::generateEc();
        $z = openssl_pkey_derive($devicePem, $ephemeral, 32);
        if ($z === false) {
            throw new RuntimeException('The key agreement failed.');
        }
        $info = $scheme.'|'.$key->key_id.'|'.strtolower($deviceId).'|'.$purpose;
        $aes = hash_hkdf('sha256', $z, 32, $info, '');
        $nonce = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plaintext, 'aes-256-gcm', $aes, OPENSSL_RAW_DATA, $nonce, $tag, $info, 16);
        $b = fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return implode('.', ['v1', $key->key_id, $b(OpenSslKeys::pemToDer(OpenSslKeys::publicPem($ephemeral))), $b($nonce), $b((string) $ct), $b($tag)]);
    }

    public static function publicKeyPem(string $b64): ?string
    {
        $der = base64_decode($b64, true);
        if ($der === false || $der === '') {
            return null;
        }
        $pem = OpenSslKeys::derToPem($der);
        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            return null;
        }
        $d = openssl_pkey_get_details($key);

        return ($d['type'] ?? null) === OPENSSL_KEYTYPE_EC && ($d['bits'] ?? 0) === 256 ? $pem : null;
    }

    /** @return list<string> */
    private function lines(mixed $v): array
    {
        $items = is_array($v) ? $v : preg_split('/\r\n|\r|\n/', (string) $v);

        return array_values(array_unique(array_filter(array_map('trim', (array) $items), fn ($x) => $x !== '')));
    }
}

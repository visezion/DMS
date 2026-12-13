<?php

namespace App\Http\Controllers\Web\Backup;

use App\Http\Controllers\Controller;
use App\Integrations\ConnectorRegistry;
use App\Models\Backup\BackupRun;
use App\Models\Backup\DeviceBackupKey;
use App\Models\Backup\EndpointBackupPolicy;
use App\Models\Backup\EndpointBackupRun;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Backup\BackupCrypto;
use App\Services\Backup\BackupService;
use App\Services\Backup\BackupSettings;
use App\Services\Backup\BackupVerifier;
use App\Services\Backup\EndpointBackupService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Backups page: server self-backup status, settings, key setup, verification, restore drills, download, and endpoint file backup.
 * The page can run a backup, verify and drill; it can NOT restore: restoring the live system is `dmsctl restore` on the host.
 * Server backups are platform-level: in multi-tenant mode only platform users (no organisation) may open them.
 */
class BackupAdminController extends Controller
{
    public function __construct(
        private readonly BackupSettings $settings,
        private readonly BackupService $backups,
        private readonly BackupVerifier $verifier,
        private readonly AuditLogger $audit,
        private readonly EndpointBackupService $endpoint,
    ) {
    }

    public function index(Request $request, ConnectorRegistry $registry): View
    {
        $user = $this->viewer($request);
        $cfg = $this->settings->all();
        $runs = BackupRun::query()->orderByDesc('created_at')->limit(30)->get();
        $last = BackupRun::query()->where('status', 'success')->orderByDesc('finished_at')->first();
        $targets = ConnectorInstance::query()->withoutGlobalScopes()->whereNull('tenant_id')->orWhere('tenant_id', app(\App\Support\TenantContext::class)->tenantId())->get()
            ->filter(fn ($i) => $registry->has((string) $i->connector) && $registry->manifest($i->connector)->can('backup_target'));

        return view('admin.backups.index', [
            'cfg' => $cfg, 'runs' => $runs, 'last' => $last, 'stale' => $this->backups->isStale(), 'targets' => $targets,
            'ageAvailable' => $this->backups->ageBinary() !== null, 'keyId' => (string) $cfg['key_id'],
            'can' => ['manage' => $user->hasPermission('backup.manage'), 'download' => $user->hasPermission('platform.admin')],
        ]);
    }

    /** Endpoint file backup (restic): policies, per-device keys, results. Tenant data, so it needs an organisation context. */
    public function endpoints(Request $request): View
    {
        $this->endpointManager($request);

        return view('admin.backups.endpoints', [
            'policies' => EndpointBackupPolicy::query()->orderBy('name')->get(),
            'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'devices' => Device::query()->orderBy('hostname')->limit(300)->get(['id', 'hostname']),
            'epRuns' => EndpointBackupRun::query()->orderByDesc('created_at')->limit(20)->get(),
            'epKeys' => DeviceBackupKey::query()->pluck('key_id', 'device_id'),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'], 'frequency' => ['required', 'in:hourly,daily,weekly'], 'time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'weekday' => ['nullable', 'integer', 'between:0,6'], 'keep_last' => ['required', 'integer', 'between:1,365'], 'keep_days' => ['required', 'integer', 'between:1,3650'],
            'include_env' => ['nullable', 'boolean'], 'include_artifacts' => ['nullable', 'boolean'], 'inline_drill' => ['nullable', 'boolean'],
            'destinations' => ['nullable', 'array'], 'destinations.*' => ['string', 'max:64'],
        ]);
        $before = $this->settings->all();
        if (! empty($data['enabled']) && (string) $before['recipient'] === '') {
            return back()->withErrors(['backup' => 'Set the backup encryption key first: backups are never written unencrypted.']);
        }
        $values = [
            'enabled' => (bool) ($data['enabled'] ?? false), 'frequency' => $data['frequency'], 'time' => $data['time'], 'weekday' => (int) ($data['weekday'] ?? 0),
            'keep_last' => (int) $data['keep_last'], 'keep_days' => (int) $data['keep_days'], 'include_env' => (bool) ($data['include_env'] ?? false),
            'include_artifacts' => (bool) ($data['include_artifacts'] ?? false), 'inline_drill' => (bool) ($data['inline_drill'] ?? false), 'destinations' => array_values($data['destinations'] ?? []),
        ];
        $this->settings->set($values, $user->id);
        $this->audit->log('backup.settings', 'backup', 'settings', array_diff_key($before, ['recipient' => 1]), $values, $user->id);

        return back()->with('status', 'Backup settings saved.');
    }

    /** Sets the PUBLIC recipient. Either paste one (dmsr1:... or age1...) or give a passphrase, from which only the public half is derived and kept. */
    public function updateKey(Request $request): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate(['recipient' => ['nullable', 'string', 'max:300'], 'passphrase' => ['nullable', 'string', 'max:300'], 'passphrase_confirmation' => ['nullable', 'same:passphrase']]);
        try {
            if (trim((string) ($data['passphrase'] ?? '')) !== '') {
                $r = BackupCrypto::recipientFromPassphrase((string) $data['passphrase']);
                $recipient = $r['recipient'];
                $keyId = $r['key_id'];
            } else {
                $recipient = trim((string) ($data['recipient'] ?? ''));
                if (str_starts_with($recipient, 'age1')) {
                    if ($this->backups->ageBinary() === null) {
                        throw new \RuntimeException('The age program is not installed on this server, so an age recipient cannot be used. Use a passphrase or a dmsr1 recipient (php artisan dms:backup keygen).');
                    }
                    $keyId = substr(hash('sha256', $recipient), 0, 16);
                } else {
                    $keyId = BackupCrypto::keyId(BackupCrypto::parseRecipient($recipient)['pk']);
                }
            }
        } catch (Throwable $e) {
            return back()->withErrors(['backup_key' => $e->getMessage()]);
        }
        $old = (string) $this->settings->get('key_id');
        $this->settings->set(['recipient' => $recipient, 'key_id' => $keyId], $user->id);
        $this->audit->log('backup.key.set', 'backup', 'key', ['key_id' => $old], ['key_id' => $keyId], $user->id);

        return back()->with('status', 'Encryption key set. The server keeps only the public half. Older backups can only be opened with the key they were made with.');
    }

    public function run(Request $request): RedirectResponse
    {
        $user = $this->manager($request);
        if (trim((string) $this->settings->get('recipient')) === '') {
            return back()->withErrors(['backup' => 'Set a backup passphrase first (Encryption key below): backups are never written unencrypted.']);
        }
        try {
            $run = $this->backups->run('manual', $user->id);
        } catch (Throwable $e) {
            return back()->withErrors(['backup' => $e->getMessage()]);
        }

        // The file name and the reason are data: they are shown apart from the sentence so the sentence can be translated.
        return $run->status === 'success'
            ? back()->with('status', 'Backup created.')->with('status_detail', (string) $run->file_name)
            : back()->withErrors(['backup' => 'Backup failed.'])->with('backup_reason', (string) $run->error);
    }

    public function verify(Request $request, string $id): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate(['secret' => ['nullable', 'string', 'max:400']]);
        $r = $this->verifier->verify(BackupRun::query()->findOrFail($id), $data['secret'] ?? null, $user->id);

        return $r['ok']
            ? back()->with('status', 'Backup verified.')->with('status_detail', $r['detail'])
            : back()->withErrors(['backup' => 'Verification failed. The reason is in the list below.']);
    }

    public function drill(Request $request, string $id): RedirectResponse
    {
        $user = $this->manager($request);
        $data = $request->validate(['secret' => ['required', 'string', 'max:400']]);
        $r = $this->verifier->drill(BackupRun::query()->findOrFail($id), $data['secret'], $user->id);

        return $r['ok'] ? back()->with('status', 'Restore drill passed ('.count($r['checks']).' checks, '.$r['seconds'].' s).') : back()->withErrors(['backup' => 'Restore drill FAILED. See the report in the table.']);
    }

    /** Downloads the ENCRYPTED archive (it is useless without the administrator's key). Platform admin, password re-entered, audited. */
    public function download(Request $request, string $id): BinaryFileResponse|RedirectResponse
    {
        $user = $this->viewer($request);
        abort_unless($user->hasPermission('platform.admin'), 403, 'Forbidden');
        $data = $request->validate(['confirm_password' => ['required', 'string', 'max:255']]);
        if (! Hash::check((string) $data['confirm_password'], (string) $user->password)) {
            $this->audit->log('backup.download.denied', 'backup_run', $id, null, ['reason' => 'password_confirmation_failed'], $user->id);

            return back()->withErrors(['backup' => 'Password confirmation failed.']);
        }
        $run = BackupRun::query()->where('status', 'success')->where('pruned', false)->findOrFail($id);
        $path = $this->verifier->path($run);
        abort_unless(is_file($path), 404);
        $this->audit->log('backup.download', 'backup_run', $run->id, null, ['file' => $run->file_name, 'sha256' => $run->sha256], $user->id);

        return response()->download($path, basename($path), ['Content-Type' => 'application/octet-stream', 'X-Content-SHA256' => (string) $run->sha256]);
    }

    // ------------------------------------------------------------------------------------------------ endpoint backup

    public function storePolicy(Request $request): RedirectResponse
    {
        $user = $this->endpointManager($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'], 'target_type' => ['required', 'in:group,device'], 'target_id' => ['required', 'uuid'],
            'paths' => ['required', 'string', 'max:4000'], 'excludes' => ['nullable', 'string', 'max:2000'], 'interval_hours' => ['required', 'integer', 'between:1,720'], 'keep_last' => ['required', 'integer', 'between:1,365'],
            'repository' => ['required', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! EndpointBackupService::looksLikeRepository(trim((string) $value))) {
                    $fail('DMS cannot use this restic repository. Start it with s3:, b2:, azure:, gs:, swift:, rest:, rclone: or sftp:, or give a network share or a folder path.');
                }
            }], 'restic_path' => ['required', 'string', 'max:500'], 'restic_sha256' => ['required', 'string', 'size:64'], 'restore_root' => ['nullable', 'string', 'max:300'],
            'env_names' => ['nullable', 'array'], 'env_names.*' => ['nullable', 'string', 'max:60'], 'env_values' => ['nullable', 'array'], 'env_values.*' => ['nullable', 'string', 'max:500'],
        ], [], ['env_names.*' => 'storage credential name', 'env_values.*' => 'storage credential value', 'restic_sha256' => 'SHA-256 of that restic.exe', 'restic_path' => 'path of restic.exe', 'interval_hours' => 'every (hours)', 'keep_last' => 'keep snapshots', 'paths' => 'folders to back up', 'target_id' => 'applies to']);
        $env = [];
        foreach (($data['env_names'] ?? []) as $i => $name) {
            $name = trim((string) $name);
            if ($name !== '') {
                $env[strtoupper($name)] = (string) (($data['env_values'] ?? [])[$i] ?? '');
            }
        }
        try {
            $this->endpoint->createPolicy($data, $env, $user);
        } catch (\InvalidArgumentException $e) {
            // A folder problem is flashed as path + problem so the page shows the path as typed next to a translated sentence
            // (one line; the layout would repeat it as a second line if it were in the error bag).
            if (preg_match("/^Folder '(.+)': (.+)$/s", $e->getMessage(), $folder) === 1) {
                return back()->with('folder_error', [$folder[1], $folder[2]])->withInput($request->except(['env_values']));
            }

            return back()->withErrors(['endpoint' => $e->getMessage()])->withInput($request->except(['env_values']));
        }

        return back()->with('status', 'Endpoint backup policy created. Each computer first creates its own key, then backups start.');
    }

    public function deletePolicy(Request $request, string $id): RedirectResponse
    {
        $user = $this->endpointManager($request);
        $policy = EndpointBackupPolicy::query()->findOrFail($id);
        $this->audit->log('endpoint_backup.policy.delete', 'endpoint_backup_policy', $policy->id, ['name' => $policy->name], null, $user->id);
        $policy->delete();

        return back()->with('status', 'Policy deleted. Existing snapshots stay in the repository.');
    }

    public function endpointAction(Request $request, string $id): RedirectResponse
    {
        $user = $this->endpointManager($request);
        $data = $request->validate(['device_id' => ['required', 'uuid'], 'action' => ['required', 'in:run,snapshots,restore'], 'snapshot_id' => ['nullable', 'string', 'max:64'], 'include' => ['nullable', 'string', 'max:500']]);
        $policy = EndpointBackupPolicy::query()->findOrFail($id);
        $device = Device::query()->findOrFail($data['device_id']);
        try {
            $run = $this->endpoint->queue($device, $policy, $data['action'], ['snapshot_id' => $data['snapshot_id'] ?? '', 'include' => $data['include'] ?? ''], $user);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['endpoint' => $e->getMessage()]);
        }

        return back()->with('status', $run->action === 'init' && $data['action'] !== 'init'
            ? 'This computer has no backup key yet: a key exchange was queued. Repeat the action after it finished.'
            : 'Queued: '.$run->action.' on '.$device->hostname.'.');
    }

    private function viewer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && (bool) $user->is_active && ($user->hasPermission('backup.view') || $user->hasPermission('backup.manage')), 403, 'Forbidden');
        abort_if(! config('dms.standalone_mode', true) && ! empty($user->tenant_id), 403, 'Server backups are managed by the platform operator.');

        return $user;
    }

    private function manager(Request $request): User
    {
        $user = $this->viewer($request);
        abort_unless($user->hasPermission('backup.manage'), 403, 'Forbidden');

        return $user;
    }

    private function endpointManager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && (bool) $user->is_active && $user->hasPermission('endpoint_backup.manage'), 403, 'Forbidden');

        return $user;
    }
}

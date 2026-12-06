<?php

namespace App\Services\Identity\Logon;

use App\Models\Device;
use App\Models\Identity\IdentityLogonPackage;
use App\Models\JobRun;
use App\Models\DmsJob;
use App\Services\AuditLogger;
use App\Services\Identity\DirectoryException;
use App\Services\Identity\IdentityJobs;
use App\Services\Packages\PackagePayloadBuilder;
use App\Services\Pki\PkiService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The four Windows sign-in agent job types (contract section 5). They are sent through the existing signed command pipeline (the same
 * DmsJob + JobRun path as the local-admin jobs, signed when the agent fetches them) and are created only here, for a person with
 * identity.logon.manage. The configure payload is built from the settings and points at the DMS server's own identity service.
 */
class LogonJobService
{
    public const STORAGE_DIR = 'identity-logon-packages';
    public const MAX_PACKAGE_BYTES = 314572800;

    public function __construct(
        private readonly IdentityJobs $jobs,
        private readonly LogonSettings $settings,
        private readonly LogonServiceManager $service,
        private readonly PkiService $pki,
        private readonly AuditLogger $audit,
    ) {
    }

    // ---- packages -------------------------------------------------------------------------------------

    public function storePackage(UploadedFile $file, string $version, ?string $signature, ?int $actorId): IdentityLogonPackage
    {
        $version = trim($version);
        if (preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/', $version) !== 1) {
            throw new DirectoryException('Give the package version, for example 1.0.0.');
        }
        if ($file->getSize() > self::MAX_PACKAGE_BYTES) {
            throw new DirectoryException('The package is larger than 300 MB.');
        }
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['zip', 'msi'], true)) {
            throw new DirectoryException('Upload the package as a .zip or .msi file.');
        }
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)).'.'.$ext;
        $relative = $file->storeAs(self::STORAGE_DIR, Str::orderedUuid().'_'.$safe, 'local');
        if (! is_string($relative) || $relative === '') {
            throw new DirectoryException('The package could not be stored.');
        }
        $absolute = Storage::disk('local')->path($relative);
        $package = IdentityLogonPackage::query()->create([
            'version' => $version, 'file_name' => $safe, 'artifact_path' => $relative, 'sha256' => strtolower((string) hash_file('sha256', $absolute)),
            'size_bytes' => (int) filesize($absolute), 'signature' => $signature !== null && trim($signature) !== '' ? mb_substr(trim($signature), 0, 4000) : null,
            'status' => 'active', 'created_by' => $actorId,
        ]);
        $this->audit->log('identity.logon.package.uploaded', 'identity_logon_package', $package->id, null, ['version' => $version, 'sha256' => $package->sha256, 'size_bytes' => $package->size_bytes], $actorId);

        return $package;
    }

    public function activePackage(): ?IdentityLogonPackage
    {
        return IdentityLogonPackage::query()->where('status', 'active')->orderByDesc('created_at')->first();
    }

    // ---- payloads -------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    public function installPayload(IdentityLogonPackage $package, string $publicBaseUrl, int $ttlMinutes = 120): array
    {
        $this->assertPublicBase($publicBaseUrl);
        if (! Storage::disk('local')->exists($package->artifact_path)) {
            throw new DirectoryException('The package file is missing from storage; upload it again.');
        }
        $path = URL::temporarySignedRoute('identity.logon.package.download', now()->addMinutes(max(5, $ttlMinutes)), ['packageId' => $package->id], absolute: false);
        $payload = ['version' => $package->version, 'package_url' => rtrim($publicBaseUrl, '/').$path, 'sha256' => strtolower($package->sha256), 'size_bytes' => (int) $package->size_bytes];
        if ($package->signature) {
            $payload['signature'] = $package->signature;
        }

        return $payload;
    }

    /** @return array<string,mixed> */
    public function configurePayload(string $publicBaseUrl): array
    {
        $this->assertPublicBase($publicBaseUrl);
        $s = $this->settings->all();
        $config = $this->service->configForService();
        $samba = (array) ($config['samba'] ?? []);
        $host = (string) parse_url($publicBaseUrl, PHP_URL_HOST);
        $issuing = $this->pki->issuingCa()?->certificate_pem;
        if ($issuing === null) {
            throw new DirectoryException('Set up the internal certificate authority first (Settings, Certificates and trust): the sign-in service uses a DMS certificate.');
        }
        // The logon service trusts only these certificates (custom root trust), so the chain must end at a self-signed root:
        // with the issuing CA alone every handshake fails and sign-in silently falls back to the native Windows check.
        $root = $this->pki->rootPem();
        $ca = trim($issuing)."\n".($root !== null && trim($root) !== trim($issuing) ? trim($root)."\n" : '');

        return [
            'bridges' => ['https://'.(str_contains($host, ':') ? '['.$host.']' : $host).':'.(int) $s['service_port']],
            'bridge_ca_pem' => $ca,
            'bridge_timeout_ms' => (int) $s['bridge_timeout_ms'],
            // Compatibility: logon services older than this setting only know native|deny and map EVERY other value to native, and old
            // agents refuse unknown values. So the legacy key never carries offline_grace (it says deny there: strict on old software), and
            // the real choice travels in sign_in_availability, which new services read first and old software ignores.
            'on_bridge_unavailable' => $this->settings->availabilityMode() === 'offline_grace' ? 'deny' : $this->settings->availabilityMode(),
            'sign_in_availability' => $this->settings->availabilityMode(),
            'offline_grace_hours' => $this->settings->offlineGraceHours(),
            'tile_label' => (string) $s['tile_label'],
            'tile_help' => (string) $s['tile_help'],
            'netbios_domain' => (string) ($samba['netbios_domain'] ?? ''),
            'realm' => (string) ($samba['realm'] ?? ''),
            'university_only' => (bool) ($s['university_only'] ?? false),
        ];
    }

    private function assertPublicBase(string $url): void
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || PackagePayloadBuilder::isLocalOnlyHost($url)) {
            throw new DirectoryException('Computers cannot reach localhost or 127.0.0.1. Enter the address of this DMS server that the computers use, for example https://dms.school.example.');
        }
    }

    // ---- queueing -------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $params  install: package_id; uninstall: reason
     */
    public function queue(Device $device, string $type, array $params, string $publicBaseUrl, ?int $actorId): DmsJob
    {
        if ($type === IdentityJobs::LOGON_INSTALL && self::domainJoinedOf($device) === false) {
            throw new DirectoryException($device->hostname.' is not joined to the domain. The University sign-in tile signs users in to the domain, so join this computer to the domain first, then install it.');
        }
        $payload = match ($type) {
            IdentityJobs::LOGON_INSTALL => $this->installPayload(
                IdentityLogonPackage::query()->find((string) ($params['package_id'] ?? '')) ?? $this->activePackage()
                    ?? throw new DirectoryException('Upload a Windows sign-in package first.'),
                $publicBaseUrl
            ),
            IdentityJobs::LOGON_CONFIGURE => $this->configurePayload($publicBaseUrl),
            IdentityJobs::LOGON_UNINSTALL => ['reason' => mb_substr(trim((string) ($params['reason'] ?? '')), 0, 200) ?: 'removed by administrator'],
            IdentityJobs::LOGON_STATUS => (object) [],
            default => throw new DirectoryException('Unknown Windows sign-in action.'),
        };
        $job = $this->jobs->queue($device->id, $type, (array) $payload, $actorId, 120, 85);
        // The payload carries no secret (the PEM is a public certificate, the package link is time-limited and signed).
        $this->audit->log('identity.logon.job.queued', 'device', $device->id, null, ['job_type' => $type, 'job_id' => $job->id], $actorId);

        return $job;
    }

    /** Stores the identity_logon health an agent reports in a job result (status / install / configure). Never throws into the upload. */
    public function ingestResult(JobRun $run, DmsJob $job): void
    {
        $result = is_array($run->result_payload) ? $run->result_payload : [];
        $health = is_array($result['identity_logon'] ?? null) ? $result['identity_logon'] : (array_key_exists('installed', $result) ? $result : null);
        if ($health === null) {
            return;
        }
        $device = Device::query()->withoutGlobalScopes()->find($run->device_id);
        if (! $device) {
            return;
        }
        $tags = is_array($device->tags) ? $device->tags : [];
        $tags['identity_logon'] = $health + ['reported_at' => now()->toIso8601String()];
        $device->forceFill(['tags' => $tags])->save();
    }

    /** Whether the agent reported the computer as domain-joined; null when it has not said (no inventory yet), which does not block. */
    public static function domainJoinedOf(Device $device): ?bool
    {
        $tags = is_array($device->tags) ? $device->tags : [];
        $joined = $tags['inventory']['device_identity']['domain_joined'] ?? $tags['device_identity']['domain_joined'] ?? null;

        return is_bool($joined) ? $joined : null;
    }

    /**
     * The identity_logon health object of a device: from the job result store, or from the inventory the agent sends (tolerant of absence).
     *
     * @return array<string,mixed>|null
     */
    public static function healthOf(Device $device): ?array
    {
        $tags = is_array($device->tags) ? $device->tags : [];
        $fromInventory = is_array($tags['inventory']['identity_logon'] ?? null) ? $tags['inventory']['identity_logon'] : null;
        $fromJob = is_array($tags['identity_logon'] ?? null) ? $tags['identity_logon'] : null;
        $invAt = (string) ($tags['inventory_updated_at'] ?? '');
        if ($fromInventory && $fromJob) {
            return ((string) ($fromJob['reported_at'] ?? '')) > $invAt ? $fromJob : $fromInventory;
        }

        return $fromInventory ?? $fromJob;
    }
}

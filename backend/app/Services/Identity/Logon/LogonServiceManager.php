<?php

namespace App\Services\Identity\Logon;

use App\Integrations\Connectors\SambaAdConnector;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\Identity\IdentityLogonService;
use App\Models\PkiCertificate;
use App\Services\AuditLogger;
use App\Services\Integrations\ConnectorManager;
use App\Services\Pki\PkiService;
use App\Support\Tenancy;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The built-in DMS Authentication Service (contract section 0): it runs on the DMS server host and reaches this backend only over
 * loopback with a local service token. Enabling creates the service row and a token; the plain token is written once to a
 * restricted file on the server (storage/app/identity/service[-tenant].token) and only its SHA-256 is stored in the database.
 * The configuration the service pulls includes the directory account secrets, decrypted from Integrations; they are never
 * logged, audited, shown or returned anywhere else.
 */
class LogonServiceManager
{
    public const TOKEN_PREFIX = 'dmsls_';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LogonSettings $settings,
        private readonly PkiService $pki,
        private readonly ConnectorManager $connectors,
    ) {
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function current(): ?IdentityLogonService
    {
        return IdentityLogonService::query()->orderBy('created_at')->first();
    }

    public function enabled(): bool
    {
        return $this->current()?->status === IdentityLogonService::ENABLED;
    }

    /** Where the plain token of the current organisation is written. */
    public function tokenPath(?string $tenantId = null): string
    {
        $tenantId ??= Tenancy::currentId();
        $name = TenantContext::standalone() || ! $tenantId ? 'service.token' : 'service-'.preg_replace('/[^A-Za-z0-9-]/', '', $tenantId).'.token';

        $dir = (string) (config('dms.identity_token_dir') ?: storage_path('app'.DIRECTORY_SEPARATOR.'identity'));

        return rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$name;
    }

    /** Enables the service and creates its token when there is none. */
    public function enable(?int $actorId): IdentityLogonService
    {
        $service = $this->current() ?? IdentityLogonService::query()->create(['status' => IdentityLogonService::DISABLED]);
        $wasEnabled = $service->status === IdentityLogonService::ENABLED;
        if (! $wasEnabled || $service->token_hash === null || ! is_file($this->tokenPath())) {
            $this->rotate($service, $actorId, false);
            $service->refresh();
        }
        if (! $wasEnabled) {
            $service->forceFill(['status' => IdentityLogonService::ENABLED, 'updated_by' => $actorId])->save();
            $this->audit->log('identity.logon.service.enabled', 'identity_logon_service', $service->id, ['status' => 'disabled'], ['status' => 'enabled'], $actorId);
        }

        return $service;
    }

    public function disable(?int $actorId): void
    {
        $service = $this->current();
        if (! $service || $service->status === IdentityLogonService::DISABLED) {
            return;
        }
        $service->forceFill(['status' => IdentityLogonService::DISABLED, 'token_hash' => null, 'updated_by' => $actorId])->save();
        $path = $this->tokenPath();
        if (is_file($path)) {
            @unlink($path);
        }
        $this->audit->log('identity.logon.service.disabled', 'identity_logon_service', $service->id, ['status' => 'enabled'], ['status' => 'disabled'], $actorId);
    }

    /** Creates a new token (the old one stops working at once) and writes it to the token file. The token itself is never returned. */
    public function rotate(IdentityLogonService $service, ?int $actorId, bool $audit = true): void
    {
        $token = self::TOKEN_PREFIX.Str::random(64);
        $path = $this->tokenPath();
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        // The file must never exist with wider rights than 0600, not even for an instant: create it restricted, then write.
        $oldUmask = umask(0077);
        try {
            file_put_contents($path, $token."\n");
        } finally {
            umask($oldUmask);
        }
        @chmod($path, 0600);
        $service->forceFill(['token_hash' => self::hash($token), 'token_rotated_at' => now(), 'updated_by' => $actorId])->save();
        unset($token);
        if ($audit) {
            $this->audit->log('identity.logon.service.token_rotated', 'identity_logon_service', $service->id, null, ['token_file' => basename($path)], $actorId);
        }
    }

    /** Finds the enabled service of a bearer token (platform lookup; the caller then sets that organisation's context). */
    public function authenticate(string $token): ?IdentityLogonService
    {
        if (! str_starts_with($token, self::TOKEN_PREFIX) || strlen($token) > 128) {
            return null;
        }

        return Tenancy::runAsPlatform(fn () => IdentityLogonService::query()
            ->where('token_hash', self::hash($token))->where('status', IdentityLogonService::ENABLED)->first());
    }

    public function touch(IdentityLogonService $service): void
    {
        if ($service->last_seen_at === null || $service->last_seen_at->lt(now()->subSeconds(30))) {
            IdentityLogonService::query()->where('id', $service->id)->update(['last_seen_at' => now()]);
        }
    }

    /** @param array<string,mixed> $health */
    public function recordHealth(IdentityLogonService $service, array $health, ?string $version): void
    {
        IdentityLogonService::query()->where('id', $service->id)->update([
            'health' => json_encode($health, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'health_at' => now(), 'last_seen_at' => now(),
            'version' => $version !== null ? mb_substr($version, 0, 64) : $service->version,
        ]);
    }

    /**
     * What the service pulls over loopback: every non-secret setting PLUS the directory account secrets. Only the loopback+token
     * middleware may return this; it must never be logged or stored.
     *
     * @return array<string,mixed>
     */
    public function configForService(): array
    {
        $s = $this->settings->all();
        $ldap = $this->instance((string) $s['ldap_connector_id'], 'ldap');
        $samba = $this->instance((string) $s['samba_connector_id'], 'samba_ad');
        $lc = $ldap ? $this->connectors->context($ldap) : null;
        $sc = $samba ? $this->connectors->context($samba) : null;
        $sambaHosts = $sc ? SambaAdConnector::hostList((string) $sc->config('hosts')) : [];
        $writeDc = $sc ? (trim((string) $sc->config('write_dc')) ?: ($sambaHosts[0] ?? '')) : '';
        // The other writable DCs that get the password too (multi-DC alignment): the explicit list, or empty = every DC above except the write DC.
        $alignDcs = $sc ? SambaAdConnector::hostList((string) $sc->config('align_dcs')) : [];
        $policyGroupDn = $sc ? trim((string) $sc->config('password_policy_group_dn')) : '';

        // Field names are exactly what the DMS Authentication Service parses (identity/auth-service RemoteConfig, snake_case).
        $ldapEncryption = $lc ? ((string) ($lc->config('encryption') ?: 'ldaps')) : null;
        $ldapPort = $lc ? ($lc->config('port') !== null ? (int) $lc->config('port') : ($ldapEncryption === 'ldaps' ? 636 : 389)) : null;
        // Samba AD is never plain: an unknown or missing value falls back to LDAPS (the service refuses anything else anyway).
        $sambaEncryption = $sc ? (SambaAdConnector::encryption($sc->config('encryption')) ?? 'ldaps') : null;
        $disabledAttr = $lc ? trim((string) $lc->config('attr_disabled')) : '';
        $mapped = [];
        foreach ((array) $s['attribute_map'] as $ad => $ldapAttr) {
            $key = ['givenname' => 'given_name', 'sn' => 'surname', 'displayname' => 'display_name', 'mail' => 'mail', 'employeeid' => 'employee_id', 'employeenumber' => 'employee_id'][strtolower((string) $ad)] ?? null;
            if ($key !== null) {
                $mapped[$key] = (string) $ldapAttr;
            }
        }

        return [
            'bridge_id' => $this->current()?->id,
            'openldap' => $lc ? array_filter([
                'hosts' => array_values(array_filter([trim((string) $lc->config('host'))])), 'port' => $ldapPort,
                'encryption' => $ldapEncryption,
                'base_dn' => (string) $lc->config('base_dn'), 'username_attribute' => $s['username_attribute'],
                'user_filter' => (string) ($lc->config('user_filter') ?: '(objectClass=inetOrgPerson)'),
                'disabled_attribute' => strtolower($disabledAttr) === 'nsaccountlock' ? 'nsAccountLock' : null,
                'disabled_values' => strtolower($disabledAttr) === 'nsaccountlock' ? ['TRUE'] : null,
                'attribute_map' => $mapped === [] ? null : $mapped,
                'search_dn' => (string) $lc->config('bind_dn'), 'search_password' => (string) $lc->secret('bind_password', ''),
                'ca_pem' => $this->pemFromFile($lc->config('ca_file')),
            ], fn ($v) => $v !== null) : null,
            'samba' => $sc ? array_filter([
                'hosts' => $sambaHosts, 'write_dc' => $writeDc, 'port' => $sc->config('port') !== null ? (int) $sc->config('port') : ($sambaEncryption === 'ldaps' ? 636 : 389),
                'encryption' => $sambaEncryption,
                'realm' => strtoupper((string) $sc->config('realm')), 'netbios_domain' => strtoupper((string) $sc->config('netbios_domain')),
                'base_dn' => (string) $sc->config('base_dn'), 'managed_ou' => (string) $sc->config('managed_ou'),
                'marker_attribute' => (string) ($sc->config('marker_attribute') ?: 'adminDescription'),
                'auto_provision' => (bool) $s['auto_provisioning'],
                'align_other_dcs' => $sc->config('align_other_dcs') === null ? true : filter_var($sc->config('align_other_dcs'), FILTER_VALIDATE_BOOLEAN),
                'align_dcs' => $alignDcs === [] ? null : $alignDcs,
                // empty string is delivered on purpose: it clears a previously delivered group
                'password_policy_group_dn' => $policyGroupDn,
                'reset_dn' => (string) $sc->config('bind_dn'), 'reset_password' => (string) $sc->secret('bind_password', ''),
                'ca_pem' => $this->pemFromFile($sc->config('ca_file')),
            ], fn ($v) => $v !== null) : null,
            'rate_limits' => [
                'per_username_per_minute' => (int) $s['rate_limit_user_per_min'], 'per_device_per_minute' => (int) $s['rate_limit_device_per_min'],
            ],
            'revoked_serials' => $this->revokedSerials(),
            'ca_pem' => $this->pki->issuingCa()?->certificate_pem,
            // not read by the service today, kept for it and for diagnostics
            'policy' => [
                'on_bridge_unavailable' => $this->settings->availabilityMode(), 'offline_grace_hours' => $this->settings->offlineGraceHours(), 'bridge_timeout_ms' => (int) $s['bridge_timeout_ms'], 'service_port' => (int) $s['service_port'],
            ],
        ];
    }

    /** PEM text of a CA file configured on a connector (the service wants the text, not a path), or null. */
    private function pemFromFile(mixed $path): ?string
    {
        $path = is_string($path) ? trim($path) : '';
        if ($path === '' || ! is_file($path) || ! is_readable($path) || filesize($path) > 65536) {
            return null;
        }
        $pem = (string) file_get_contents($path);

        return str_contains($pem, 'BEGIN CERTIFICATE') ? $pem : null;
    }

    /**
     * The "join this computer to the domain" command for the Samba AD connector chosen in the Windows sign-in settings, or null when none is set.
     * Resolving a domain controller given by name is cached for 10 minutes so the page never waits on DNS each time.
     *
     * @return array{domain:string,netbios:string,account:string,dns:list<string>,command:string,check:string}|null
     */
    public function domainJoin(): ?array
    {
        $samba = $this->instance((string) ($this->settings->all()['samba_connector_id'] ?? ''), 'samba_ad');
        if (! $samba) {
            return null;
        }
        $sc = $this->connectors->context($samba);
        $resolve = static fn (string $name): array => Cache::remember('identity.domain-join.dns.'.strtolower($name), 600, static fn () => gethostbynamel($name) ?: []);

        return DomainJoinCommand::build((string) $sc->config('realm'), (string) $sc->config('netbios_domain'), SambaAdConnector::hostList((string) $sc->config('hosts')), $resolve);
    }

    private function instance(string $id, string $connector): ?ConnectorInstance
    {
        if ($id === '') {
            return null;
        }

        return ConnectorInstance::query()->whereKey($id)->where('connector', $connector)->first();
    }

    /** Serials of revoked certificates of this organisation's devices (the service refuses them; CRL/OCSP-less v1). @return list<string> */
    public function revokedSerials(): array
    {
        $revoked = PkiCertificate::query()->where('kind', 'device')->where('status', 'revoked')->whereNotNull('device_id')->get(['serial', 'device_id']);
        if ($revoked->isEmpty()) {
            return [];
        }
        $own = Device::query()->whereIn('id', $revoked->pluck('device_id')->unique()->all())->pluck('id')->flip();

        return $revoked->filter(fn ($c) => isset($own[$c->device_id]))->pluck('serial')->map(fn ($s) => strtolower((string) $s))->unique()->sort()->values()->all();
    }
}

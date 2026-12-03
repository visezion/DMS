<?php

namespace App\Services\Pki;

use App\Models\PkiCertificate;
use App\Services\Settings\SettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Internal PKI on PHP's built-in OpenSSL (no external dependency). docs/strategy/SETUP_AND_PKI.md explains the design.
 *
 *   root CA (ECDSA P-256, 20 y, pathlen 1)  ->  issuing CA (ECDSA P-256, 5 y, pathlen 0)  ->  server TLS cert (90 d)
 *                                                                                         ->  device client certs (90 d)
 *
 * Revocation strategy: short-lived certificates instead of a CRL. Server and device certificates live 90 days and are
 * renewed automatically (dms:pki:renew, daily); a device that must be cut off is revoked in the inventory (the mTLS
 * guard rejects its certificate immediately) and its certificate expires within 90 days at the latest.
 *
 * Every private key is stored by PkiKeyStore (APP_KEY encrypted, 0600). The only plaintext key on disk is the server
 * TLS key in the deploy directory, because the reverse proxy cannot decrypt Laravel-encrypted files.
 */
class PkiService
{
    private ?string $tempCnf = null;

    public function __construct(
        private readonly PkiKeyStore $keys,
        private readonly SettingsService $settings,
    ) {
    }

    // ---------------------------------------------------------------- state

    public function mode(): ?string
    {
        $mode = $this->settings->get('pki.mode');

        return is_string($mode) ? $mode : null;
    }

    public function isInitialised(): bool
    {
        return $this->issuingCa() !== null;
    }

    public function root(): ?PkiCertificate
    {
        return PkiCertificate::query()->where('kind', 'root')->where('status', 'active')->latest('created_at')->first();
    }

    public function issuingCa(): ?PkiCertificate
    {
        return PkiCertificate::query()->where('kind', 'intermediate')->where('status', 'active')->latest('created_at')->first();
    }

    public function serverCertificate(): ?PkiCertificate
    {
        return PkiCertificate::query()->where('kind', 'server')->where('status', 'active')->latest('created_at')->first();
    }

    /** The certificate agents and browsers must trust: the root, or the issuing CA when there is no separate root. */
    public function rootPem(): ?string
    {
        return $this->root()?->certificate_pem ?? $this->issuingCa()?->certificate_pem;
    }

    public function trustAnchorFingerprint(): ?string
    {
        $pem = $this->rootPem();

        return $pem ? $this->fingerprint($pem) : null;
    }

    public function rootKeyAvailable(): bool
    {
        return $this->keys->get($this->root()?->key_file) !== null;
    }

    // ---------------------------------------------------------------- CA lifecycle

    /**
     * Creates a fresh root + issuing CA. Refuses when a CA exists (use rotateIssuingCa / the settings page).
     *
     * @return array{root:PkiCertificate,intermediate:PkiCertificate}
     */
    public function initialiseCa(string $organisation, bool $keepRootKey = true): array
    {
        $this->assertOpenSsl();
        if ($this->issuingCa() !== null) {
            throw new RuntimeException('A certificate authority already exists.');
        }
        $organisation = $this->cleanName($organisation);

        return $this->withConfig(function (string $cnf) use ($organisation, $keepRootKey) {
            $opts = $this->keyOptions($cnf);
            $rootKey = $this->newKey($opts);
            $csr = $this->csr(['commonName' => $organisation.' DMS Root CA', 'organizationName' => $organisation], $rootKey, $opts);
            $rootX509 = openssl_csr_sign($csr, null, $rootKey, 365 * (int) config('dms.pki.root_valid_years', 20), $opts + ['x509_extensions' => 'v3_root'], $this->serial());
            if ($rootX509 === false) {
                throw new RuntimeException('Signing the root CA failed: '.$this->opensslErrors());
            }
            $root = $this->record('root', $rootX509);
            if ($keepRootKey) {
                $root->forceFill(['key_file' => $this->keys->put('root-'.$root->serial.'.key.enc', $this->exportKey($rootKey, $opts))])->save();
            }

            $intermediate = $this->createIssuingCa($organisation, $cnf, $rootX509, $rootKey);

            return ['root' => $root->fresh(), 'intermediate' => $intermediate];
        });
    }

    /**
     * Replaces the issuing CA with a new one signed by the stored root key. Existing leaf certificates stay valid until
     * they expire; renew the server certificate afterwards.
     */
    public function rotateIssuingCa(): PkiCertificate
    {
        $root = $this->root();
        $rootKeyPem = $this->keys->get($root?->key_file);
        if (! $root || $rootKeyPem === null) {
            throw new RuntimeException('The root key is not stored on this server (offline or imported CA). Create the new issuing CA where the root key lives and import it.');
        }
        $old = $this->issuingCa();
        $organisation = $this->organisationFrom($old?->subject ?? $root->subject);

        $new = $this->withConfig(fn (string $cnf) => $this->createIssuingCa($organisation, $cnf, $root->certificate_pem, $rootKeyPem));
        if ($old) {
            $this->keys->forget($old->key_file);
            $old->forceFill(['status' => 'superseded', 'key_file' => null])->save();
        }

        return $new;
    }

    /**
     * Imports an existing issuing CA (certificate + key, optionally the root). The key is re-encrypted with APP_KEY.
     */
    public function importCa(string $certificatePem, string $privateKeyPem, ?string $passphrase = null, ?string $rootPem = null): PkiCertificate
    {
        $this->assertOpenSsl();
        if ($this->issuingCa() !== null) {
            throw new RuntimeException('A certificate authority already exists.');
        }
        $cert = @openssl_x509_read($certificatePem);
        if ($cert === false) {
            throw new InvalidArgumentException('The CA certificate is not valid PEM.');
        }
        $parsed = openssl_x509_parse($cert);
        if (! str_contains((string) ($parsed['extensions']['basicConstraints'] ?? ''), 'CA:TRUE')) {
            throw new InvalidArgumentException('The certificate is not a CA certificate (basicConstraints CA:TRUE missing).');
        }
        if (($parsed['validTo_time_t'] ?? 0) < time()) {
            throw new InvalidArgumentException('The CA certificate has expired.');
        }
        $key = @openssl_pkey_get_private($privateKeyPem, $passphrase ?? '');
        if ($key === false) {
            throw new InvalidArgumentException('The private key could not be read (wrong passphrase or not PEM).');
        }
        if (! @openssl_x509_check_private_key($cert, $key)) {
            throw new InvalidArgumentException('The private key does not belong to the CA certificate.');
        }

        return $this->withConfig(function (string $cnf) use ($cert, $parsed, $key, $rootPem) {
            $plainKey = $this->exportKey($key, $this->keyOptions($cnf));
            $selfSigned = ($parsed['subject'] ?? null) === ($parsed['issuer'] ?? null);

            $issuing = $this->record('intermediate', $cert);
            $issuing->forceFill(['key_file' => $this->keys->put('issuing-'.$issuing->serial.'.key.enc', $plainKey)])->save();

            if ($selfSigned) {
                $this->record('root', $cert); // same certificate, public part only
            } elseif ($rootPem !== null && trim($rootPem) !== '') {
                $rootCert = @openssl_x509_read($rootPem);
                if ($rootCert === false) {
                    $this->keys->forget($issuing->key_file);
                    $issuing->delete();
                    throw new InvalidArgumentException('The root certificate is not valid PEM.');
                }
                $this->record('root', $rootCert);
            }

            return $issuing->fresh();
        });
    }

    /** Passphrase-protected PEM of the root key, for offline storage. */
    public function exportRootKey(string $passphrase): string
    {
        if (strlen($passphrase) < 12) {
            throw new InvalidArgumentException('Use a passphrase of at least 12 characters.');
        }
        $pem = $this->keys->get($this->root()?->key_file);
        if ($pem === null) {
            throw new RuntimeException('The root key is not stored on this server.');
        }

        return $this->withConfig(function (string $cnf) use ($pem, $passphrase) {
            openssl_pkey_export(openssl_pkey_get_private($pem), $out, $passphrase, $this->keyOptions($cnf));

            return $out;
        });
    }

    /** Offline-root workflow: after exporting, remove the root key from this server. The root certificate stays. */
    public function discardRootKey(): void
    {
        $root = $this->root();
        if (! $root || $root->key_file === null) {
            return;
        }
        $this->keys->forget($root->key_file);
        $root->forceFill(['key_file' => null])->save();
    }

    // ---------------------------------------------------------------- server certificate

    /**
     * Issues the TLS certificate for the proxy and writes fullchain.pem / privkey.pem / ca.pem to the deploy directory.
     *
     * @param  array<int,string>|string  $hosts  host names, IPs or URLs
     */
    public function issueServerCertificate(array|string $hosts): PkiCertificate
    {
        $ca = $this->issuingCa();
        $caKey = $this->keys->get($ca?->key_file);
        if (! $ca || $caKey === null) {
            throw new RuntimeException('No usable issuing CA (not created, or APP_KEY changed since it was generated).');
        }
        $sans = SanList::parse($hosts);
        $days = $this->daysWithinIssuer(max(1, (int) config('dms.pki.server_valid_days', 90)), $ca);

        $record = $this->withConfig(function (string $cnf) use ($sans, $ca, $caKey, $days) {
            $opts = $this->keyOptions($cnf);
            $key = $this->newKey($opts);
            $csr = $this->csr(['commonName' => $sans[0]['value']], $key, $opts);
            file_put_contents($cnf, "\n[v3_server]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=serverAuth\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid\nsubjectAltName=".SanList::toConfigLine($sans)."\n", FILE_APPEND);
            $x509 = openssl_csr_sign($csr, $ca->certificate_pem, $caKey, $days, $opts + ['x509_extensions' => 'v3_server'], $this->serial());
            if ($x509 === false) {
                throw new RuntimeException('Signing the server certificate failed: '.$this->opensslErrors());
            }
            $record = $this->record('server', $x509, ['sans' => array_column($sans, 'value')]);
            $record->forceFill(['key_file' => $this->keys->put('server-'.$record->serial.'.key.enc', $this->exportKey($key, $opts))])->save();

            return $record;
        });

        foreach (PkiCertificate::query()->where('kind', 'server')->where('status', 'active')->where('id', '!=', $record->id)->get() as $old) {
            $this->keys->forget($old->key_file);
            $old->forceFill(['status' => 'superseded', 'key_file' => null])->save();
        }
        $this->settings->set('server.cert_hosts', implode("\n", array_column($sans, 'value')));
        $this->writeDeployFiles();

        return $record->fresh();
    }

    /** (Re)writes the files the reverse proxy mounts. The key is plaintext there: protect that directory. */
    public function writeDeployFiles(): ?string
    {
        $server = $this->serverCertificate();
        $key = $this->keys->get($server?->key_file);
        if (! $server || $key === null) {
            return null;
        }
        $dir = $this->deployDirectory();
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create the TLS deploy directory.');
        }
        file_put_contents($dir.DIRECTORY_SEPARATOR.'privkey.pem', $key, LOCK_EX);
        @chmod($dir.DIRECTORY_SEPARATOR.'privkey.pem', 0640);
        file_put_contents($dir.DIRECTORY_SEPARATOR.'fullchain.pem', $this->fullChainPem($server), LOCK_EX);
        if ($root = $this->rootPem()) {
            file_put_contents($dir.DIRECTORY_SEPARATOR.'ca.pem', $root, LOCK_EX);
        }
        // CA bundle (issuing CA + root) for the proxy's client-certificate verification (ssl_client_certificate).
        file_put_contents($dir.DIRECTORY_SEPARATOR.'ca-chain.pem', trim(implode("
", array_filter([$this->issuingCa()?->certificate_pem, $this->rootPem()])))."
", LOCK_EX);

        return $dir;
    }

    public function deployDirectory(): string
    {
        $dir = config('dms.pki.deploy_dir');

        return is_string($dir) && trim($dir) !== '' ? rtrim($dir, '/\\') : storage_path('app/pki/deploy');
    }

    /** Server certificate + issuing CA (the chain a proxy must send; the root is never sent). */
    public function fullChainPem(PkiCertificate $server): string
    {
        $pem = rtrim($server->certificate_pem)."\n";
        $ca = $this->issuingCa();
        $root = $this->root();
        if ($ca && (! $root || $root->fingerprint_sha256 !== $ca->fingerprint_sha256)) {
            $pem .= rtrim($ca->certificate_pem)."\n";
        }

        return $pem;
    }

    /**
     * Daily maintenance: renews the server certificate when it is inside the renewal window.
     *
     * @return array<int,string> what it did
     */
    public function renewDue(bool $force = false): array
    {
        $log = [];
        $server = $this->serverCertificate();
        if (! $server) {
            return $log;
        }
        $window = max(1, (int) config('dms.pki.renew_before_days', 30));
        if ($force || $server->not_after === null || $server->not_after->lte(now()->addDays($window))) {
            $new = $this->issueServerCertificate((array) ($server->sans ?? []));
            $log[] = "Server certificate renewed: {$new->serial} (valid until {$new->not_after->toDateString()}).";
        }

        return $log;
    }

    // ---------------------------------------------------------------- device client certificates

    /**
     * Issues a client certificate from the device's CSR. The CSR subject must be exactly CN=<deviceId>; extensions in
     * the request are ignored (OpenSSL copy_extensions is off); the key must be EC P-256/P-384 or RSA >= 2048.
     *
     * @return array{certificate_pem:string,chain_pem:string,serial:string,not_after:string,fingerprint_sha256:string}
     */
    public function issueDeviceCertificate(string $deviceId, string $csrPem): array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $deviceId)) {
            throw new InvalidArgumentException('Invalid device id.');
        }
        $ca = $this->issuingCa();
        $caKey = $this->keys->get($ca?->key_file);
        if (! $ca || $caKey === null) {
            throw new RuntimeException('No usable issuing CA.');
        }
        if (strlen($csrPem) > 8192 || ! str_contains($csrPem, 'BEGIN CERTIFICATE REQUEST')) {
            throw new InvalidArgumentException('A PEM certificate request (PKCS#10) is required.');
        }
        $subject = @openssl_csr_get_subject($csrPem, true);
        if (! is_array($subject) || array_keys($subject) !== ['CN'] || $subject['CN'] !== $deviceId) {
            throw new InvalidArgumentException('The request subject must be exactly CN=<device id>.');
        }
        $public = @openssl_csr_get_public_key($csrPem);
        $details = $public ? openssl_pkey_get_details($public) : false;
        if (! is_array($details)) {
            throw new InvalidArgumentException('The request public key cannot be read.');
        }
        $okKey = ($details['type'] === OPENSSL_KEYTYPE_EC && in_array($details['ec']['curve_name'] ?? '', ['prime256v1', 'secp384r1'], true))
            || ($details['type'] === OPENSSL_KEYTYPE_RSA && ($details['bits'] ?? 0) >= 2048);
        if (! $okKey) {
            throw new InvalidArgumentException('Unsupported key: use ECDSA P-256/P-384 or RSA 2048+.');
        }

        $days = $this->daysWithinIssuer(max(1, (int) config('dms.pki.device_valid_days', 90)), $ca);
        $record = $this->withConfig(function (string $cnf) use ($csrPem, $ca, $caKey, $deviceId, $days) {
            file_put_contents($cnf, "\n[v3_device]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=clientAuth\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid\nsubjectAltName=URI:urn:dms:device:{$deviceId}\n", FILE_APPEND);
            $x509 = openssl_csr_sign($csrPem, $ca->certificate_pem, $caKey, $days, $this->keyOptions($cnf) + ['x509_extensions' => 'v3_device'], $this->serial());
            if ($x509 === false) {
                throw new RuntimeException('Signing the device certificate failed: '.$this->opensslErrors());
            }

            return $this->record('device', $x509, ['device_id' => $deviceId, 'sans' => ['urn:dms:device:'.$deviceId]]);
        });
        PkiCertificate::query()->where('kind', 'device')->where('device_id', $deviceId)->where('status', 'active')->where('id', '!=', $record->id)
            ->update(['status' => 'superseded']);

        $root = $this->root();
        $chain = rtrim($ca->certificate_pem)."\n";
        if ($root && $root->fingerprint_sha256 !== $ca->fingerprint_sha256) {
            $chain .= rtrim($root->certificate_pem)."\n";
        }

        return [
            'certificate_pem' => $record->certificate_pem,
            'chain_pem' => $chain,
            'serial' => $record->serial,
            'not_after' => $record->not_after->toIso8601String(),
            'fingerprint_sha256' => $record->fingerprint_sha256,
        ];
    }

    public function revoke(PkiCertificate $certificate, string $reason): void
    {
        $certificate->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'revoked_reason' => mb_substr($reason, 0, 250)])->save();
    }

    public function revokeDevice(string $deviceId, string $reason): int
    {
        $count = 0;
        foreach (PkiCertificate::query()->where('kind', 'device')->where('device_id', $deviceId)->where('status', 'active')->get() as $cert) {
            $this->revoke($cert, $reason);
            $count++;
        }

        return $count;
    }

    // ---------------------------------------------------------------- reporting

    /**
     * @return array<int,string> plain-language warnings for the settings page / dashboard
     */
    public function warnings(): array
    {
        $out = [];
        $mode = $this->mode();
        if ($mode === 'acme') {
            return $out;
        }
        $ca = $this->issuingCa();
        if ($ca === null) {
            return $mode === null ? [] : ['The certificate authority is missing from the database.'];
        }
        if ($this->keys->get($ca->key_file) === null) {
            $out[] = 'The issuing CA key cannot be read (key file missing or APP_KEY changed). Certificates cannot be issued or renewed.';
        }
        if ($ca->not_after && $ca->not_after->lte(now()->addYear())) {
            $out[] = 'The issuing CA expires on '.$ca->not_after->toDateString().'. Rotate it (Settings > Certificates & trust) well before then.';
        }
        if (($root = $this->root()) && $root->not_after && $root->not_after->lte(now()->addYears(2))) {
            $out[] = 'The root CA expires on '.$root->not_after->toDateString().'. Plan a root rotation: every agent and browser must be given the new root.';
        }
        $server = $this->serverCertificate();
        if ($server === null) {
            $out[] = 'No server certificate has been issued yet.';
        } elseif ($server->not_after && $server->not_after->isPast()) {
            $out[] = 'The server certificate EXPIRED on '.$server->not_after->toDateString().'. Renew it now; agents will refuse the connection.';
        } elseif ($server->not_after && $server->not_after->lte(now()->addDays((int) config('dms.pki.renew_before_days', 30)))) {
            $out[] = 'The server certificate expires on '.$server->not_after->toDateString().' and has not been renewed automatically. Check that the scheduler runs (dms:pki:renew) or renew it manually.';
        }

        return $out;
    }

    /**
     * @return array<string,mixed>
     */
    public function status(): array
    {
        $describe = fn (?PkiCertificate $c) => $c ? [
            'subject' => $c->subject, 'serial' => $c->serial, 'fingerprint_sha256' => $c->fingerprint_sha256,
            'not_before' => $c->not_before, 'not_after' => $c->not_after, 'sans' => $c->sans ?? [],
            'days_left' => $c->not_after ? (int) floor(now()->diffInDays($c->not_after, false)) : null,
        ] : null;

        return [
            'mode' => $this->mode(),
            'root' => $describe($this->root()),
            'issuing' => $describe($this->issuingCa()),
            'server' => $describe($this->serverCertificate()),
            'root_key_on_server' => $this->rootKeyAvailable(),
            'device_certificates' => PkiCertificate::query()->where('kind', 'device')->where('status', 'active')->count(),
            'warnings' => $this->warnings(),
        ];
    }

    public function fingerprint(string $pem): string
    {
        $fp = @openssl_x509_fingerprint($pem, 'sha256');

        return $fp ? strtolower($fp) : '';
    }

    // ---------------------------------------------------------------- internals

    /** A leaf must never outlive the issuing CA that signs it (and an expired CA must not sign at all). */
    private function daysWithinIssuer(int $days, PkiCertificate $ca): int
    {
        if ($ca->not_after === null) {
            return $days;
        }
        $remaining = (int) floor(now()->diffInDays($ca->not_after, false));
        if ($remaining < 1) {
            throw new RuntimeException('The issuing CA has expired or expires within a day; rotate it before issuing certificates.');
        }

        return min($days, $remaining);
    }

    private function createIssuingCa(string $organisation, string $cnf, mixed $rootCert, mixed $rootKey): PkiCertificate
    {
        $opts = $this->keyOptions($cnf);
        $key = $this->newKey($opts);
        $csr = $this->csr(['commonName' => $organisation.' DMS Issuing CA '.date('Y'), 'organizationName' => $organisation], $key, $opts);
        $x509 = openssl_csr_sign($csr, $rootCert, $rootKey, 365 * (int) config('dms.pki.intermediate_valid_years', 5), $opts + ['x509_extensions' => 'v3_issuing'], $this->serial());
        if ($x509 === false) {
            throw new RuntimeException('Signing the issuing CA failed: '.$this->opensslErrors());
        }
        $record = $this->record('intermediate', $x509);
        $record->forceFill(['key_file' => $this->keys->put('issuing-'.$record->serial.'.key.enc', $this->exportKey($key, $opts))])->save();

        return $record;
    }

    /**
     * @param  mixed  $x509  OpenSSLCertificate or PEM
     * @param  array<string,mixed>  $extra
     */
    private function record(string $kind, mixed $x509, array $extra = []): PkiCertificate
    {
        openssl_x509_export($x509, $pem);
        $parsed = openssl_x509_parse($pem);
        $sans = $extra['sans'] ?? [];
        if ($sans === [] && isset($parsed['extensions']['subjectAltName'])) {
            $sans = array_map(fn ($s) => trim((string) preg_replace('/^(DNS|IP Address|URI):/', '', trim($s))), explode(',', (string) $parsed['extensions']['subjectAltName']));
        }

        return PkiCertificate::query()->create([
            'kind' => $kind,
            'serial' => strtolower((string) ($parsed['serialNumberHex'] ?? dechex((int) ($parsed['serialNumber'] ?? 0)))),
            'subject' => mb_substr((string) ($parsed['name'] ?? ''), 0, 255),
            'sans' => $sans,
            'fingerprint_sha256' => $this->fingerprint($pem),
            'device_id' => $extra['device_id'] ?? null,
            'status' => 'active',
            'not_before' => Carbon::createFromTimestampUTC((int) $parsed['validFrom_time_t']),
            'not_after' => Carbon::createFromTimestampUTC((int) $parsed['validTo_time_t']),
            'certificate_pem' => trim($pem)."\n",
        ]);
    }

    private function exportKey(mixed $key, array $opts): string
    {
        if (! openssl_pkey_export($key, $pem, null, $opts)) {
            throw new RuntimeException('Exporting the key failed: '.$this->opensslErrors());
        }

        return $pem;
    }

    /** @return array<string,mixed> */
    private function keyOptions(string $cnf): array
    {
        return [
            'config' => $cnf,
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
            'private_key_bits' => 2048, // ignored for EC; PHP validates it anyway
            'digest_alg' => 'sha256',
        ];
    }

    private function newKey(array $opts): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new($opts);
        if ($key === false) {
            throw new RuntimeException('OpenSSL could not generate an EC key: '.$this->opensslErrors());
        }

        return $key;
    }

    private function csr(array $dn, \OpenSSLAsymmetricKey $key, array $opts): \OpenSSLCertificateSigningRequest
    {
        $csr = openssl_csr_new($dn, $key, $opts);
        if ($csr === false) {
            throw new RuntimeException('OpenSSL could not create a request: '.$this->opensslErrors());
        }

        return $csr;
    }

    private function serial(): int
    {
        return random_int(1 << 40, PHP_INT_MAX);
    }

    private function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{N} ._&-]/u', '', $name));

        return $name !== '' ? mb_substr($name, 0, 60) : 'DMS';
    }

    private function organisationFrom(string $subject): string
    {
        return preg_match('#/O=([^/]+)#', $subject, $m) ? $this->cleanName($m[1]) : 'DMS';
    }

    /**
     * Runs $callback with a temporary OpenSSL config file (extension profiles; also needed on Windows where no default
     * openssl.cnf exists). Sections for leaf certificates are appended by the callback; SAN values are validated by SanList.
     *
     * @template T
     *
     * @param  callable(string):T  $callback
     * @return T
     */
    private function withConfig(callable $callback): mixed
    {
        $nested = $this->tempCnf !== null;
        if (! $nested) {
            $this->tempCnf = (string) tempnam(sys_get_temp_dir(), 'dmspki');
            file_put_contents($this->tempCnf, $this->baseConfig());
            @chmod($this->tempCnf, 0600);
        }
        try {
            return $callback($this->tempCnf);
        } finally {
            if (! $nested) {
                @unlink($this->tempCnf);
                $this->tempCnf = null;
            }
        }
    }

    private function baseConfig(): string
    {
        return <<<'CNF'
[req]
distinguished_name = dn
prompt = no
[dn]
CN = placeholder
[v3_root]
basicConstraints = critical,CA:TRUE,pathlen:1
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
[v3_issuing]
basicConstraints = critical,CA:TRUE,pathlen:0
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid

CNF;
    }

    private function assertOpenSsl(): void
    {
        if (! function_exists('openssl_pkey_new')) {
            throw new RuntimeException('The PHP openssl extension is required.');
        }
    }

    private function opensslErrors(): string
    {
        $errors = [];
        while (($e = openssl_error_string()) !== false) {
            $errors[] = $e;
        }

        return implode('; ', array_slice($errors, 0, 3));
    }
}

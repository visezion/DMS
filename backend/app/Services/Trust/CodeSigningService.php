<?php

namespace App\Services\Trust;

use App\Models\Device;
use App\Models\KeyMaterial;
use App\Services\Pki\PkiKeyStore;
use App\Services\Settings\SettingsService;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The code-signing certificate of this DMS server ("DMS makes its own", docs/strategy/SETUP_AND_PKI.md, "Agent code signing").
 *
 * The server signs every agent it builds with this certificate and tells the agents (through the signed job channel) to trust it
 * for code signing only. It is a self-signed RSA 3072 / SHA-256 leaf: basicConstraints CA:FALSE, keyUsage digitalSignature,
 * extendedKeyUsage codeSigning and nothing else. An own certificate gives a verified publisher on the PCs of this server, tamper
 * evidence and a basis for App Control publisher rules; it does NOT give SmartScreen or antivirus reputation.
 *
 * The private key is stored like the trust root and the PKI keys: `enc1:` + APP_KEY-encrypted PEM, mode 0600, never plaintext at
 * rest, never in the audit log, a log line or an API answer. Signers receive it in memory (stdin) or, where a tool needs a file,
 * through {@see App\Services\Agent\AgentCodeSigner} in a 0600 file that is deleted at once.
 */
class CodeSigningService
{
    public const PURPOSE = 'agent_code_signing';

    public const SUBJECT_PREFIX = 'DMS Agent Code Signing';

    public const EKU_CODE_SIGNING = '1.3.6.1.5.5.7.3.3';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly PkiKeyStore $keys,
    ) {
    }

    // ---------------------------------------------------------------- state

    public function active(): ?KeyMaterial
    {
        return $this->query()->where('status', 'active')->orderByDesc('not_before')->first();
    }

    /** True when an active certificate exists and its private key can be decrypted. */
    public function isReady(): bool
    {
        $key = $this->active();

        return $key !== null && $this->privateKeyPem($key) !== null;
    }

    /**
     * Idempotent first-start step (install, upgrade, before a build): creates the certificate only when there is none.
     * Never rotates and never replaces. An unreadable key (APP_KEY changed) is reported, not replaced.
     *
     * @return array{result:string,key:?KeyMaterial}  result: exists | created | unreadable
     */
    public function ensure(): array
    {
        $existing = $this->active();
        if ($existing !== null) {
            return ['result' => $this->privateKeyPem($existing) === null ? 'unreadable' : 'exists', 'key' => $existing];
        }
        if (trim((string) config('app.key', '')) === '') {
            throw new RuntimeException('APP_KEY is empty, so the code-signing private key cannot be encrypted. Set APP_KEY first.');
        }

        return ['result' => 'created', 'key' => $this->create()];
    }

    /**
     * Replaces the certificate. The old one becomes `retired`: its private key file is deleted at once (nothing can be signed
     * with it any more), its thumbprint is remembered so the agents remove the old trust after they run a build signed with the new one.
     */
    public function rotate(): KeyMaterial
    {
        // Signing a build holds the same lock, so a rotation never swaps the certificate under a build that is signing.
        return $this->withLock(fn () => $this->rotateLocked());
    }

    /**
     * Runs the callback while holding the code-signing lock (rotation and signing exclude each other).
     *
     * @template T
     *
     * @param  callable():T  $callback
     * @return T
     */
    public function withLock(callable $callback): mixed
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('dms:code-signing', 900);
        try {
            $lock->block(max(1, (int) config('dms.code_signing.lock_wait_seconds', 60)));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            throw new RuntimeException('Another code-signing operation (a build that is signing, or a certificate replacement) is running. Try again in a minute.');
        }
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function rotateLocked(): KeyMaterial
    {
        $old = $this->active();
        $new = $this->create(activate: false);
        if ($old !== null) {
            $this->addRetired((string) ($old->metadata['thumbprint'] ?? ''));
            $keyFile = $old->metadata['key_file'] ?? null;
            $old->forceFill(['status' => 'retired'])->save();
            $this->keys->forget(is_string($keyFile) ? $keyFile : null);
        }
        $new->forceFill(['status' => 'active'])->save();

        return $new->fresh();
    }

    // ---------------------------------------------------------------- reading

    /** SHA-1 thumbprint (upper-case hex), the identifier Windows shows and the agent is told. */
    public function thumbprint(?KeyMaterial $key = null): ?string
    {
        $key ??= $this->active();
        $thumb = $key?->metadata['thumbprint'] ?? null;

        return is_string($thumb) && $thumb !== '' ? $thumb : null;
    }

    public function certificatePem(?KeyMaterial $key = null): ?string
    {
        $key ??= $this->active();
        $pem = $key?->public_key_pem;

        return is_string($pem) && $pem !== '' ? $pem : null;
    }

    public function certificateDer(?KeyMaterial $key = null): ?string
    {
        $pem = $this->certificatePem($key);
        if ($pem === null || ! preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $m)) {
            return null;
        }
        $der = base64_decode(preg_replace('/\s+/', '', $m[1]) ?? '', true);

        return is_string($der) && $der !== '' ? $der : null;
    }

    /** The decrypted private key (PEM) for signing, or null. Callers keep it in memory and never log it. */
    public function privateKeyPem(?KeyMaterial $key = null): ?string
    {
        $key ??= $this->active();
        $file = $key?->metadata['key_file'] ?? null;

        return is_string($file) ? $this->keys->get($file) : null;
    }

    /**
     * A PKCS#12 with certificate + key under a one-time random password, built in memory (the Windows signer reads it from stdin).
     *
     * @return array{pfx:string,password:string}|null
     */
    public function pfx(?KeyMaterial $key = null): ?array
    {
        $key ??= $this->active();
        $private = $key ? $this->privateKeyPem($key) : null;
        $cert = $key ? $this->certificatePem($key) : null;
        if ($private === null || $cert === null) {
            return null;
        }
        $password = bin2hex(random_bytes(16));
        $withConfig = $this->withConfig(fn (string $cnf) => openssl_pkcs12_export($cert, $out, $private, $password, ['config' => $cnf]) ? $out : null);

        return is_string($withConfig) ? ['pfx' => $withConfig, 'password' => $password] : null;
    }

    public function timestampUrl(): ?string
    {
        $url = trim((string) $this->settings->get('code_signing.timestamp_url'));

        return $url !== '' ? $url : null;
    }

    /**
     * The timestamp server for signing, checked every time the server is about to contact it (the setting is written by an
     * administrator, so it is treated as untrusted input): https only, no credentials, no IP address or host that resolves to a
     * loopback, link-local, reserved or private-network address (blind SSRF guard, the same one connectors use).
     *
     * @throws RuntimeException when the saved address is not allowed
     */
    public function vettedTimestampUrl(): ?string
    {
        $url = $this->timestampUrl();
        if ($url === null) {
            return null;
        }
        try {
            \App\Integrations\Support\SafeUrl::vet($url);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('The timestamp server address is not allowed ('.$e->getMessage().'). Use an https:// address on a public host or clear it on the Certificates page.');
        }

        return $url;
    }

    /** @return array<int,string> upper-case thumbprints of certificates that were replaced by a rotation */
    public function retiredThumbprints(): array
    {
        $raw = (string) $this->settings->get('code_signing.retired_thumbprints');

        return array_values(array_filter(array_map(fn (string $t) => strtoupper(trim($t)), explode(',', $raw)), fn (string $t) => preg_match('/^[0-9A-F]{40}$/', $t) === 1));
    }

    /**
     * The payload of the `codesign_trust` job: the PUBLIC certificate only. The agent re-checks everything (thumbprint, usage,
     * CA:false) and the command envelope that carries it is signed by the trust root.
     *
     * @return array<string,mixed>|null
     */
    public function installPayload(): ?array
    {
        $der = $this->certificateDer();
        $thumb = $this->thumbprint();
        if ($der === null || $thumb === null) {
            return null;
        }

        return ['action' => 'install', 'thumbprint' => $thumb, 'certificate_der_base64' => base64_encode($der), 'subject' => $this->active()?->metadata['subject'] ?? null];
    }

    /**
     * What the dashboard shows. Contains public facts only.
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        $key = $this->active();
        $state = $key === null ? 'missing' : ($this->privateKeyPem($key) === null ? 'unreadable' : 'ready');
        $thumb = $this->thumbprint($key);

        $devices = 0;
        $trusting = 0;
        $signedBy = 0;
        Device::query()->withoutGlobalScopes()->select(['id', 'tags'])->orderBy('id')->chunk(500, function ($chunk) use (&$devices, &$trusting, &$signedBy, $thumb): void {
            foreach ($chunk as $device) {
                $devices++;
                $report = data_get($device->tags, 'code_signing');
                if ($thumb !== null && is_array($report)) {
                    $trusting += in_array($thumb, array_map('strtoupper', (array) ($report['trusted'] ?? [])), true) ? 1 : 0;
                    $signedBy += strtoupper((string) ($report['signed_by'] ?? '')) === $thumb ? 1 : 0;
                }
            }
        });

        return [
            'state' => $state,
            'thumbprint' => $thumb,
            'fingerprint_sha256' => $key?->public_fingerprint_sha256,
            'subject' => $key?->metadata['subject'] ?? null,
            'not_before' => $key?->not_before?->toIso8601String(),
            'not_after' => $key?->not_after?->toIso8601String(),
            'created_at' => $key?->created_at?->toIso8601String(),
            'enrolled_devices' => $devices,
            'trusting_devices' => $trusting,
            'running_signed_devices' => $signedBy,
            'retired_thumbprints' => $this->retiredThumbprints(),
            'timestamp_url' => $this->timestampUrl(),
            'signer' => app(\App\Services\Agent\AgentCodeSigner::class)->availability(),
        ];
    }

    // ---------------------------------------------------------------- creation

    private function create(bool $activate = true): KeyMaterial
    {
        if (! function_exists('openssl_pkey_new')) {
            throw new RuntimeException('The PHP openssl extension is required.');
        }

        $organisation = $this->organisationName();
        $commonName = self::SUBJECT_PREFIX.' ('.$organisation.')';
        $years = max(1, min(10, (int) config('dms.code_signing.valid_years', 10)));

        return $this->withConfig(function (string $cnf) use ($commonName, $years, $activate): KeyMaterial {
            $opts = ['config' => $cnf, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072, 'digest_alg' => 'sha256'];
            $pkey = openssl_pkey_new($opts);
            if ($pkey === false) {
                throw new RuntimeException('OpenSSL could not generate the code-signing key: '.$this->opensslErrors());
            }
            $csr = openssl_csr_new(['commonName' => $commonName], $pkey, $opts);
            if ($csr === false) {
                throw new RuntimeException('OpenSSL could not create the certificate request: '.$this->opensslErrors());
            }
            $x509 = openssl_csr_sign($csr, null, $pkey, 365 * $years, $opts + ['x509_extensions' => 'v3_codesign'], random_int(1 << 40, PHP_INT_MAX));
            if ($x509 === false) {
                throw new RuntimeException('OpenSSL could not sign the code-signing certificate: '.$this->opensslErrors());
            }
            openssl_x509_export($x509, $certPem);
            if (! openssl_pkey_export($pkey, $keyPem, null, $opts)) {
                throw new RuntimeException('OpenSSL could not export the code-signing key: '.$this->opensslErrors());
            }
            $parsed = openssl_x509_parse($certPem) ?: [];
            $der = base64_decode(preg_replace('/-----[A-Z ]+-----|\s+/', '', $certPem) ?? '', true) ?: '';
            $kid = 'codesign-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
            $keyFile = $this->keys->put($kid.'.key.enc', $keyPem);

            return KeyMaterial::query()->withoutGlobalScope('tenant')->create([
                'id' => (string) Str::uuid(),
                'tenant_id' => null,
                'kid' => $kid,
                'purpose' => self::PURPOSE,
                'alg' => 'RSA-3072-SHA256',
                'status' => $activate ? 'active' : 'pending',
                'not_before' => \Illuminate\Support\Carbon::createFromTimestampUTC((int) ($parsed['validFrom_time_t'] ?? time())),
                'not_after' => \Illuminate\Support\Carbon::createFromTimestampUTC((int) ($parsed['validTo_time_t'] ?? time() + $years * 31536000)),
                'public_fingerprint_sha256' => hash('sha256', $der),
                'public_key_pem' => trim($certPem)."\n",
                'metadata' => [
                    'key_file' => $keyFile,
                    'thumbprint' => strtoupper(sha1($der)),
                    'subject' => 'CN='.$commonName,
                ],
            ]);
        });
    }

    /**
     * The organisation name as it may appear in the certificate subject. Only letters, digits, space and . _ & - survive, so a name
     * can never add a relative distinguished name (comma, plus, equals, quotes, slash, backslash, line breaks, control characters
     * and everything else are dropped). The agent accepts exactly this shape and nothing wider.
     */
    public static function sanitiseOrganisation(string $name): string
    {
        $name = (string) preg_replace('/[^\p{L}\p{N} ._&-]/u', '', $name);
        $name = trim((string) preg_replace('/ {2,}/', ' ', $name));
        $name = trim(mb_substr($name, 0, 36));

        return $name !== '' ? $name : 'DMS';
    }

    private function organisationName(): string
    {
        return self::sanitiseOrganisation((string) $this->settings->get('org.name'));
    }

    private function addRetired(string $thumbprint): void
    {
        $thumbprint = strtoupper(trim($thumbprint));
        if (preg_match('/^[0-9A-F]{40}$/', $thumbprint) !== 1) {
            return;
        }
        $all = array_values(array_unique(array_merge($this->retiredThumbprints(), [$thumbprint])));
        $this->settings->set('code_signing.retired_thumbprints', implode(',', array_slice($all, -5)));
    }

    private function query()
    {
        return KeyMaterial::query()->withoutGlobalScope('tenant')->where('purpose', self::PURPOSE);
    }

    /** Temporary OpenSSL config with the extension profile (also needed on Windows, which has no default openssl.cnf). */
    private function withConfig(callable $callback): mixed
    {
        $cnf = (string) tempnam(sys_get_temp_dir(), 'dmscs');
        file_put_contents($cnf, <<<'CNF'
[req]
distinguished_name = dn
prompt = no
[dn]
CN = placeholder
[v3_codesign]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature
extendedKeyUsage = codeSigning
subjectKeyIdentifier = hash

CNF);
        @chmod($cnf, 0600);
        try {
            return $callback($cnf);
        } finally {
            @unlink($cnf);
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

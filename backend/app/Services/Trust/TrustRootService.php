<?php

namespace App\Services\Trust;

use App\Models\KeyMaterial;
use App\Services\Settings\SettingsService;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The trust root of the agent protocol (docs/strategy/AGENT_HARDENING.md, "server contracts").
 *
 * One Ed25519 root key signs (a) the command-signing keyset served by GET /device/keyset, (b) root rotations and
 * (c) package metadata. The agent pins only the root PUBLIC key (installer bundle), never what the channel offers.
 *
 * The private key is stored as `enc1:` + APP_KEY-encrypted base64 (same scheme as the command-signing keys), mode 0600.
 * It is created, exported (public part) and rotated only through `php artisan dms:trust-root ...` (host operator =
 * platform administrator; every action is written to the audit log).
 *
 * Canonical strings (UTF-8, Ed25519 over the bytes, base64):
 *   keyset:   "dms.keyset.v1\n{generated_at}\n" + per key sorted by kid (byte order) "kid|alg|status|public_key_base64\n"
 *   rotation: "dms.root-rotation.v1\n{new_kid}\n{new_public_key_base64}\n{effective_from}\n"
 *   package:  "dms.package.v1\n{sha256 lower hex}\n{file_name}\n"
 * Timestamps use the .NET "O" format in UTC, e.g. 2026-12-01T10:00:00.0000000Z (the server only emits whole seconds).
 */
class TrustRootService
{
    public const PURPOSE = 'trust_root';

    private const ENCRYPTED_PREFIX = 'enc1:';

    public function __construct(private readonly SettingsService $settings)
    {
    }

    // ---------------------------------------------------------------- canonical strings

    public static function dotNetTime(CarbonInterface $time): string
    {
        return $time->copy()->utc()->format('Y-m-d\TH:i:s').'.0000000Z';
    }

    /**
     * @param  array<int,array<string,mixed>>  $keys
     */
    public static function keysetSigningText(string $generatedAt, array $keys): string
    {
        usort($keys, fn (array $a, array $b): int => strcmp((string) $a['kid'], (string) $b['kid']));
        $text = "dms.keyset.v1\n".$generatedAt."\n";
        foreach ($keys as $key) {
            $text .= $key['kid'].'|'.$key['alg'].'|'.$key['status'].'|'.$key['public_key_base64']."\n";
        }

        return $text;
    }

    public static function rotationSigningText(string $newKid, string $newPublicKeyBase64, string $effectiveFrom): string
    {
        return "dms.root-rotation.v1\n{$newKid}\n{$newPublicKeyBase64}\n{$effectiveFrom}\n";
    }

    public static function packageSigningText(string $sha256, string $fileName): string
    {
        return "dms.package.v1\n".strtolower(trim($sha256))."\n{$fileName}\n";
    }

    // ---------------------------------------------------------------- key lifecycle

    public function active(): ?KeyMaterial
    {
        return $this->query()->where('status', 'active')->orderByDesc('not_before')->first();
    }

    public function isInitialised(): bool
    {
        $key = $this->active();

        return $key !== null && $this->readSecretKey($key) !== null;
    }

    /**
     * Creates the first root key. Refuses when one exists (use rotate()).
     */
    public function init(?string $kid = null, ?int $offerDays = null): KeyMaterial
    {
        if ($this->active() !== null) {
            throw new RuntimeException('A trust root already exists. Use rotate to replace it.');
        }

        $key = $this->createKey($kid ?? 'root-'.now()->format('Ymd').'-'.Str::lower(Str::random(6)));
        $days = $offerDays ?? max(0, (int) config('dms.trust.offer_days', 60));
        if ($days > 0) {
            $this->settings->set('trust.root_offer_until', now()->addDays($days)->toIso8601String());
        } else {
            $this->settings->forget('trust.root_offer_until');
        }

        return $key;
    }

    /**
     * Idempotent first-start step used by the installers and upgrades (`dms:trust-root ensure`): creates the root only on
     * a server that has none AND has no enrolled device. It never rotates and never replaces anything.
     *
     * Why not when devices exist: a server that already has agents and never had a root runs them in the legacy
     * migration window. Creating the root changes what those agents must accept, so that is an operator decision
     * (`dms:trust-root init --offer-days=N`, or the dashboard), never an automatic one. With no device there is nothing to
     * migrate, so the offer window stays closed unless the caller asks for one.
     *
     * @return array{result:string,key:?KeyMaterial}  result: exists | created | devices_exist
     */
    public function ensure(?int $offerDays = null, ?string $kid = null): array
    {
        $existing = $this->active();
        if ($existing !== null) {
            return ['result' => 'exists', 'key' => $existing];
        }
        if ($this->enrolledDeviceCount() > 0) {
            return ['result' => 'devices_exist', 'key' => null];
        }
        if (trim((string) config('app.key', '')) === '') {
            throw new RuntimeException('APP_KEY is empty, so the trust root private key cannot be encrypted. Set APP_KEY first.');
        }

        return ['result' => 'created', 'key' => $this->init($kid, $offerDays ?? 0)];
    }

    /**
     * Number of enrolled devices on the whole server (the root is global, not per tenant).
     */
    public function enrolledDeviceCount(): int
    {
        return \App\Models\Device::query()->withoutGlobalScopes()->count();
    }

    /**
     * What the dashboard shows about the trust root.
     *
     * @return array{state:string,kid:?string,fingerprint_sha256:?string,offer_open:bool,offer_until:?string,enrolled_devices:int,unpinned_devices:int,unpinned_names:array<int,string>}
     */
    public function status(): array
    {
        $key = $this->active();
        $state = $key === null ? 'missing' : ($this->readSecretKey($key) === null ? 'unreadable' : 'ready');
        $public = $key ? $this->publicKey() : null;
        $until = $this->settings->get('trust.root_offer_until');

        $devices = 0;
        $unpinned = 0;
        $names = [];
        \App\Models\Device::query()->withoutGlobalScopes()->select(['id', 'hostname', 'tags'])->orderBy('id')->chunk(500, function ($chunk) use (&$devices, &$unpinned, &$names): void {
            foreach ($chunk as $device) {
                $devices++;
                $trust = data_get($device->tags, 'agent_security.trust_status');
                if (is_string($trust) && in_array($trust, ['not_provisioned', 'rejected', 'legacy_unsigned'], true)) {
                    $unpinned++;
                    if (count($names) < 5) {
                        $names[] = (string) $device->hostname;
                    }
                }
            }
        });

        return [
            'state' => $state,
            'kid' => $key?->kid,
            'fingerprint_sha256' => $public['fingerprint_sha256'] ?? null,
            'offer_open' => $this->offerOpen(),
            'offer_until' => is_string($until) && $until !== '' ? $until : null,
            'enrolled_devices' => $devices,
            'unpinned_devices' => $unpinned,
            'unpinned_names' => $names,
        ];
    }

    /**
     * Creates a new root, signed over by the current one. The old root stays `retiring` so that the rotation (signed by
     * it) can be published for `dms.trust.rotation_publish_days`. Only one hop is supported by the agent: do not rotate
     * again before the fleet has taken the previous rotation.
     */
    public function rotate(?string $kid = null): KeyMaterial
    {
        $current = $this->active();
        $currentSecret = $current ? $this->readSecretKey($current) : null;
        if (! $current || ! $currentSecret) {
            throw new RuntimeException('There is no usable current root to sign the rotation. Run init first.');
        }

        $new = $this->createKey($kid ?? 'root-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4)), activate: false);
        $newPublic = (string) Arr::get($new->metadata, 'public_key_base64');
        $effectiveFrom = now()->startOfSecond();
        $text = self::rotationSigningText($new->kid, $newPublic, self::dotNetTime($effectiveFrom));
        $signature = base64_encode(sodium_crypto_sign_detached($text, $currentSecret));

        $publishDays = max(1, (int) config('dms.trust.rotation_publish_days', 120));
        $metadata = $new->metadata;
        $metadata['rotation'] = [
            'previous_kid' => $current->kid,
            'effective_from' => self::dotNetTime($effectiveFrom),
            'signature' => ['kid' => $current->kid, 'alg' => 'Ed25519', 'sig' => $signature],
            'publish_until' => now()->addDays($publishDays)->toIso8601String(),
        ];
        $new->forceFill(['status' => 'active', 'metadata' => $metadata])->save();

        // Any older retiring root is no longer needed (one hop only).
        $this->query()->where('status', 'retiring')->update(['status' => 'retired']);
        $current->forceFill(['status' => 'retiring'])->save();

        return $new;
    }

    // ---------------------------------------------------------------- signing

    /**
     * @return array{kid:string,alg:string,sig:string}|null null when no root is initialised (legacy unsigned operation)
     */
    public function sign(string $message): ?array
    {
        $key = $this->active();
        $secret = $key ? $this->readSecretKey($key) : null;
        if (! $key || ! $secret) {
            return null;
        }

        return ['kid' => $key->kid, 'alg' => 'Ed25519', 'sig' => base64_encode(sodium_crypto_sign_detached($message, $secret))];
    }

    /**
     * Signature over the package metadata (null without a root).
     */
    public function signPackage(string $sha256, string $fileName): ?string
    {
        return $this->sign(self::packageSigningText($sha256, $fileName))['sig'] ?? null;
    }

    /**
     * Builds the complete GET /device/keyset response. Without an initialised root the legacy unsigned shape is returned.
     *
     * @param  array<int,array<string,mixed>>  $keys  CommandEnvelopeSigner::keyset()
     * @return array<string,mixed>
     */
    public function signedKeyset(array $keys): array
    {
        $generatedAt = now()->startOfSecond();
        $generated = self::dotNetTime($generatedAt);
        $response = ['schema' => 'dms.keyset.v1', 'generated_at' => $generated, 'keys' => $keys];

        $root = $this->active();
        if (! $root) {
            $response['generated_at'] = $generatedAt->toIso8601String();

            return $response;
        }

        $signature = $this->sign(self::keysetSigningText($generated, $keys));
        if ($signature === null) {
            // Root exists but its private key cannot be read (APP_KEY changed?): never serve a keyset we cannot sign.
            throw new RuntimeException('The trust root private key is unreadable; the keyset cannot be signed.');
        }
        $response['root_signature'] = $signature;

        if ($this->offerOpen()) {
            $response['root_public_key'] = ['kid' => $root->kid, 'public_key_base64' => (string) Arr::get($root->metadata, 'public_key_base64')];
        }

        $rotation = Arr::get($root->metadata, 'rotation');
        if (is_array($rotation) && $this->rotationStillPublished($rotation)) {
            $response['root_rotation'] = [
                'new_kid' => $root->kid,
                'new_public_key_base64' => (string) Arr::get($root->metadata, 'public_key_base64'),
                'effective_from' => $rotation['effective_from'],
                'signature' => $rotation['signature'],
            ];
        }

        return $response;
    }

    public function offerOpen(): bool
    {
        $until = $this->settings->get('trust.root_offer_until');
        if (! is_string($until) || $until === '') {
            return false;
        }

        return \Illuminate\Support\Carbon::parse($until)->isFuture();
    }

    public function closeOffer(): void
    {
        $this->settings->forget('trust.root_offer_until');
    }

    public function openOffer(int $days): void
    {
        $this->settings->set('trust.root_offer_until', now()->addDays(max(1, $days))->toIso8601String());
    }

    /**
     * @param  array<string,mixed>  $rotation
     */
    private function rotationStillPublished(array $rotation): bool
    {
        $until = $rotation['publish_until'] ?? null;

        return is_string($until) && \Illuminate\Support\Carbon::parse($until)->isFuture();
    }

    // ---------------------------------------------------------------- public export for installers

    /**
     * @return array{kid:string,public_key_base64:string,fingerprint_sha256:string}|null
     */
    public function publicKey(): ?array
    {
        $key = $this->active();
        if (! $key) {
            return null;
        }
        $public = (string) Arr::get($key->metadata, 'public_key_base64');

        return ['kid' => $key->kid, 'public_key_base64' => $public, 'fingerprint_sha256' => hash('sha256', (string) base64_decode($public, true))];
    }

    /**
     * Internal CA certificate (PEM) configured through DMS_TRUST_CA_CERT_PATH, or null when none/invalid.
     */
    public function caCertificatePem(): ?string
    {
        $path = config('dms.trust.ca_certificate_path');
        if (! is_string($path) || trim($path) === '' || ! is_file($path)) {
            // No explicit file: use the root of the internal PKI (docs/strategy/SETUP_AND_PKI.md) when one exists.
            try {
                return \Illuminate\Support\Facades\Schema::hasTable('pki_certificates') && $this->settings->get('pki.mode') !== 'acme'
                    ? app(\App\Services\Pki\PkiService::class)->rootPem()
                    : null;
            } catch (\Throwable) {
                return null;
            }
        }
        $pem = trim((string) file_get_contents($path));
        if ($pem === '' || ! function_exists('openssl_x509_read') || @openssl_x509_read($pem) === false) {
            return null;
        }

        return $pem;
    }

    /**
     * The installer config fields (DMSCFG JSON of the GUI installer) that carry the trust material.
     *
     * @return array<string,string>
     */
    public function installerConfig(?string $packageSha256 = null): array
    {
        $config = [];
        if ($public = $this->publicKey()) {
            $config['TrustRootPublicKey'] = $public['public_key_base64'];
            $config['TrustRootKid'] = $public['kid'];
        }
        if ($pem = $this->caCertificatePem()) {
            $config['CaCertificatePem'] = $pem;
        }
        if ($packageSha256 !== null && $packageSha256 !== '') {
            $config['PackageSha256'] = strtolower($packageSha256);
        }

        return $config;
    }

    /**
     * The agent's `trust-bundle.json` (schema dms.trust.v1) for scripted installs. Null without a root.
     *
     * @return array<string,mixed>|null
     */
    public function trustBundle(): ?array
    {
        $public = $this->publicKey();
        if (! $public) {
            return null;
        }

        return [
            'schema' => 'dms.trust.v1',
            'root_keys' => [['kid' => $public['kid'], 'public_key_base64' => $public['public_key_base64']]],
            'ca_certificates_pem' => array_values(array_filter([$this->caCertificatePem()])),
        ];
    }

    // ---------------------------------------------------------------- storage

    private function query()
    {
        return KeyMaterial::query()->withoutGlobalScope('tenant')->where('purpose', self::PURPOSE);
    }

    private function createKey(string $kid, bool $activate = true): KeyMaterial
    {
        $dir = $this->keyDir();
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $path = $dir.DIRECTORY_SEPARATOR.'root-'.preg_replace('/[^A-Za-z0-9._-]/', '_', $kid).'.sk';
        // Never overwrite an existing root key file: a repeated (or look-alike) kid would destroy the private key of the root it names.
        if (is_file($path) || $this->query()->where('kid', $kid)->exists()) {
            throw new RuntimeException("A trust root with the key id '{$kid}' already exists; choose a different kid.");
        }

        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = sodium_crypto_sign_publickey($keypair);
        file_put_contents($path, self::ENCRYPTED_PREFIX.Crypt::encryptString(base64_encode($secret)), LOCK_EX);
        @chmod($path, 0600);

        return KeyMaterial::query()->withoutGlobalScope('tenant')->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => null,
            'kid' => $kid,
            'purpose' => self::PURPOSE,
            'alg' => 'Ed25519',
            'status' => $activate ? 'active' : 'pending',
            'not_before' => now(),
            'not_after' => now()->addYears(10),
            'public_fingerprint_sha256' => hash('sha256', $public),
            'public_key_pem' => base64_encode($public),
            'metadata' => [
                'private_key_path' => $path,
                'public_key_base64' => base64_encode($public),
            ],
        ]);
    }

    private function keyDir(): string
    {
        $dir = config('dms.trust.key_dir');

        return is_string($dir) && trim($dir) !== '' ? rtrim($dir, '/\\') : storage_path('app/keys');
    }

    private function readSecretKey(KeyMaterial $key): ?string
    {
        // Moved installs: the stored absolute path may be stale while the file sits in the key folder.
        $path = \App\Support\KeyFileLocator::resolve(Arr::get($key->metadata, 'private_key_path'), $this->keyDir());
        if ($path === null) {
            return null;
        }
        // A key file the web user cannot read (created by root through `docker compose exec` without -u) must not become a PHP
        // warning and a 500: report it once with the fix and treat the key as unusable.
        $raw = is_readable($path) ? @file_get_contents($path) : false;
        if ($raw === false) {
            \Illuminate\Support\Facades\Log::error('The trust root key file is not readable by the web server user. Fix the ownership: chown -R 82:82 <shared>/storage (dmsctl repair does it).', ['kid' => $key->kid, 'path' => $path]);

            return null;
        }
        $contents = trim($raw);
        if (! str_starts_with($contents, self::ENCRYPTED_PREFIX)) {
            return null; // root keys are always written encrypted; refuse anything else
        }
        try {
            $decoded = base64_decode(Crypt::decryptString(substr($contents, strlen(self::ENCRYPTED_PREFIX))), true);
        } catch (\Throwable) {
            return null;
        }

        return is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ? $decoded : null;
    }
}

<?php

namespace App\Services\Packages;

use App\Models\PackageFile;
use App\Services\Trust\TrustRootService;

/**
 * Mandatory SHA-256 and Ed25519 package signature of every job payload that carries a `download_url`
 * (agent contract: docs/strategy/AGENT_HARDENING.md, "Package signatures").
 *
 * Decision: package signatures are made with the trust ROOT key. The agent verifies `update_agent` packages against
 * the pinned root only, so a separate package key could not cover agent updates; one key keeps the contract simple.
 * The signature is Ed25519 over "dms.package.v1\n{sha256}\n{file_name}\n" (see TrustRootService::packageSigningText).
 * Without an initialised root no signature is attached (the agent accepts that unless its policy requires one).
 */
class PackageIntegrity
{
    public function __construct(private readonly TrustRootService $trust)
    {
    }

    public static function isValidSha256(?string $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/i', trim($value)) === 1;
    }

    /**
     * @throws PackagePayloadException when the artifact has no valid SHA-256
     */
    public function assertHashed(PackageFile $file): string
    {
        $sha = strtolower(trim((string) $file->sha256));
        if (! self::isValidSha256($sha)) {
            throw new PackagePayloadException(
                'This package version has no SHA-256 hash, so no job can be created for it (agents refuse downloads without a hash). '
                .'Run "php artisan dms:packages:hash" or re-upload the artifact.'
            );
        }

        return $sha;
    }

    /**
     * Adds `sha256` (validated) and, when a root exists, `package_signature` to a payload that has a download.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function apply(array $payload, PackageFile $file): array
    {
        $payload['sha256'] = $this->assertHashed($file);
        $fileName = (string) ($payload['file_name'] ?? $file->file_name);

        return $this->withSignature($payload, $payload['sha256'], $fileName);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public function withSignature(array $payload, string $sha256, string $fileName): array
    {
        $signature = $this->trust->signPackage($sha256, $fileName);
        if ($signature !== null) {
            $payload['package_signature'] = $signature;
        } else {
            unset($payload['package_signature']);
        }

        return $payload;
    }

    /**
     * Delivery-time refresh: a queued job is re-signed with the CURRENT root so that a rotation between creation and
     * delivery cannot invalidate it. Payloads without download/sha256/file_name are returned untouched.
     *
     * @param  array<string,mixed>|null  $payload
     * @return array<string,mixed>|null
     */
    public function refreshForDelivery(?array $payload, ?\App\Models\Device $device = null): ?array
    {
        if (! is_array($payload) || empty($payload['download_url']) || ! self::isValidSha256($payload['sha256'] ?? null) || empty($payload['file_name'])) {
            return $payload;
        }

        // A device that has not pinned the trust root cannot verify a root signature; agent 1.7.0 even refused such packages as
        // "invalid" (lab finding E-lab-3), which stranded it below the fix. Its hash is still bound by the signed command envelope.
        if ($device !== null && ! self::devicePinnedRoot($device)) {
            unset($payload['package_signature']);

            return $payload;
        }

        return $this->withSignature($payload, strtolower((string) $payload['sha256']), (string) $payload['file_name']);
    }

    /** True when the device's last agent_security report says its keyset trust is pinned to a root. */
    public static function devicePinnedRoot(\App\Models\Device $device): bool
    {
        $tags = is_array($device->tags) ? $device->tags : [];
        $status = is_array($tags['agent_security'] ?? null) ? ($tags['agent_security']['trust_status'] ?? null) : null;

        return in_array($status, ['pinned', 'pinned_tofu'], true);
    }
}

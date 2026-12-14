<?php

namespace App\Services\Trust;

use RuntimeException;

/**
 * The `codesign_trust` job makes a PC trust a certificate for code signing (LocalMachine\Root + TrustedPublisher), or removes that
 * trust. Whoever can create it can make PCs trust a certificate of their choice, so ONLY {@see CodeSigningTrustDispatcher} may:
 *
 *  - the job APIs and pages refuse the type (403 `codesign_job_type_reserved`), remediation, AI and autonomous response refuse it
 *    ({@see \App\Domain\Remediation\ProtectionJobGuard}), and a re-run of one is refused;
 *  - the DmsJob model itself refuses to create one unless the dispatcher opened {@see self::asServer()} (this covers every other
 *    path that creates jobs by type: workflows, automation, any future caller);
 *  - even then the payload must be exactly what the server's own certificate produces: an install payload equal to
 *    {@see CodeSigningService::installPayload()} (the active certificate), or a remove of a retired DMS thumbprint, nothing else.
 */
final class CodeSigningJobGuard
{
    public const JOB_TYPE = 'codesign_trust';

    public const CODE_RESERVED = 'codesign_job_type_reserved';

    private static int $serverDepth = 0;

    public static function isCodeSigningJobType(?string $jobType): bool
    {
        return strtolower(trim((string) $jobType)) === self::JOB_TYPE;
    }

    /**
     * Runs the callback with permission to create `codesign_trust` jobs. Used by the dispatcher only.
     *
     * @template T
     *
     * @param  callable():T  $callback
     * @return T
     */
    public static function asServer(callable $callback): mixed
    {
        self::$serverDepth++;
        try {
            return $callback();
        } finally {
            self::$serverDepth--;
        }
    }

    /**
     * Called by the DmsJob model for every job it creates.
     *
     * @param  array<string,mixed>  $payload
     *
     * @throws RuntimeException when the job is not one the server itself would create
     */
    public static function assertCreatable(?string $jobType, array $payload, mixed $createdBy): void
    {
        if (! self::isCodeSigningJobType($jobType)) {
            return;
        }
        if (self::$serverDepth < 1 || $createdBy !== null) {
            throw new RuntimeException('codesign_trust jobs are created only by the DMS code-signing trust sync.');
        }
        $problem = self::payloadProblem($payload, app(CodeSigningService::class));
        if ($problem !== null) {
            throw new RuntimeException('codesign_trust payload refused: '.$problem);
        }
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return string|null why the payload is not acceptable, null when it is
     */
    public static function payloadProblem(array $payload, CodeSigningService $certificate): ?string
    {
        $action = $payload['action'] ?? null;
        $thumbprint = $payload['thumbprint'] ?? null;
        if (! is_string($thumbprint) || preg_match('/^[0-9A-F]{40}$/', $thumbprint) !== 1) {
            return 'the thumbprint is not an upper-case SHA-1 thumbprint';
        }

        if ($action === 'install') {
            $expected = $certificate->installPayload();
            if ($expected === null || ($expected['thumbprint'] ?? null) !== $thumbprint) {
                return 'the thumbprint is not the active DMS code-signing certificate';
            }

            return self::normalised($payload) === self::normalised($expected) ? null : 'the install payload is not the one the server builds from its certificate';
        }

        if ($action === 'remove') {
            if (! in_array($thumbprint, $certificate->retiredThumbprints(), true)) {
                return 'only a retired DMS code-signing certificate can be removed';
            }

            return self::normalised($payload) === self::normalised(['action' => 'remove', 'thumbprint' => $thumbprint]) ? null : 'the remove payload carries more than the action and the thumbprint';
        }

        return 'unknown action';
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    private static function normalised(array $payload): array
    {
        ksort($payload);

        return $payload;
    }
}

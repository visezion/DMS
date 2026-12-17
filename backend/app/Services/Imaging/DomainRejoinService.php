<?php

namespace App\Services\Imaging;

use App\Services\GroupPolicy\GpoDirectoryReader;
use App\Services\GroupPolicy\GroupPolicyAvailability;
use App\Services\GroupPolicy\SambaTool\SambaToolCommands;
use App\Services\GroupPolicy\SambaTool\SambaToolException;
use App\Services\GroupPolicy\SambaTool\SambaToolRunner;
use Throwable;

/**
 * Offline domain join for re-imaged PCs: asks the domain controller (through the Group Policy connection, as the domain's built-in
 * Administrator) for a provisioning blob that reuses the PC's existing computer account in the OU it is in. The blob goes into the
 * PC's answer file; the PC joins during setup without a network connection to the DC and without any domain password on it.
 * The blob is a secret (it carries a new machine password): it is returned to the caller, never stored or logged.
 */
class DomainRejoinService
{
    public function __construct(
        private readonly GroupPolicyAvailability $availability,
        private readonly SambaToolRunner $runner,
        private readonly GpoDirectoryReader $reader,
    ) {
    }

    /** Why offline join is not possible now, or null when it is. */
    public function unavailableReason(): ?string
    {
        if (! $this->availability->enabled()) {
            return 'No Samba AD connection is enabled.';
        }
        $capability = $this->availability->management();

        return $capability->available ? null : $capability->message;
    }

    /**
     * The base64 provisioning blob for this computer name, in the OU its account is in now. A computer without an account goes to
     * $newAccountOu when one is given (a join started from DMS), else to the default Computers container.
     */
    public function provision(string $computerName, ?string $newAccountOu = null): string
    {
        if (($reason = $this->unavailableReason()) !== null) {
            throw new ImagingException('The domain join cannot be prepared: '.$reason);
        }
        $name = strtoupper(trim($computerName));
        try {
            $ou = $this->reader->computerContainers(true)[$name] ?? null;
        } catch (Throwable) {
            $ou = null;
        }
        if ($ou === null && $newAccountOu !== null && trim($newAccountOu) !== '') {
            $ou = trim($newAccountOu);
        }
        $target = $this->availability->target();
        try {
            $result = $this->runner->run($target, SambaToolCommands::offlineJoinProvision($target->realm, $name, $ou, $this->availability->baseDn()));
        } catch (SambaToolException $e) {
            throw new ImagingException('The domain controller did not prepare the domain join for '.$name.': '.$e->getMessage());
        }
        $blob = self::extractBlob($result->stdout);
        if ($blob === null) {
            throw new ImagingException('The domain controller answered without a domain join blob for '.$name.'.');
        }

        return $blob;
    }

    /** The base64 blob from "net offlinejoin provision ... printblob" output (the longest base64 run; status lines are ignored). */
    public static function extractBlob(string $output): ?string
    {
        $best = null;
        foreach (preg_split('/\s+/', trim($output)) ?: [] as $word) {
            if (strlen($word) >= 200 && preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $word) === 1 && base64_decode($word, true) !== false) {
                if ($best === null || strlen($word) > strlen($best)) {
                    $best = $word;
                }
            }
        }

        return $best;
    }
}

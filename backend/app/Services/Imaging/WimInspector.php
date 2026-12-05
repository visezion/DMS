<?php

namespace App\Services\Imaging;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Looks inside a WIM image with wimlib-imagex when the server has it (the Docker image does): is the image generalized
 * (sysprep), is the DMS agent already installed in it, and which Microsoft certificate signs its boot manager. Without wimlib
 * every answer is null and those facts come from the capture or from the admin.
 */
class WimInspector
{
    /** State.ini value of an image that went through "sysprep /generalize /oobe" and was shut down to be captured. */
    private const GENERALIZED_STATE = 'IMAGE_STATE_GENERALIZE_RESEAL_TO_OOBE';

    public function available(): bool
    {
        return $this->binary() !== null;
    }

    /** @return array{generalized:?bool,contains_agent:?bool,agent_sealed:?bool,boot_signer:?string} */
    public function inspect(string $wimPath, int $index): array
    {
        $result = ['generalized' => null, 'contains_agent' => null, 'agent_sealed' => null, 'boot_signer' => null];
        if ($this->binary() === null) {
            return $result;
        }

        $state = $this->extract($wimPath, $index, '/Windows/Setup/State/State.ini', 64 * 1024);
        if ($state !== null) {
            $result['generalized'] = str_contains($state, self::GENERALIZED_STATE);
        } elseif ($this->exists($wimPath, $index, '/Windows/System32/config/SYSTEM')) {
            // A Windows image without State.ini has never been through setup's state machine: it is not a sysprep capture.
            $result['generalized'] = false;
        }

        $result['contains_agent'] = $this->exists($wimPath, $index, '/Program Files/DMS Agent')
            || $this->exists($wimPath, $index, '/ProgramData/DMS/device-id.txt');
        if ($result['contains_agent']) {
            // A sealed agent (seal file, no identity) enrols each PC made from the image on its own; an enrolled agent would give them one identity.
            $result['agent_sealed'] = $this->exists($wimPath, $index, '/ProgramData/DMS/seal.json')
                && ! $this->exists($wimPath, $index, '/ProgramData/DMS/device-id.txt')
                && ! $this->exists($wimPath, $index, '/ProgramData/DMS/device-request-signing.sk.b64')
                && ! $this->exists($wimPath, $index, '/ProgramData/DMS/Security/device-request-signing.sk.dpapi');
        }

        $bootManager = $this->extract($wimPath, $index, '/Windows/Boot/EFI/bootmgfw.efi', 8 * 1024 * 1024);
        if ($bootManager !== null) {
            $result['boot_signer'] = self::bootSigner($bootManager);
        }

        return $result;
    }

    /**
     * Which Microsoft UEFI signing certificate a boot file carries, read from the issuer names in its Authenticode signature.
     * "pca2011" files are refused by PCs that apply the 2023 boot manager revocations; "uefi2023" files need the 2023 CA in the
     * firmware database.
     */
    public static function bootSigner(string $peBytes): string
    {
        $has2023 = str_contains($peBytes, 'Windows UEFI CA 2023');
        $has2011 = str_contains($peBytes, 'Microsoft Windows Production PCA 2011');

        return match (true) {
            $has2023 && $has2011 => 'both',
            $has2023 => 'uefi2023',
            $has2011 => 'pca2011',
            default => 'unknown',
        };
    }

    private function binary(): ?string
    {
        $configured = (string) config('imaging.wimlib_path', 'wimlib-imagex');
        if ($configured === '') {
            return null;
        }
        if (str_contains($configured, '/') || str_contains($configured, '\\')) {
            return is_file($configured) ? $configured : null;
        }

        return (new ExecutableFinder())->find($configured);
    }

    private function extract(string $wimPath, int $index, string $inner, int $maxBytes): ?string
    {
        $process = new Process([$this->binary(), 'extract', $wimPath, (string) $index, $inner, '--to-stdout', '--no-acls']);
        $process->setTimeout(120);
        $process->run();
        if (! $process->isSuccessful()) {
            return null;
        }
        $out = $process->getOutput();

        return $out !== '' ? substr($out, 0, $maxBytes) : null;
    }

    private function exists(string $wimPath, int $index, string $inner): bool
    {
        $process = new Process([$this->binary(), 'dir', $wimPath, (string) $index, '--path='.$inner]);
        $process->setTimeout(120);
        $process->run();

        return $process->isSuccessful();
    }
}

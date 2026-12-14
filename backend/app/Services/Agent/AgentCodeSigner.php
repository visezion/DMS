<?php

namespace App\Services\Agent;

use App\Services\Trust\CodeSigningService;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Signs DMS's own programs inside a built agent zip with the server's code-signing certificate, verifies the signatures and
 * rewrites the zip. Only `Dms.*.exe` and `Dms.*.dll` are signed: the .NET runtime files carry Microsoft's signature already and
 * third-party libraries are not ours to sign. Scripts are not signed on purpose: the agent hash-checks them, and an Authenticode
 * block would change the bytes the hash covers.
 *
 * Linux (the Docker image): `osslsigncode` (GPL, used as a separate program, not linked). Windows build host: PowerShell
 * `Set-AuthenticodeSignature` (scripts/sign-agent.ps1) with the key received on standard input (never on disk). Where a tool
 * needs the key as a file (osslsigncode), it is a 0600 file in a 0700 folder (memory-backed /dev/shm when present), deleted in `finally`.
 */
class AgentCodeSigner
{
    /** Entries of the zip that are signed (the agent publish folder is "agent/" inside the bundle). */
    public const SIGNABLE = '#^(?:agent/)?Dms\.[A-Za-z0-9_.-]+\.(?:exe|dll)$#i';

    public function __construct(private readonly CodeSigningService $certificate)
    {
    }

    /** @return array{method:?string,available:bool} */
    public function availability(): array
    {
        $method = $this->method();

        return ['method' => $method, 'available' => $method !== null];
    }

    /**
     * Signs and verifies; the zip is rewritten in place only after every signature verified.
     *
     * @return array{thumbprint:string,method:string,files:array<int,string>,log:string}
     *
     * @throws SignerUnavailableException when this host has no signer (the build may continue unsigned)
     * @throws RuntimeException when signing or verification failed (the build must fail)
     */
    public function signZip(string $zipPath): array
    {
        $method = $this->method();
        if ($method === null) {
            throw new SignerUnavailableException('No code signer is available on this server (osslsigncode on Linux, PowerShell on Windows).');
        }
        $ensured = $this->certificate->ensure();
        if ($ensured['result'] === 'unreadable') {
            throw new RuntimeException('The code-signing private key cannot be read (APP_KEY changed or the key file is missing). Restore storage/app/pki and APP_KEY from a backup, or rotate the certificate.');
        }
        $thumbprint = (string) $this->certificate->thumbprint();

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('The agent zip cannot be opened for signing.');
        }
        $work = $this->makeWorkDir();
        try {
            $files = []; // entry name => work file
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                // A zip made by Windows PowerShell on .NET Framework names its entries with backslashes ("agent\Dms.Agent.Service.exe").
                $slashed = str_replace('\\', '/', $name);
                if (preg_match(self::SIGNABLE, $slashed) === 1) {
                    $path = $work.DIRECTORY_SEPARATOR.sprintf('%03d-%s', $i, basename($slashed));
                    file_put_contents($path, (string) $zip->getFromIndex($i));
                    $files[$name] = $path;
                }
            }
            if ($files === []) {
                throw new RuntimeException('The agent zip has no DMS program files to sign (expected Dms.*.exe and Dms.*.dll).');
            }

            $log = $method === 'osslsigncode'
                ? $this->signWithOsslsigncode($files, $work)
                : $this->signWithPowerShell($files, $work);

            foreach ($files as $name => $path) {
                $zip->deleteName($name);
                if (! $zip->addFile($path, $name)) {
                    throw new RuntimeException('The signed file '.$name.' could not be put back into the zip.');
                }
            }
            // The zip is written at close(); the signed files must still exist until then.
            if (! $zip->close()) {
                throw new RuntimeException('The signed agent zip could not be written.');
            }
            $zip = null;

            return ['thumbprint' => $thumbprint, 'method' => $method, 'files' => array_keys($files), 'log' => $log];
        } finally {
            if ($zip instanceof ZipArchive) {
                @$zip->unchangeAll();
                @$zip->close();
            }
            $this->removeDir($work);
        }
    }

    // ---------------------------------------------------------------- signers (overridable in tests)

    /**
     * @param  array<string,string>  $files  entry name => file in $work
     */
    protected function signWithOsslsigncode(array $files, string $work): string
    {
        $key = $this->certificate->privateKeyPem();
        $cert = $this->certificate->certificatePem();
        if ($key === null || $cert === null) {
            throw new RuntimeException('The code-signing certificate or key is not available.');
        }
        $keyFile = $work.DIRECTORY_SEPARATOR.'signing.key';
        $certFile = $work.DIRECTORY_SEPARATOR.'signing.crt';
        touch($keyFile);
        @chmod($keyFile, 0600);
        file_put_contents($keyFile, $key);
        file_put_contents($certFile, $cert);
        unset($key);

        $bin = (string) config('dms.code_signing.osslsigncode', 'osslsigncode');
        $timestamp = $this->certificate->timestampUrl();
        $log = '';
        try {
            foreach ($files as $name => $path) {
                $out = $path.'.signed';
                $cmd = [$bin, 'sign', '-certs', $certFile, '-key', $keyFile, '-h', 'sha256', '-n', 'DMS Agent', '-in', $path, '-out', $out];
                if ($timestamp !== null) {
                    array_push($cmd, '-ts', $timestamp);
                }
                $sign = $this->run($cmd);
                if ($sign['code'] !== 0 || ! is_file($out)) {
                    throw new RuntimeException('Signing '.$name.' failed: '.$this->tail($sign));
                }
                if (! @rename($out, $path)) {
                    throw new RuntimeException('Signing '.$name.' failed: the signed file could not replace the original.');
                }
                // The certificate is the trust anchor of its own signature: that is exactly what a PC that trusts it does.
                $verify = $this->run([$bin, 'verify', '-CAfile', $certFile, '-in', $path]);
                $text = $verify['out'].$verify['err'];
                if ($verify['code'] !== 0 || (! str_contains($text, 'Signature verification: ok') && ! str_contains($text, 'Succeeded'))) {
                    throw new RuntimeException('The signature of '.$name.' does not verify: '.$this->tail($verify));
                }
                $log .= 'Signed and verified '.$name."\n";
            }
        } finally {
            // Overwrite before delete: the memory-backed folder is gone anyway, a disk-backed one gets no readable remains.
            @file_put_contents($keyFile, str_repeat("\0", 4096));
            @unlink($keyFile);
            @unlink($certFile);
        }

        return $log;
    }

    /**
     * @param  array<string,string>  $files
     */
    protected function signWithPowerShell(array $files, string $work): string
    {
        $pfx = $this->certificate->pfx();
        if ($pfx === null) {
            throw new RuntimeException('The code-signing certificate or key is not available.');
        }
        $list = $work.DIRECTORY_SEPARATOR.'files.txt';
        file_put_contents($list, implode("\n", array_values($files))."\n");
        $script = base_path('scripts'.DIRECTORY_SEPARATOR.'sign-agent.ps1');
        if (! is_file($script)) {
            throw new RuntimeException('Signing script missing: '.$script);
        }
        $cmd = [$this->powerShell(), '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script, '-ListFile', $list];
        if (($timestamp = $this->certificate->timestampUrl()) !== null) {
            array_push($cmd, '-TimestampServer', $timestamp);
        }
        $result = $this->run($cmd, $pfx['password']."\n".base64_encode($pfx['pfx'])."\n");
        unset($pfx);
        if ($result['code'] !== 0) {
            throw new RuntimeException('Signing with PowerShell failed: '.$this->tail($result));
        }

        return trim($result['out'])."\n";
    }

    /**
     * @param  array<int,string>  $command
     * @return array{code:int,out:string,err:string}
     */
    protected function run(array $command, ?string $input = null): array
    {
        $process = new Process($command, null, DIRECTORY_SEPARATOR === '\\' ? $this->windowsEnvironment() : null);
        if ($input !== null) {
            $process->setInput($input);
        }
        $process->setTimeout(300);
        $process->run();

        return ['code' => (int) $process->getExitCode(), 'out' => $process->getOutput(), 'err' => $process->getErrorOutput()];
    }

    /** `osslsigncode` on Linux when it runs, PowerShell on Windows, otherwise null. */
    protected function method(): ?string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return 'powershell';
        }
        $bin = (string) config('dms.code_signing.osslsigncode', 'osslsigncode');
        $found = trim((string) @shell_exec('command -v '.escapeshellarg($bin).' 2>/dev/null'));

        return $found !== '' ? 'osslsigncode' : null;
    }

    protected function powerShell(): string
    {
        return 'powershell';
    }

    /** @return array<string,string|false> */
    protected function windowsEnvironment(): array
    {
        // The same reduced Windows environment the build uses: SystemRoot is needed or powershell.exe cannot start under php -S.
        $keep = ['SystemRoot', 'windir', 'SystemDrive', 'ComSpec', 'PATHEXT', 'Path', 'TEMP', 'TMP', 'USERPROFILE', 'ProgramData', 'ProgramFiles',
            'ProgramFiles(x86)', 'ProgramW6432', 'APPDATA', 'LOCALAPPDATA', 'PSModulePath', 'PROCESSOR_ARCHITECTURE', 'OS', 'COMPUTERNAME'];
        $env = [];
        foreach (array_merge($_SERVER, $_ENV, (array) getenv()) as $key => $value) {
            if (is_string($key) && is_string($value) && ! in_array(strtolower($key), array_map('strtolower', $keep), true)) {
                $env[$key] = false; // dashboard secrets (APP_KEY, database password) never reach the signer
            }
        }
        foreach ($keep as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                $env[$name] = $value;
            }
        }

        return $env;
    }

    // ---------------------------------------------------------------- helpers

    private function makeWorkDir(): string
    {
        $base = DIRECTORY_SEPARATOR === '/' && is_dir('/dev/shm') && is_writable('/dev/shm')
            ? '/dev/shm'
            : storage_path('app'.DIRECTORY_SEPARATOR.'agent-releases'.DIRECTORY_SEPARATOR.'.sign');
        if (! is_dir($base)) {
            @mkdir($base, 0700, true);
        }
        $dir = $base.DIRECTORY_SEPARATOR.'dms-sign-'.bin2hex(random_bytes(6));
        if (! @mkdir($dir, 0700) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create the signing work folder.');
        }
        @chmod($dir, 0700);

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /** @param array{code:int,out:string,err:string} $result */
    private function tail(array $result): string
    {
        $text = trim($result['err']."\n".$result['out']);

        return mb_substr($text, -800);
    }
}

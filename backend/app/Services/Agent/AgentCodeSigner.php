<?php

namespace App\Services\Agent;

use App\Models\KeyMaterial;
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
 * needs the key as a file (osslsigncode), it is a 0600 file in a 0700 folder on memory-backed /dev/shm ONLY (never on disk: without
 * /dev/shm signing fails with a clear message), deleted in `finally`; work folders a hard kill left behind are swept at the next start.
 */
class AgentCodeSigner
{
    /** Entries of the zip that are signed (the agent publish folder is "agent/" inside the bundle). */
    public const MAX_FILE_BYTES = 536870912; // 512 MiB per program file: far above any real Dms.*.exe/dll

    /** Free space kept on top of the files themselves in the work folder. */
    public const HEADROOM_BYTES = 16777216;

    /** A signing work folder older than this is a leftover of a killed process and is removed at the next start. */
    public const STALE_SECONDS = 600;

    public const SIGNABLE = '#^(?:agent/)?Dms\.[A-Za-z0-9_.-]+\.(?:exe|dll)\z#iD';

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

        // One build signs at a time and a rotation waits for it: the certificate is read ONCE, here, and the same one is used by the
        // signer, the thumbprint recorded for the release and the check afterwards.
        return $this->certificate->withLock(function () use ($zipPath, $method): array {
            $ensured = $this->certificate->ensure();
            if ($ensured['result'] === 'unreadable') {
                throw new RuntimeException('The code-signing private key cannot be read (APP_KEY changed or the key file is missing). Restore storage/app/pki and APP_KEY from a backup, or rotate the certificate.');
            }
            /** @var KeyMaterial $key */
            $key = $ensured['key'];
            $thumbprint = (string) $this->certificate->thumbprint($key);

            return $this->signWith($zipPath, $method, $key, $thumbprint);
        });
    }

    /** @return array{thumbprint:string,method:string,files:array<int,string>,log:string} */
    private function signWith(string $zipPath, string $method, KeyMaterial $key, string $thumbprint): array
    {
        $timestamp = $this->certificate->vettedTimestampUrl(); // refuses an address that is not allowed before anything is read or written

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('The agent zip cannot be opened for signing.');
        }
        $work = null;
        try {
            // Which entries are signed, and how big they are, before anything is written.
            $entries = []; // entry name => [index, size]
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                // A zip made by Windows PowerShell on .NET Framework names its entries with backslashes ("agent\Dms.Agent.Service.exe").
                $slashed = str_replace('\\', '/', $name);
                if (preg_match(self::SIGNABLE, $slashed) === 1) {
                    $stat = $zip->statIndex($i);
                    $size = is_array($stat) ? (int) $stat['size'] : -1;
                    if ($size < 0 || $size > self::MAX_FILE_BYTES) {
                        throw new RuntimeException('The agent zip entry '.$name.' has an unusable size ('.$size.' bytes).');
                    }
                    $entries[$name] = [$i, $size, basename($slashed)];
                    $total += $size;
                }
            }
            if ($entries === []) {
                throw new RuntimeException('The agent zip has no DMS program files to sign (expected Dms.*.exe and Dms.*.dll).');
            }

            $this->sweepStaleWorkDirs();
            $work = $this->makeWorkDir($method === 'osslsigncode');
            // The extracted files, the signed copies and some headroom must fit.
            $free = $this->freeSpace($work);
            if ($free !== false && $free < ($total * 2 + self::HEADROOM_BYTES)) {
                throw new RuntimeException('Not enough free space in the signing work folder ('.$work.'): '.number_format($free).' bytes free, about '.number_format($total * 2 + self::HEADROOM_BYTES).' needed.');
            }

            $files = []; // entry name => work file
            foreach ($entries as $name => [$index, $size, $base]) {
                $path = $work.DIRECTORY_SEPARATOR.sprintf('%03d-%s', $index, $base);
                $this->extractEntry($zip, $index, $name, $size, $path);
                $files[$name] = $path;
            }

            $log = $method === 'osslsigncode'
                ? $this->signWithOsslsigncode($files, $work, $key, $timestamp)
                : $this->signWithPowerShell($files, $work, $key, $timestamp);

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
            if ($work !== null) {
                $this->removeDir($work);
            }
        }
    }

    /**
     * Streams one zip entry into a work file (never the whole file in memory) and proves the copy: the byte count must be the size the
     * zip declares and the SHA-256 of what was written must equal the SHA-256 of the entry read a second time from the zip.
     */
    private function extractEntry(ZipArchive $zip, int $index, string $name, int $size, string $path): void
    {
        $in = $zip->getStream($name);
        if (! is_resource($in)) {
            throw new RuntimeException('The agent zip entry '.$name.' cannot be read.');
        }
        $out = @fopen($path, 'xb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException('The work file for '.$name.' cannot be created.');
        }
        $written = 0;
        $sourceHash = hash_init('sha256');
        $failed = false;
        while (! feof($in)) {
            $chunk = fread($in, 1048576);
            if ($chunk === false) {
                $failed = true;
                break;
            }
            if ($chunk === '') {
                continue;
            }
            hash_update($sourceHash, $chunk);
            $length = strlen($chunk);
            if (fwrite($out, $chunk) !== $length) {
                $failed = true;
                break;
            }
            $written += $length;
            if ($written > $size) { // a zip that lies about its size
                $failed = true;
                break;
            }
        }
        fclose($in);
        $closed = fclose($out);
        if ($failed || ! $closed || $written !== $size) {
            throw new RuntimeException('The agent zip entry '.$name.' could not be extracted completely ('.$written.' of '.$size.' bytes).');
        }
        @chmod($path, 0600);

        $onDisk = @hash_file('sha256', $path);
        if ($onDisk === false || ! hash_equals(hash_final($sourceHash), $onDisk) || (int) @filesize($path) !== $size) {
            throw new RuntimeException('The extracted copy of '.$name.' does not match the zip entry (hash or size).');
        }
        // Second, independent read of the entry: what we are about to sign is what the zip holds.
        $again = $zip->getStream($name);
        if (! is_resource($again)) {
            throw new RuntimeException('The agent zip entry '.$name.' cannot be read again.');
        }
        $hash = hash_init('sha256');
        while (! feof($again)) {
            $chunk = fread($again, 1048576);
            if ($chunk === false) {
                fclose($again);
                throw new RuntimeException('The agent zip entry '.$name.' cannot be read again.');
            }
            hash_update($hash, $chunk);
        }
        fclose($again);
        if (! hash_equals(hash_final($hash), (string) $onDisk)) {
            throw new RuntimeException('The extracted copy of '.$name.' does not match the zip entry (hash).');
        }
    }

    // ---------------------------------------------------------------- signers (overridable in tests)

    /**
     * @param  array<string,string>  $files  entry name => file in $work
     */
    protected function signWithOsslsigncode(array $files, string $work, KeyMaterial $material, ?string $timestamp): string
    {
        $key = $this->certificate->privateKeyPem($material);
        $cert = $this->certificate->certificatePem($material);
        $der = $this->certificate->certificateDer($material);
        if ($key === null || $cert === null || $der === null) {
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
                // The certificate that signed is the one this build is recorded with (the PKCS#7 in the file carries it).
                if (! $this->signatureContainsCertificate($path, $der)) {
                    throw new RuntimeException('The signature of '.$name.' was not made with the certificate this build is recorded with.');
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
    protected function signWithPowerShell(array $files, string $work, KeyMaterial $material, ?string $timestamp): string
    {
        $pfx = $this->certificate->pfx($material);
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
        if ($timestamp !== null) {
            array_push($cmd, '-TimestampServer', $timestamp);
        }
        $result = $this->run($cmd, $pfx['password']."\n".base64_encode($pfx['pfx'])."\n");
        unset($pfx);
        if ($result['code'] !== 0) {
            throw new RuntimeException('Signing with PowerShell failed: '.$this->tail($result));
        }

        // The script exits non-zero unless every file is signed by exactly this certificate; the thumbprint it prints is checked too.
        $expected = $this->certificate->thumbprint($material);
        if ($expected === null || stripos($result['out'], $expected) === false) {
            throw new RuntimeException('The signer did not confirm the certificate this build is recorded with.');
        }

        return trim($result['out'])."\n";
    }

    /**
     * True when the Authenticode signature block of a PE file (the PKCS#7 in the security directory) contains this certificate (DER).
     * Used after signing to prove the file carries the signer the release is recorded with.
     */
    protected function signatureContainsCertificate(string $path, string $der): bool
    {
        $blob = $this->authenticodeBlock($path);

        return $blob !== null && $der !== '' && str_contains($blob, $der);
    }

    /** The bytes of the PE certificate table (WIN_CERTIFICATE entries), or null when the file has none. */
    protected function authenticodeBlock(string $path): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $dos = fread($handle, 64);
            if ($dos === false || strlen($dos) < 64 || substr($dos, 0, 2) !== 'MZ') {
                return null;
            }
            $pe = (int) unpack('V', substr($dos, 60, 4))[1];
            fseek($handle, $pe);
            $head = fread($handle, 24 + 240);
            if ($head === false || strlen($head) < 24 + 96 || substr($head, 0, 4) !== "PE\0\0") {
                return null;
            }
            $magic = (int) unpack('v', substr($head, 24, 2))[1];
            $directories = $magic === 0x20b ? 24 + 112 : ($magic === 0x10b ? 24 + 96 : null);
            if ($directories === null || strlen($head) < $directories + 40) {
                return null;
            }
            $entry = unpack('Voffset/Vsize', substr($head, $directories + 4 * 8, 8));
            $size = (int) $entry['size'];
            if ($entry['offset'] === 0 || $size < 8 || $size > 16 * 1048576) {
                return null;
            }
            fseek($handle, (int) $entry['offset']);
            $blob = fread($handle, $size);

            return is_string($blob) && strlen($blob) === $size ? $blob : null;
        } finally {
            fclose($handle);
        }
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

    protected function freeSpace(string $dir): float|false
    {
        return @disk_free_space($dir);
    }

    /**
     * The memory-backed base for the private key file, or null when there is none. Overridable in tests.
     */
    protected function memoryBase(): ?string
    {
        return DIRECTORY_SEPARATOR === '/' && is_dir('/dev/shm') && is_writable('/dev/shm') ? '/dev/shm' : null;
    }

    /** The on-disk base, used for work folders that never hold the private key (the Windows signer gets the key on stdin). */
    protected function diskBase(): string
    {
        return storage_path('app'.DIRECTORY_SEPARATOR.'agent-releases'.DIRECTORY_SEPARATOR.'.sign');
    }

    /**
     * @param  bool  $holdsKey  the folder will hold the plaintext private key as a file: only memory-backed storage is acceptable then
     */
    private function makeWorkDir(bool $holdsKey): string
    {
        $base = $this->memoryBase();
        if ($base === null) {
            if ($holdsKey) {
                throw new RuntimeException('Signing needs memory-backed temporary storage (/dev/shm, a tmpfs) for the private key file and this server has none. The key is never written to disk: mount /dev/shm (in Docker it is there by default) and build again.');
            }
            $base = $this->diskBase();
        }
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

    /** Removes `dms-sign-*` folders older than STALE_SECONDS in both bases: what a killed process left behind (key file included). */
    protected function sweepStaleWorkDirs(): int
    {
        $removed = 0;
        $bases = array_filter([$this->memoryBase(), $this->diskBase()], fn (?string $b) => $b !== null && is_dir($b));
        foreach ($bases as $base) {
            foreach (glob($base.DIRECTORY_SEPARATOR.'dms-sign-*', GLOB_ONLYDIR) ?: [] as $dir) {
                $age = time() - (int) @filemtime($dir);
                if ($age > self::STALE_SECONDS && ! is_link($dir)) {
                    $this->removeDir($dir);
                    $removed++;
                }
            }
        }

        return $removed;
    }

    private function removeDir(string $dir): void
    {
        // scandir, not glob with brace patterns: that flag does not exist on musl (the Alpine server image), so the build failed there.
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $file = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_link($file)) {
                @unlink($file); // never write through a link: only the link goes
            } elseif (is_file($file)) {
                @file_put_contents($file, str_repeat("\0", 4096)); // a leftover key file is not readable afterwards
                @unlink($file);
            }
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

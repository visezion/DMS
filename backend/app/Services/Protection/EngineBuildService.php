<?php

namespace App\Services\Protection;

use App\Services\Agent\AgentCodeSigner;
use App\Services\Agent\SignerUnavailableException;
use App\Services\AgentBuildService;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Builds the protection engine package (DMS Freeze) on this server, from the engine source the server ships with, in exactly the
 * layout freeze/scripts/build-release.ps1 makes and the agent's engine installer expects:
 *
 *     dms-freeze-<version>-win-x64/
 *         bin/          Dms.Freeze.Service.exe, dmsfreeze.exe and the .NET runtime (self-contained), recovery/winpe/*.ps1
 *         installer/    install-engine.ps1, uninstall-engine.ps1
 *         VERSION, INSTALL.txt, dependencies.txt
 *         SHA256SUMS    every file in bin/ and installer/ (install-engine.ps1 verifies bin/ against it)
 *
 * The version is the engine's own (freeze/Directory.Build.props): it is what the engine reports after installing, and the agent
 * checks that it matches. DMS's own programs (Dms.*.exe, Dms.*.dll, dmsfreeze.exe and dmsfreeze.dll) are signed with this server's code-signing certificate before
 * SHA256SUMS is written, with the same signer and checks as agent builds. The test-signed kernel driver is never part of a server
 * build (it is built with the Windows Driver Kit, which a server does not have); a package with the driver is still uploaded by hand.
 *
 * The source is copied into a work folder first (the source folder is read-only in the Docker image, and its global.json pins an SDK
 * the image does not have), NuGet uses nuget.org only, and the work folder is removed afterwards. Nothing here touches a PC.
 */
class EngineBuildService
{
    /** DMS's own programs in bin, signed with the server's certificate; everything else is Microsoft's runtime or a NuGet package. */
    public const OWN_PROGRAMS = '/^(?:Dms\.[A-Za-z0-9_.-]+|dmsfreeze)\.(?:exe|dll)$/i';

    public const RUNTIME = 'win-x64';
    public const PLATFORM = 'windows-x64';
    public const WORK_DIR = 'engine-builds';

    /** The two programs of the engine, published into one bin folder so the .NET runtime files exist once. */
    public const PROJECTS = ['src/Dms.Freeze.Service/Dms.Freeze.Service.csproj', 'src/Dms.Freeze.Console/Dms.Freeze.Console.csproj'];

    /** Source folders the two programs need (their project references). */
    public const SOURCE_FOLDERS = ['src/Dms.Freeze.Core', 'src/Dms.Freeze.Client', 'src/Dms.Freeze.Service', 'src/Dms.Freeze.Console'];

    public const REQUIRED_FILES = ['Dms.Freeze.Service.exe', 'dmsfreeze.exe', 'Dms.Freeze.Core.dll', 'Dms.Freeze.Client.dll'];

    public const INSTALLER_FILES = ['installer/install-engine.ps1', 'installer/uninstall-engine.ps1'];

    public const RECOVERY_FILES = ['recovery/winpe/dms-recovery-runner.ps1', 'recovery/winpe/dms-recovery-loader.ps1'];

    /** Same rule as a registered release version (EngineReleaseService::validateMeta). */
    public const VERSION_PATTERN = '/^\d+\.\d+\.\d+([-+][0-9A-Za-z.-]+)?$/';

    public const BUILD_TIMEOUT_SECONDS = 1200;

    /**
     * The engine source folder: config dms.engine_build_source_path, the freeze folder next to the backend, or /var/www/freeze
     * (Docker image). It must contain the service project.
     */
    public function sourceRoot(): ?string
    {
        $candidates = array_filter([
            trim((string) config('dms.engine_build_source_path', '')),
            dirname(base_path()).DIRECTORY_SEPARATOR.'freeze',
            '/var/www/freeze',
        ], fn ($path) => $path !== '');

        foreach ($candidates as $candidate) {
            $path = rtrim((string) $candidate, '/\\');
            if (is_file($path.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'Dms.Freeze.Service'.DIRECTORY_SEPARATOR.'Dms.Freeze.Service.csproj')) {
                return realpath($path) ?: $path;
            }
        }

        return null;
    }

    /** The engine version in the source (`<Version>` of Directory.Build.props), or null when there is none or it is not a version. */
    public function sourceVersion(): ?string
    {
        $root = $this->sourceRoot();
        if ($root === null) {
            return null;
        }
        $props = @file_get_contents($root.DIRECTORY_SEPARATOR.'Directory.Build.props');
        if (! is_string($props) || preg_match('#<Version>\s*([^<\s]+)\s*</Version>#', $props, $m) !== 1) {
            return null;
        }
        $version = trim($m[1]);

        return preg_match(self::VERSION_PATTERN, $version) === 1 && strlen($version) <= 64 ? $version : null;
    }

    /**
     * Can this server build the engine? Checked before a build is offered or started.
     *
     * @return array{ok:bool,reason:?string,version:?string}
     */
    public function availability(): array
    {
        if ($this->sourceRoot() === null) {
            return ['ok' => false, 'reason' => 'The engine source is not on this server (the freeze folder next to the backend, or /var/www/freeze in the Docker image).', 'version' => null];
        }
        $version = $this->sourceVersion();
        if ($version === null) {
            return ['ok' => false, 'reason' => 'The engine source has no usable version (freeze/Directory.Build.props).', 'version' => null];
        }
        if ($this->dotnetBinary() === null) {
            return ['ok' => false, 'reason' => 'The .NET SDK (dotnet) is not installed on this server, so it cannot build the engine.', 'version' => $version];
        }

        return ['ok' => true, 'reason' => null, 'version' => $version];
    }

    /**
     * Builds the package. The zip is left in storage/app/engine-builds; the caller registers it and then calls discard().
     *
     * @return array{zip_path:string,file_name:string,version:string,sha256:string,size_bytes:int,signed_thumbprint:?string,log:string}
     */
    public function build(): array
    {
        $availability = $this->availability();
        if (! $availability['ok']) {
            throw new RuntimeException((string) $availability['reason']);
        }
        $version = (string) $availability['version'];
        $source = (string) $this->sourceRoot();
        $releaseName = 'dms-freeze-'.$version.'-'.self::RUNTIME;

        $root = storage_path('app'.DIRECTORY_SEPARATOR.self::WORK_DIR);
        $this->ensureDir($root);
        $work = $root.DIRECTORY_SEPARATOR.'work-'.Str::lower(Str::random(10));
        $log = ['Engine '.$version.' from '.$source];

        try {
            // 1. A writable copy of the source the two programs need, and a NuGet configuration with nuget.org only.
            $src = $work.DIRECTORY_SEPARATOR.'src-copy';
            $this->ensureDir($src);
            $this->copyFile($source, $src, 'Directory.Build.props');
            foreach (self::SOURCE_FOLDERS as $folder) {
                $this->copyTree($source.DIRECTORY_SEPARATOR.$this->native($folder), $src.DIRECTORY_SEPARATOR.$this->native($folder));
            }
            $nugetConfig = $work.DIRECTORY_SEPARATOR.'NuGet.Config';
            file_put_contents($nugetConfig, "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<configuration>\n  <packageSources>\n    <clear />\n    <add key=\"nuget.org\" value=\"https://api.nuget.org/v3/index.json\" />\n  </packageSources>\n</configuration>\n");

            // 2. Publish both programs into one bin folder (self-contained: the PCs need no .NET installation).
            $stage = $work.DIRECTORY_SEPARATOR.'stage'.DIRECTORY_SEPARATOR.$releaseName;
            $bin = $stage.DIRECTORY_SEPARATOR.'bin';
            $this->ensureDir($bin);
            foreach (self::PROJECTS as $project) {
                $log[] = $this->publish($src, $src.DIRECTORY_SEPARATOR.$this->native($project), $bin, $nugetConfig, $root);
            }
            foreach (self::REQUIRED_FILES as $required) {
                if (! is_file($bin.DIRECTORY_SEPARATOR.$required)) {
                    throw new RuntimeException('The engine build has no '.$required.'.');
                }
            }

            // 3. Sign DMS's own programs before anything is hashed.
            $signing = $this->signPrograms($bin, $work);
            $log[] = $signing['log'];

            // 4. Assemble the release folder like build-release.ps1.
            $this->assemble($source, $stage, $version);
            $log[] = 'Assembled '.$releaseName.' ('.$this->countFiles($stage).' files).';

            // 5. Zip it with one top folder and forward-slash names.
            $zip = $root.DIRECTORY_SEPARATOR.$releaseName.'-'.date('YmdHis').'.zip';
            $this->zipFolder($stage, $releaseName, $zip);
            $size = (int) filesize($zip);
            $sha256 = (string) hash_file('sha256', $zip);
            $log[] = 'Package '.basename($zip).' ('.number_format($size).' bytes), SHA-256 '.$sha256.'.';

            return [
                'zip_path' => $zip,
                'file_name' => $releaseName.'.zip',
                'version' => $version,
                'sha256' => $sha256,
                'size_bytes' => $size,
                'signed_thumbprint' => $signing['thumbprint'],
                'log' => implode("\n", array_filter($log, fn ($line) => trim((string) $line) !== '')),
            ];
        } finally {
            $this->removeTree($work);
        }
    }

    /** Removes a built zip once it has been registered (every organization has its own copy in the release directory). */
    public function discard(string $zipPath): void
    {
        $root = storage_path('app'.DIRECTORY_SEPARATOR.self::WORK_DIR);
        if (is_file($zipPath) && str_starts_with(realpath($zipPath) ?: $zipPath, realpath($root) ?: $root)) {
            @unlink($zipPath);
        }
    }

    // ---------------------------------------------------------------- steps (protected so tests can replace the slow ones)

    protected function publish(string $cwd, string $project, string $bin, string $nugetConfig, string $root): string
    {
        $dotnet = (string) $this->dotnetBinary();
        $command = [$dotnet, 'publish', $project, '-c', 'Release', '-r', self::RUNTIME, '--self-contained', 'true',
            '-p:PublishSingleFile=false', '-p:DebugType=none', '-p:DebugSymbols=false', '-p:TreatWarningsAsErrors=false',
            '--configfile', $nugetConfig, '--nologo', '-v', 'q', '-o', $bin];
        $process = new Process($command, $cwd, $this->environment($root));
        $process->setTimeout(self::BUILD_TIMEOUT_SECONDS);
        $process->run();
        $output = trim($process->getOutput()."\n".$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Building '.basename($project, '.csproj').' failed (exit code '.$process->getExitCode()."):\n".mb_substr($output, -4000));
        }

        return 'Built '.basename($project, '.csproj').'.';
    }

    /**
     * Signs DMS's own programs in bin (Dms.*.exe, Dms.*.dll and the engine's command line dmsfreeze.exe/.dll) with the server's
     * code-signing certificate, through the agent signer (it signs the top-level Dms.* entries of a zip and verifies every signature):
     * the files go into a small zip, are signed there and copied back. dmsfreeze.* go in under a Dms.Engine. name so the signer takes
     * them; an Authenticode signature does not depend on the file name.
     *
     * @return array{thumbprint:?string,log:string}
     */
    protected function signPrograms(string $bin, string $work): array
    {
        $names = array_values(array_filter(scandir($bin) ?: [], fn ($name) => preg_match(self::OWN_PROGRAMS, $name) === 1));
        $entry = fn (string $name): string => str_starts_with(strtolower($name), 'dms.') ? $name : 'Dms.Engine.'.$name;
        if ($names === []) {
            return ['thumbprint' => null, 'log' => 'WARNING: no DMS program files to sign were found.'];
        }
        $zipPath = $work.DIRECTORY_SEPARATOR.'to-sign.zip';
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The signing work file cannot be created.');
        }
        foreach ($names as $name) {
            $zip->addFile($bin.DIRECTORY_SEPARATOR.$name, $entry($name));
        }
        $zip->close();

        try {
            $signed = app(AgentCodeSigner::class)->signZip($zipPath);
        } catch (SignerUnavailableException $e) {
            if (config('dms.code_signing.require_signed_builds')) {
                throw new RuntimeException('Signed builds are required (DMS_REQUIRE_SIGNED_BUILDS) but this server cannot sign: '.$e->getMessage());
            }

            return ['thumbprint' => null, 'log' => 'WARNING: the engine is NOT signed: '.$e->getMessage()];
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('The signed engine files cannot be read back.');
        }
        try {
            foreach ($names as $name) {
                $bytes = $zip->getFromName($entry($name));
                if (! is_string($bytes) || file_put_contents($bin.DIRECTORY_SEPARATOR.$name, $bytes) !== strlen($bytes)) {
                    throw new RuntimeException('The signed file '.$name.' could not be copied back.');
                }
            }
        } finally {
            $zip->close();
        }

        return ['thumbprint' => $signed['thumbprint'], 'log' => 'Code signing: '.count($signed['files']).' DMS file(s) signed and verified with '.$signed['method'].' (certificate '.$signed['thumbprint'].').'];
    }

    // ---------------------------------------------------------------- package layout

    private function assemble(string $source, string $stage, string $version): void
    {
        $bin = $stage.DIRECTORY_SEPARATOR.'bin';
        foreach (self::INSTALLER_FILES as $file) {
            $this->copyFile($source, $stage, $file);
        }
        foreach (self::RECOVERY_FILES as $file) {
            // build-release.ps1 puts them next to dmsfreeze.exe: bin/recovery/winpe/.
            $target = $bin.DIRECTORY_SEPARATOR.'recovery'.DIRECTORY_SEPARATOR.'winpe';
            $this->ensureDir($target);
            if (! copy($source.DIRECTORY_SEPARATOR.$this->native($file), $target.DIRECTORY_SEPARATOR.basename($file))) {
                throw new RuntimeException('The engine source has no '.$file.'.');
            }
        }

        file_put_contents($stage.DIRECTORY_SEPARATOR.'VERSION', $version."\r\n");
        file_put_contents($stage.DIRECTORY_SEPARATOR.'INSTALL.txt', implode("\r\n", [
            'DMS Freeze engine '.$version.' ('.self::RUNTIME.'), built by the DMS server',
            'Install:   from an elevated PowerShell prompt, run  .\installer\install-engine.ps1   (add -Upgrade to replace an existing install).',
            'Uninstall: .\installer\uninstall-engine.ps1  (refuses while the computer is protected; see its help).',
            'vhdx:      the experimental certificate-free protection needs no driver. Plan the layout with  bin\dmsfreeze.exe vhdx provision --base <baseline.vhdx> --dry-run',
            'Driver:    this package has no kernel driver (a server build never has one).',
        ])."\r\n");

        $dependencies = [];
        foreach (glob($bin.DIRECTORY_SEPARATOR.'*.deps.json') ?: [] as $depsFile) {
            $deps = json_decode((string) file_get_contents($depsFile), true);
            foreach ((array) ($deps['libraries'] ?? []) as $name => $library) {
                $type = (string) ($library['type'] ?? '');
                if ($type === 'package' || $type === 'runtimepack') {
                    $dependencies[str_replace('/', ' ', (string) $name).'  ['.$type.']'] = true;
                }
            }
        }
        $dependencies = array_keys($dependencies);
        sort($dependencies, SORT_STRING);
        file_put_contents($stage.DIRECTORY_SEPARATOR.'dependencies.txt', implode("\r\n", $dependencies)."\r\n");

        $sums = [];
        foreach (['bin', 'installer'] as $folder) {
            foreach ($this->filesBelow($stage.DIRECTORY_SEPARATOR.$folder) as $file) {
                $sums[$this->relative($stage, $file)] = hash_file('sha256', $file);
            }
        }
        ksort($sums, SORT_STRING);
        $lines = [];
        foreach ($sums as $relative => $hash) {
            $lines[] = $hash.'  '.$relative;
        }
        file_put_contents($stage.DIRECTORY_SEPARATOR.'SHA256SUMS', implode("\r\n", $lines)."\r\n");
    }

    private function zipFolder(string $stage, string $topFolder, string $zipPath): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The engine package cannot be created.');
        }
        $files = $this->filesBelow($stage);
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            if (! $zip->addFile($file, $topFolder.'/'.$this->relative($stage, $file))) {
                $zip->close();
                throw new RuntimeException('The engine package cannot be written.');
            }
        }
        if (! $zip->close()) {
            throw new RuntimeException('The engine package cannot be written.');
        }
    }

    // ---------------------------------------------------------------- helpers

    protected function dotnetBinary(): ?string
    {
        $configured = trim((string) config('dms.dotnet_binary', ''));
        if ($configured !== '') {
            return is_file($configured) ? $configured : null;
        }
        $finder = new \Symfony\Component\Process\ExecutableFinder;

        return $finder->find('dotnet', null, ['/usr/share/dotnet', '/usr/bin', 'C:\\Program Files\\dotnet']);
    }

    /** @return array<string,string|false> */
    private function environment(string $root): array
    {
        $home = $root.DIRECTORY_SEPARATOR.'dotnet-home';
        $packages = $root.DIRECTORY_SEPARATOR.'nuget-packages'; // kept between builds, so a rebuild does not download everything again
        $this->ensureDir($home);
        $this->ensureDir($packages);
        $env = DIRECTORY_SEPARATOR === '\\' ? app(AgentBuildService::class)->windowsEnvironment() : [];
        $env += [
            'DOTNET_CLI_TELEMETRY_OPTOUT' => '1',
            'DOTNET_NOLOGO' => '1',
            'DOTNET_SKIP_FIRST_TIME_EXPERIENCE' => '1',
            'DOTNET_CLI_HOME' => $home,
            'NUGET_PACKAGES' => $packages,
            // No MSBuild or compiler server left running after the build: on a small server they kept about 750 MB of memory.
            'MSBUILDDISABLENODEREUSE' => '1',
            'DOTNET_CLI_USE_MSBUILD_SERVER' => '0',
            'UseSharedCompilation' => 'false',
        ];
        if (DIRECTORY_SEPARATOR !== '\\') {
            $env['HOME'] = $home;
        }

        return $env;
    }

    private function native(string $relative): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function relative(string $root, string $file): string
    {
        return str_replace('\\', '/', ltrim(substr($file, strlen($root)), '/\\'));
    }

    private function ensureDir(string $path): void
    {
        if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
            throw new RuntimeException('The folder '.$path.' cannot be created.');
        }
    }

    private function copyFile(string $fromRoot, string $toRoot, string $relative): void
    {
        $from = $fromRoot.DIRECTORY_SEPARATOR.$this->native($relative);
        $to = $toRoot.DIRECTORY_SEPARATOR.$this->native($relative);
        $this->ensureDir(dirname($to));
        if (! is_file($from) || ! copy($from, $to)) {
            throw new RuntimeException('The engine source has no '.$relative.'.');
        }
    }

    /** Copies a source folder without build output (bin/, obj/). */
    private function copyTree(string $from, string $to): void
    {
        if (! is_dir($from)) {
            throw new RuntimeException('The engine source folder '.$from.' is missing.');
        }
        $this->ensureDir($to);
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..' || in_array(strtolower($name), ['bin', 'obj'], true)) {
                continue;
            }
            $path = $from.DIRECTORY_SEPARATOR.$name;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $this->copyTree($path, $to.DIRECTORY_SEPARATOR.$name);
            } elseif (! copy($path, $to.DIRECTORY_SEPARATOR.$name)) {
                throw new RuntimeException('Copying the engine source failed at '.$path.'.');
            }
        }
    }

    /** @return list<string> */
    private function filesBelow(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function countFiles(string $dir): int
    {
        return count($this->filesBelow($dir));
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}

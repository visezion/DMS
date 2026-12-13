<?php

namespace App\Services\Printing;

use App\Models\PackageFile;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * The PaperCut client as a DMS package, made from a ZIP of the organization's own PaperCut client folder ("win", shared by
 * the PaperCut server as PCClient). DMS ships no PaperCut files.
 *
 * pc-client-admin-deploy.msi holds no files of its own: it installs the uncompressed files next to it (lib, runtime, ...).
 * So the whole folder is one archive package: the agent unpacks it to C:\ProgramData\DMS\PaperCut\<MF|NG>, runs the MSI
 * from there (it installs to C:\Program Files\PaperCut <MF|NG> Client) and adds the HKLM Run entry the MSI does not add.
 * Every path and name in the commands comes from fixed strings and the product (MF or NG), never from the upload.
 */
final class PaperCutClientBundle
{
    public const PRODUCTS = ['MF', 'NG'];
    public const MSI = 'pc-client-admin-deploy.msi';
    public const MAX_ENTRIES = 5000;

    /**
     * Checks the ZIP and reads what DMS needs from it.
     *
     * @return array{product:string,version:string,build:string,prefix:string,config:array{server-name:string,server-ip:string,server-port:string}}
     *
     * @throws \InvalidArgumentException with a message for the admin
     */
    public function inspect(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new \InvalidArgumentException('This is not a ZIP file. Zip the whole PaperCut client folder "win" and upload the ZIP.');
        }
        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new \InvalidArgumentException('The ZIP has too many files for a PaperCut client folder.');
            }
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (! self::safeEntry($name)) {
                    throw new \InvalidArgumentException('The ZIP contains a path that is not allowed. Zip the PaperCut client folder again.');
                }
                $names[strtolower($name)] = $name;
            }

            // The MSI at the top of the ZIP, or inside one folder (zipping the "win" folder itself).
            $prefix = null;
            foreach ($names as $lower => $name) {
                if ($lower === strtolower(self::MSI) || preg_match('#^[^/]+/'.preg_quote(strtolower(self::MSI), '#').'$#', $lower) === 1) {
                    $candidate = substr($name, 0, strlen($name) - strlen(self::MSI));
                    if ($prefix === null || strlen($candidate) < strlen($prefix)) {
                        $prefix = $candidate;
                    }
                }
            }
            if ($prefix === null) {
                throw new \InvalidArgumentException('The ZIP has no pc-client-admin-deploy.msi. Zip the whole client folder "win" of your PaperCut server, not a single file.');
            }
            foreach (['pc-client.exe', 'version.txt', 'config.properties'] as $required) {
                if (! isset($names[strtolower($prefix.$required)])) {
                    throw new \InvalidArgumentException('The ZIP has no "'.$required.'" next to the MSI. Zip the whole client folder "win" of your PaperCut server.');
                }
            }
            $hasLib = false;
            foreach (array_keys($names) as $lower) {
                if (str_starts_with($lower, strtolower($prefix).'lib/') || str_starts_with($lower, strtolower($prefix).'runtime/')) {
                    $hasLib = true;
                    break;
                }
            }
            if (! $hasLib) {
                throw new \InvalidArgumentException('The ZIP has the MSI but not the client files next to it (folders lib and runtime). The MSI needs them: zip the whole "win" folder.');
            }

            $version = self::properties((string) $zip->getFromName($names[strtolower($prefix.'version.txt')], 64 * 1024));
            $config = self::properties((string) $zip->getFromName($names[strtolower($prefix.'config.properties')], 256 * 1024));
        } finally {
            $zip->close();
        }

        if (preg_match('/^PaperCut (MF|NG)$/D', trim((string) ($version['name'] ?? ''))) !== 1) {
            throw new \InvalidArgumentException('version.txt does not name PaperCut MF or PaperCut NG.');
        }
        $product = substr(trim((string) $version['name']), -2);
        $parts = [];
        foreach (['version-major', 'version-minor', 'version-patch'] as $k) {
            $v = trim((string) ($version[$k] ?? ''));
            if (preg_match('/^[0-9]{1,4}$/D', $v) !== 1) {
                throw new \InvalidArgumentException('version.txt has no valid version number.');
            }
            $parts[] = $v;
        }
        $build = trim((string) ($version['version-build'] ?? ''));

        return [
            'product' => $product,
            'version' => implode('.', $parts),
            'build' => preg_match('/^[0-9]{1,9}$/D', $build) === 1 ? $build : '',
            'prefix' => $prefix,
            'config' => self::serverFrom($config),
        ];
    }

    /**
     * Stores the ZIP as a new version of the "PaperCut <MF|NG> Client" archive package.
     *
     * @param  array{product:string,version:string,build:string,prefix:string}  $info  from inspect()
     *
     * @throws \InvalidArgumentException when this version was uploaded before
     */
    public function store(string $path, array $info): PackageVersion
    {
        $product = $info['product'];
        if (! in_array($product, self::PRODUCTS, true)) {
            throw new \InvalidArgumentException('Unknown PaperCut product.');
        }
        $slug = 'papercut-'.strtolower($product).'-client';

        return DB::transaction(function () use ($path, $info, $product, $slug): PackageVersion {
            $package = PackageModel::query()->firstOrCreate(['slug' => $slug], [
                'id' => (string) Str::uuid(),
                'name' => 'PaperCut '.$product.' Client',
                'publisher' => 'PaperCut Software',
                'package_type' => 'archive_bundle',
            ]);
            if ($package->package_type !== 'archive_bundle') {
                throw new \InvalidArgumentException('Another package already uses the name "'.$slug.'". Rename that package first.');
            }
            if (PackageVersion::query()->where('package_id', $package->id)->where('version', $info['version'])->exists()) {
                throw new \InvalidArgumentException('PaperCut "'.$product.' Client '.$info['version'].'" is already uploaded.');
            }

            $version = PackageVersion::query()->create([
                'id' => (string) Str::uuid(),
                'package_id' => $package->id,
                'version' => $info['version'],
                'channel' => 'stable',
                'install_args' => [
                    'extract_to' => self::sourceDir($product),
                    'strip_top_level' => $info['prefix'] !== '',
                    'clean_target' => true,
                    'post_install_command' => self::installCommand($product, $info['version']),
                    'papercut_client' => ['product' => $product, 'build' => $info['build']],
                ],
                // remove_path '' on purpose: otherwise the archive uninstall deletes the unpacked folder before the command runs.
                'uninstall_args' => ['command' => self::uninstallCommand($product), 'remove_path' => ''],
                'detection_rules' => self::detection($product, $info['version']),
            ]);

            $fileName = 'papercut-'.strtolower($product).'-client-'.$info['version'].'.zip';
            $relative = 'package-artifacts/'.$package->id.'/'.$version->id.'/'.Str::uuid().'_'.$fileName;
            $stream = fopen($path, 'rb');
            try {
                Storage::put($relative, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            PackageFile::query()->create([
                'id' => (string) Str::uuid(),
                'package_version_id' => $version->id,
                'file_name' => $fileName,
                'source_uri' => 'uploaded://'.$relative,
                'size_bytes' => (int) filesize($path),
                'sha256' => strtolower((string) hash_file('sha256', $path)),
                'signature_metadata' => ['storage_path' => $relative],
            ]);

            return $version;
        });
    }

    /** True when the version is a PaperCut client package made here. */
    public static function isClientVersion(?PackageVersion $version): bool
    {
        return $version !== null && is_array($version->install_args) && is_array($version->install_args['papercut_client'] ?? null);
    }

    public static function sourceDir(string $product): string
    {
        return 'C:\\ProgramData\\DMS\\PaperCut\\'.$product;
    }

    public static function installDir(string $product): string
    {
        return 'C:\\Program Files\\PaperCut '.$product.' Client';
    }

    public static function clientExe(string $product): string
    {
        return self::installDir($product).'\\pc-client.exe';
    }

    /** The Run value name, the one PaperCut's own installer uses. */
    public static function runValueName(string $product): string
    {
        return 'PaperCut '.$product.' Client';
    }

    /** Where DMS notes the client version it installed (pc-client.exe has no version resource, so a file check cannot tell versions apart). */
    public const MARKER_KEY = 'HKLM\\SOFTWARE\\DMS\\PaperCut';

    /**
     * The detection rule: the version marker the install writes only when pc-client.exe is really there. A newer upload then
     * installs over the older version instead of being skipped as "already installed".
     *
     * @return array{type:string,path:string,name:string,expected:string}
     */
    public static function detection(string $product, string $version): array
    {
        return ['type' => 'registry', 'path' => self::MARKER_KEY, 'name' => $product, 'expected' => $version];
    }

    /**
     * Run after unpacking (cmd.exe /c). Refuses a PC that has the older 32-bit client (it would end up with two clients), installs
     * the MSI silently with a log, then - only when pc-client.exe is there - adds the autostart entry the MSI does not add and the
     * version marker. The first check is in its own parentheses: cmd skips the rest of the line after a false "if" otherwise.
     * "&" and not "&&": msiexec 3010 (restart needed) is a success; the detection check afterwards decides.
     */
    public static function installCommand(string $product, string $version): string
    {
        $old = 'C:\\Program Files (x86)\\PaperCut '.$product.' Client\\pc-client.exe';
        $exe = self::clientExe($product);
        $src = self::sourceDir($product);

        return '(if exist "'.$old.'" (echo An older PaperCut '.$product.' Client is installed in Program Files x86 on this PC. Remove it in Settings, Apps first. & exit /b 1))'
            .' & msiexec.exe /i "'.$src.'\\'.self::MSI.'" /qn /norestart /l*v "'.$src.'-install.log"'
            .' & if exist "'.$exe.'" (reg.exe add "HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Run" /v "'.self::runValueName($product).'" /t REG_SZ /d "\\"'.$exe.'\\" /silent" /f /reg:64'
            .' & reg.exe add "'.self::MARKER_KEY.'" /v "'.$product.'" /t REG_SZ /d "'.$version.'" /f /reg:64)';
    }

    /**
     * Removes the autostart entry and the marker, stops the running clients (their files are in use) and uninstalls the MSI by its
     * product code from the registry (so it works even when the unpacked folder is gone). Fails when pc-client.exe is still there:
     * the agent's archive uninstall only looks at the exit code.
     */
    public static function uninstallCommand(string $product): string
    {
        $exe = self::clientExe($product);
        $src = self::sourceDir($product);
        $name = 'PaperCut '.$product.' Client';

        return 'reg.exe delete "HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Run" /v "'.self::runValueName($product).'" /f /reg:64'
            .' & reg.exe delete "'.self::MARKER_KEY.'" /v "'.$product.'" /f /reg:64'
            .' & taskkill.exe /f /im pc-client.exe'
            .' & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "Get-ChildItem \'HKLM:\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Uninstall\' | Get-ItemProperty | Where-Object { $_.DisplayName -eq \''.$name.'\' -and $_.WindowsInstaller -eq 1 } | ForEach-Object { Start-Process msiexec.exe -ArgumentList \'/x\', $_.PSChildName, \'/qn\', \'/norestart\' -Wait }"'
            .' & if exist "'.$exe.'" (echo '.$name.' is still installed on this PC. & exit /b 1) else (rmdir /s /q "'.$src.'" 2>nul & exit /b 0)';
    }

    /**
     * The server settings from a config.properties, checked like the ones DMS sends (empty strings when absent or invalid).
     *
     * @param  array<string,string>  $config
     * @return array{server-name:string,server-ip:string,server-port:string}
     */
    public static function serverFrom(array $config): array
    {
        $name = trim((string) ($config['server-name'] ?? ''));
        $ip = trim((string) ($config['server-ip'] ?? ''));
        $port = trim((string) ($config['server-port'] ?? ''));

        return [
            'server-name' => $name !== '' && PrintingRules::host($name) ? $name : '',
            'server-ip' => $ip !== '' && PrintingRules::host($ip) ? $ip : '',
            'server-port' => preg_match('/^[0-9]{1,5}$/D', $port) === 1 && PrintingRules::port($port) ? $port : '',
        ];
    }

    /**
     * key=value lines (Java properties: # and ! comments, = or :); later keys win.
     *
     * @return array<string,string>
     */
    public static function properties(string $text): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            if (preg_match('/^\s*([^\s=:#!][^\s=:]*)\s*[=:]\s*(.*?)\s*$/D', $line, $m) === 1) {
                $out[$m[1]] = $m[2];
            }
        }

        return $out;
    }

    private static function safeEntry(string $name): bool
    {
        if ($name === '' || str_contains($name, '\\') || str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
            return false;
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }

        return true;
    }
}

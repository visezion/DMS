<?php

namespace App\Services\Packages;

/**
 * Recognises a downloaded Windows installer from its bytes and suggests how to install it silently. It only reads the file: nothing
 * is executed on the server. The suggestion is shown to the admin, who confirms or changes it before a package is created.
 *
 *  MSI (OLE compound file)          msiexec        /qn /norestart
 *  Inno Setup                       exe            /VERYSILENT /SUPPRESSMSGBOXES /NORESTART /SP-
 *  NSIS (Nullsoft)                  exe            /S
 *  WiX Burn bundle                  exe            /quiet /norestart
 *  Squirrel (Electron apps)         exe            --silent
 *  anything else                    exe            no suggestion: the admin types the vendor's silent switches
 */
final class InstallerInspector
{
    /** How much of an EXE is searched for installer markers (they sit in the first megabytes or in the overlay header). */
    private const SCAN_BYTES = 8 * 1024 * 1024;

    private const FRAMEWORKS = [
        'inno' => ['markers' => ['Inno Setup Setup Data', 'Inno Setup'], 'label' => 'Inno Setup', 'silent' => '/VERYSILENT /SUPPRESSMSGBOXES /NORESTART /SP-'],
        'nsis' => ['markers' => ['Nullsoft.NSIS', 'NullsoftInst', 'Nullsoft Install System'], 'label' => 'NSIS (Nullsoft)', 'silent' => '/S'],
        'wix_burn' => ['markers' => ['.wixburn', 'WixBundle'], 'label' => 'WiX Burn bundle', 'silent' => '/quiet /norestart'],
        'squirrel' => ['markers' => ['SquirrelSetup', 'Squirrel.Windows'], 'label' => 'Squirrel', 'silent' => '--silent'],
    ];

    /**
     * @return array{kind:string,framework:?string,framework_label:?string,silent_args:?string,name:string,version:?string}
     *         kind is msi, exe, zip or unknown
     */
    public static function inspect(string $path, string $fileName): array
    {
        [$name, $version] = self::nameAndVersion($fileName);
        $result = ['kind' => 'unknown', 'framework' => null, 'framework_label' => null, 'silent_args' => null, 'name' => $name, 'version' => $version];

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return $result;
        }
        $head = (string) fread($handle, self::SCAN_BYTES);
        fclose($handle);

        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return ['kind' => 'msi', 'framework' => 'msi', 'framework_label' => 'Windows Installer (MSI)', 'silent_args' => '/qn /norestart'] + $result;
        }
        if (str_starts_with($head, "PK\x03\x04")) {
            return ['kind' => 'zip'] + $result;
        }
        if (! str_starts_with($head, 'MZ')) {
            return $result;
        }

        foreach (self::FRAMEWORKS as $key => $framework) {
            foreach ($framework['markers'] as $marker) {
                if (str_contains($head, $marker)) {
                    return ['kind' => 'exe', 'framework' => $key, 'framework_label' => $framework['label'], 'silent_args' => $framework['silent']] + $result;
                }
            }
        }

        return ['kind' => 'exe'] + $result;
    }

    /**
     * A readable name and a version from the file name: "vlc-3.0.21-win64.msi" gives "vlc" and "3.0.21",
     * "Firefox Setup 128.0.3.exe" gives "Firefox Setup" and "128.0.3".
     *
     * @return array{0:string,1:?string}
     */
    public static function nameAndVersion(string $fileName): array
    {
        $base = (string) preg_replace('/\.(msi|exe|zip|msix)$/i', '', basename($fileName));
        $version = null;
        if (preg_match('/(?<![0-9])(\d+(?:\.\d+){1,3})(?![0-9])/', $base, $m, PREG_OFFSET_CAPTURE) === 1) {
            $version = $m[1][0];
            $base = substr($base, 0, (int) $m[1][1]);
        }
        $base = (string) preg_replace('/\b(x64|x86|win64|win32|amd64|arm64|setup|installer|64bit|32bit)\b/i', ' ', $base);
        $name = trim((string) preg_replace('/[\s_.-]+/', ' ', $base));

        return [$name !== '' ? mb_substr(ucfirst($name), 0, 120) : 'New app', $version];
    }
}

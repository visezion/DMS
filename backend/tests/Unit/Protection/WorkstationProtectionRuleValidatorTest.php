<?php

namespace Tests\Unit\Protection;

use App\Services\Protection\ExclusionPolicy;
use App\Services\Protection\WorkstationProtectionRuleValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkstationProtectionRuleValidatorTest extends TestCase
{
    private function validator(): WorkstationProtectionRuleValidator
    {
        return new WorkstationProtectionRuleValidator();
    }

    /**
     * The example from contract section 3.
     *
     * @return array<string,mixed>
     */
    private function contractExample(): array
    {
        return [
            'provider' => 'auto',
            'volumes' => [['volume' => 'C:', 'protect' => true]],
            'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584],
            'file_exclusions' => [],
            'registry_exclusions' => [],
            'exclusion_presets' => ['dms_agent_state', 'domain_trust'],
            'persistent_spaces' => [],
            'disable_fast_startup' => true,
            'initial_mode' => 'frozen',
        ];
    }

    public function test_the_contract_example_is_valid_and_normalises_to_itself(): void
    {
        $result = $this->validator()->validate($this->contractExample());

        $this->assertTrue($result['valid'], json_encode($result['errors']));
        $this->assertSame($this->contractExample(), $result['config']);
        $this->assertNull($this->validator()->firstError($this->contractExample()));
    }

    public function test_an_empty_config_is_valid_because_every_setting_has_an_engine_default(): void
    {
        $this->assertTrue($this->validator()->validate([])['valid']);
    }

    public function test_every_setting_is_optional_and_unknown_settings_are_rejected(): void
    {
        $this->assertTrue($this->validator()->validate(['provider' => 'uwf'])['valid']);

        $result = $this->validator()->validate(['provider' => 'uwf', 'mystery' => 1]);
        $this->assertFalse($result['valid']);
        $this->assertSame('unknown_key', $result['errors'][0]['code']);
        $this->assertSame('mystery', $result['errors'][0]['path']);
        $this->assertSame([], $result['config'], 'an invalid config yields no normalised copy');
    }

    /**
     * @return array<string,array{0:mixed,1:string}>
     */
    public static function invalidConfigs(): array
    {
        return [
            'not an object' => [['a', 'b'], 'config'],
            'provider unknown' => [['provider' => 'deepfreeze'], 'provider'],
            'provider not a string' => [['provider' => 1], 'provider'],
            'volumes empty' => [['volumes' => []], 'volumes'],
            'volumes not a list' => [['volumes' => ['volume' => 'C:']], 'volumes'],
            'volume bad letter' => [['volumes' => [['volume' => 'C:\\']]], 'volumes.0.volume'],
            'volume duplicate' => [['volumes' => [['volume' => 'C:'], ['volume' => 'c:']]], 'volumes.1.volume'],
            'volume protect not bool' => [['volumes' => [['volume' => 'C:', 'protect' => 'yes']]], 'volumes.0.protect'],
            'volume unknown key' => [['volumes' => [['volume' => 'C:', 'size' => 5]]], 'volumes.0'],
            'overlay type' => [['overlay' => ['type' => 'tape']], 'overlay.type'],
            'overlay too small' => [['overlay' => ['max_size_mb' => 64]], 'overlay.max_size_mb'],
            'overlay too large' => [['overlay' => ['max_size_mb' => 2000000]], 'overlay.max_size_mb'],
            'overlay float size' => [['overlay' => ['max_size_mb' => 4096.5]], 'overlay.max_size_mb'],
            'overlay string size' => [['overlay' => ['max_size_mb' => '4096']], 'overlay.max_size_mb'],
            'warning above critical' => [['overlay' => ['warning_threshold_mb' => 3600, 'critical_threshold_mb' => 3000]], 'overlay.warning_threshold_mb'],
            'warning equals critical' => [['overlay' => ['warning_threshold_mb' => 3000, 'critical_threshold_mb' => 3000]], 'overlay.warning_threshold_mb'],
            'critical above max' => [['overlay' => ['max_size_mb' => 1000, 'critical_threshold_mb' => 2000]], 'overlay.critical_threshold_mb'],
            'overlay unknown key' => [['overlay' => ['speed' => 1]], 'overlay'],
            'exclusions not list' => [['file_exclusions' => 'C:\\Data'], 'file_exclusions'],
            'exclusion not string' => [['file_exclusions' => [5]], 'file_exclusions.0'],
            'exclusion blank' => [['registry_exclusions' => ['  ']], 'registry_exclusions.0'],
            'preset unknown' => [['exclusion_presets' => ['everything']], 'exclusion_presets.0'],
            'fast startup not bool' => [['disable_fast_startup' => 'true'], 'disable_fast_startup'],
            'initial mode unknown' => [['initial_mode' => 'thawed_restarts'], 'initial_mode'],
            'space without label' => [['persistent_spaces' => [['size_mb' => 1024]]], 'persistent_spaces.0.label'],
            'space size too small' => [['persistent_spaces' => [['label' => 'D', 'size_mb' => 10]]], 'persistent_spaces.0.size_mb'],
            'space on C:' => [['persistent_spaces' => [['label' => 'D', 'size_mb' => 1024, 'drive_letter' => 'C']]], 'persistent_spaces.0.drive_letter'],
            'space duplicate letter' => [['persistent_spaces' => [['label' => 'A', 'size_mb' => 1024, 'drive_letter' => 'P'], ['label' => 'B', 'size_mb' => 1024, 'drive_letter' => 'p:']]], 'persistent_spaces.1.drive_letter'],
            'space duplicate id' => [['persistent_spaces' => [['id' => 'x', 'label' => 'A', 'size_mb' => 1024], ['id' => 'x', 'label' => 'B', 'size_mb' => 1024]]], 'persistent_spaces.1.id'],
            'space bad id' => [['persistent_spaces' => [['id' => 'bad id!', 'label' => 'A', 'size_mb' => 1024]]], 'persistent_spaces.0.id'],
        ];
    }

    #[DataProvider('invalidConfigs')]
    public function test_invalid_configs_are_rejected_with_the_offending_path(mixed $config, string $expectedPath): void
    {
        $result = $this->validator()->validate($config);

        $this->assertFalse($result['valid']);
        $this->assertContains($expectedPath, array_column($result['errors'], 'path'), json_encode($result['errors']));
        $this->assertStringStartsWith('workstation_protection:', (string) $this->validator()->firstError($config));
    }

    public function test_normalisation_cleans_values_and_removes_duplicate_exclusions(): void
    {
        $result = $this->validator()->validate([
            'volumes' => [['volume' => ' c: ']],
            'file_exclusions' => ['C:\\Data\\Cache', 'c:\\data\\cache', 'C:/Data/Cache/', 'D:\\Projects\\Output'],
            'registry_exclusions' => ['HKLM\\SOFTWARE\\Vendor', 'hklm/software/vendor', 'HKEY_LOCAL_MACHINE\\SOFTWARE\\Vendor'],
            'exclusion_presets' => ['domain_trust', 'domain_trust', 'dms_agent_state'],
            'persistent_spaces' => [['label' => ' Student data ', 'size_mb' => 2048, 'drive_letter' => 'p', 'hidden' => true]],
        ]);

        $this->assertTrue($result['valid'], json_encode($result['errors']));
        $this->assertSame([['volume' => 'C:', 'protect' => true]], $result['config']['volumes']);
        $this->assertSame(['C:\\Data\\Cache', 'D:\\Projects\\Output'], $result['config']['file_exclusions']);
        $this->assertSame(['HKLM\\SOFTWARE\\Vendor'], $result['config']['registry_exclusions']);
        $this->assertSame(['domain_trust', 'dms_agent_state'], $result['config']['exclusion_presets']);
        $this->assertEquals([['label' => 'Student data', 'size_mb' => 2048, 'drive_letter' => 'P:', 'hidden' => true]], $result['config']['persistent_spaces']);
    }

    // ------------------------------------------------------------------------------------------------
    // Exclusion deny-list (server-side mirror of the engine's exclusion_denied)
    // ------------------------------------------------------------------------------------------------

    /**
     * @return array<string,array{0:string}>
     */
    public static function deniedFileExclusions(): array
    {
        return [
            'volume root' => ['C:\\'],
            'volume root without slash' => ['D:'],
            'windows' => ['C:\\Windows'],
            'windows lower case' => ['c:\\windows'],
            'windows trailing slash' => ['C:\\Windows\\'],
            'system32' => ['C:\\Windows\\System32'],
            'file inside system32' => ['C:\\Windows\\System32\\drivers\\etc\\hosts'],
            'driver store' => ['C:\\Windows\\System32\\DriverStore\\FileRepository'],
            'windows temp (inside \\Windows)' => ['C:\\Windows\\Temp'],
            'forward slashes' => ['C:/Windows/System32'],
            'doubled separators' => ['C:\\\\Windows\\\\System32'],
            'env var systemroot' => ['%SystemRoot%\\System32'],
            'env var windir' => ['%WINDIR%'],
            'drive-less style via env systemdrive' => ['%SystemDrive%\\Windows'],
            'program files root' => ['C:\\Program Files'],
            'program files x86 root' => ['C:\\Program Files (x86)\\'],
            'env programfiles root' => ['%ProgramFiles%'],
            'programdata root' => ['C:\\ProgramData'],
            'users root' => ['C:\\Users'],
            'user profile root' => ['C:\\Users\\alice'],
            'user profile root trailing' => ['C:\\Users\\alice\\'],
            'dms security folder' => ['C:\\ProgramData\\DMS\\Security'],
            'inside dms security folder' => ['C:\\ProgramData\\DMS\\Security\\keys'],
            'dms agent binaries' => ['C:\\Program Files\\DMS Agent'],
            'inside dms agent binaries' => ['C:\\Program Files\\DMS Agent\\bin'],
            'dms freeze binaries' => ['C:\\Program Files\\DMS Freeze\\Dms.Freeze.Service.exe'],
            'boot folder' => ['C:\\Boot'],
            'efi folder' => ['C:\\EFI\\Microsoft'],
            'recovery' => ['C:\\Recovery'],
            'system volume information' => ['C:\\System Volume Information'],
            'pagefile' => ['C:\\pagefile.sys'],
            'hiberfil' => ['C:\\hiberfil.sys'],
            'pagefile on another volume folder' => ['D:\\Swap\\pagefile.sys'],
            'swapfile' => ['E:\\swapfile.sys'],
            'user registry hive' => ['C:\\Users\\alice\\NTUSER.DAT'],
            'user registry hive lower case' => ['c:\\users\\alice\\ntuser.dat'],
            'user class hive' => ['C:\\Users\\alice\\AppData\\Local\\Microsoft\\Windows\\UsrClass.dat'],
            'hive copied elsewhere' => ['D:\\Profiles\\bob\\NTUSER.DAT'],
            'bootstat' => ['D:\\Boot\\BOOTSTAT.DAT'],
            'bootstat in windows' => ['C:\\Windows\\bootstat.dat'],
            'parent traversal' => ['C:\\Data\\..\\Windows'],
            'relative path' => ['Data\\Cache'],
            'bare relative' => ['cache'],
            'unc path' => ['\\\\server\\share\\data'],
            'device path' => ['\\\\?\\C:\\Data'],
            'wildcard' => ['C:\\Data\\*'],
            'question mark' => ['C:\\Data\\file?.txt'],
            'pipe' => ['C:\\Data|bad'],
            'unresolved env var' => ['%LOCALAPPDATA%\\Cache'],
            'empty' => ['   '],
            // Spellings Windows resolves to a denied path; the engine normalises them the same way.
            'trailing dot' => ['C:\\Windows.'],
            'trailing dot and space in a middle segment' => ['C:\\Windows. \\System32'],
            'trailing dots on a hive' => ['C:\\Users\\alice\\NTUSER.DAT..'],
            'alternate data stream' => ['C:\\Windows::$DATA'],
            'alternate data stream on a file' => ['C:\\Data\\notes.txt:hidden'],
            '8.3 short name of program files' => ['C:\\PROGRA~1\\DMS Agent'],
            '8.3 short name of windows' => ['c:\\window~1\\system32'],
            'segment of dots only' => ['C:\\Data\\...\\Cache'],
            'segment of a dot and a space' => ['C:\\Data\\. \\Cache'],
        ];
    }

    public function test_trailing_dots_and_spaces_are_ignored_when_detecting_duplicates(): void
    {
        $result = $this->validator()->validate(['file_exclusions' => ['C:\\Data\\Cache', 'C:\\Data\\Cache.', 'C:\\Data\\Cache. \\']]);

        $this->assertTrue($result['valid'], json_encode($result['errors']));
        $this->assertSame(['C:\\Data\\Cache'], $result['config']['file_exclusions']);
    }

    #[DataProvider('deniedFileExclusions')]
    public function test_dangerous_file_exclusions_are_denied(string $path): void
    {
        $this->assertNotNull(ExclusionPolicy::denyFileExclusion($path), "Expected [$path] to be denied");

        $result = $this->validator()->validate(['file_exclusions' => [$path]]);
        $this->assertFalse($result['valid']);
        $this->assertSame('file_exclusions.0', $result['errors'][0]['path']);
        $this->assertContains($result['errors'][0]['code'], ['exclusion_denied', 'invalid_value'], 'denied exclusions use the contract error code');
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function allowedFileExclusions(): array
    {
        return [
            'application data folder' => ['C:\\ProgramData\\Vendor\\Cache'],
            'dms agent state' => ['C:\\ProgramData\\DMS\\Logs'],
            'dms data' => ['C:\\ProgramData\\DMS\\State'],
            'other volume folder' => ['D:\\Projects\\Output'],
            'user documents sub-folder' => ['C:\\Users\\alice\\Documents\\Work'],
            'public folder sub-folder' => ['C:\\Users\\Public\\Shared'],
            'application folder below program files' => ['C:\\Program Files\\Vendor\\Data'],
            'single file' => ['C:\\Data\\settings.ini'],
            'file whose name merely contains a denied name' => ['C:\\Data\\my-pagefile.sys.txt'],
            'hive-like name in a folder name' => ['C:\\Data\\NTUSER.DAT.backup\\notes.txt'],
            'env var programdata' => ['%ProgramData%\\Vendor\\Cache'],
            'lowercase drive' => ['d:\\scratch'],
            'trailing dot on an allowed folder' => ['C:\\Data\\Vendor.'],
            'tilde that is not a short name' => ['C:\\Data\\~cache\\backup~old'],
            'dotted file name' => ['C:\\Data\\archive.tar.gz'],
        ];
    }

    #[DataProvider('allowedFileExclusions')]
    public function test_reasonable_file_exclusions_are_allowed(string $path): void
    {
        $this->assertNull(ExclusionPolicy::denyFileExclusion($path), "Expected [$path] to be allowed");
        $this->assertTrue($this->validator()->validate(['file_exclusions' => [$path]])['valid']);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function deniedRegistryExclusions(): array
    {
        return [
            'hklm root' => ['HKLM'],
            'hklm software hive root' => ['HKLM\\SOFTWARE'],
            'hklm system' => ['HKLM\\SYSTEM'],
            'services key' => ['HKLM\\SYSTEM\\CurrentControlSet\\Services'],
            'a single service' => ['HKLM\\SYSTEM\\CurrentControlSet\\Services\\Spooler'],
            'control set 001' => ['HKLM\\SYSTEM\\ControlSet001\\Services'],
            'session manager' => ['HKLM\\SYSTEM\\CurrentControlSet\\Control\\Session Manager'],
            'sam' => ['HKLM\\SAM\\SAM\\Domains'],
            'security hive' => ['HKLM\\SECURITY\\Policy\\Secrets'],
            'bcd' => ['HKLM\\BCD00000000\\Objects'],
            'run key' => ['HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Run'],
            'run key lower case' => ['hklm\\software\\microsoft\\windows\\currentversion\\run'],
            'runonce' => ['HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\RunOnce'],
            'wow64 run' => ['HKLM\\SOFTWARE\\WOW6432Node\\Microsoft\\Windows\\CurrentVersion\\Run'],
            'below run' => ['HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Run\\Updater'],
            'hkcu run' => ['HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Run'],
            'hkcu runonce' => ['HKEY_CURRENT_USER\\Software\\Microsoft\\Windows\\CurrentVersion\\RunOnce'],
            'winlogon' => ['HKLM\\SOFTWARE\\Microsoft\\Windows NT\\CurrentVersion\\Winlogon'],
            'below winlogon' => ['HKLM\\SOFTWARE\\Microsoft\\Windows NT\\CurrentVersion\\Winlogon\\Notify'],
            'image file execution options' => ['HKLM\\SOFTWARE\\Microsoft\\Windows NT\\CurrentVersion\\Image File Execution Options\\notepad.exe'],
            'hkcu root' => ['HKCU'],
            'hkcu software' => ['HKCU\\Software'],
            'unsupported hive hkcr' => ['HKCR\\Directory'],
            'unsupported hive hkcc' => ['HKCC\\System'],
            'no hive' => ['SOFTWARE\\Vendor\\App'],
            'dot dot' => ['HKLM\\SOFTWARE\\Vendor\\..\\Microsoft'],
            'wildcard' => ['HKLM\\SOFTWARE\\Vend*'],
            'empty' => [''],
        ];
    }

    #[DataProvider('deniedRegistryExclusions')]
    public function test_dangerous_registry_exclusions_are_denied(string $path): void
    {
        $this->assertNotNull(ExclusionPolicy::denyRegistryExclusion($path), "Expected [$path] to be denied");

        $result = $this->validator()->validate(['registry_exclusions' => [$path]]);
        $this->assertFalse($result['valid']);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function allowedRegistryExclusions(): array
    {
        return [
            'dms key from the existing catalog' => ['HKLM\\SOFTWARE\\DMS'],
            'vendor application key' => ['HKLM\\SOFTWARE\\Vendor\\App'],
            'hkcu application key' => ['HKCU\\Software\\Vendor\\App'],
            'long name' => ['HKEY_LOCAL_MACHINE\\SOFTWARE\\Vendor'],
            'hku default profile key' => ['HKU\\.DEFAULT\\Software\\Vendor'],
        ];
    }

    #[DataProvider('allowedRegistryExclusions')]
    public function test_reasonable_registry_exclusions_are_allowed(string $path): void
    {
        $this->assertNull(ExclusionPolicy::denyRegistryExclusion($path), "Expected [$path] to be allowed");
        $this->assertTrue($this->validator()->validate(['registry_exclusions' => [$path]])['valid']);
    }

    public function test_too_many_exclusions_are_rejected(): void
    {
        $paths = array_map(fn ($i) => "D:\\Data\\Folder$i", range(1, 501));

        $result = $this->validator()->validate(['file_exclusions' => $paths]);

        $this->assertFalse($result['valid']);
        $this->assertSame('too_many', $result['errors'][0]['code']);
    }

    public function test_one_denied_entry_among_valid_ones_rejects_the_whole_rule(): void
    {
        $result = $this->validator()->validate([
            'file_exclusions' => ['D:\\Projects\\Output', 'C:\\Windows\\System32', 'D:\\Other'],
        ]);

        $this->assertFalse($result['valid']);
        $this->assertSame(['file_exclusions.1'], array_column($result['errors'], 'path'));
        $this->assertSame([], $result['config']);
    }
}

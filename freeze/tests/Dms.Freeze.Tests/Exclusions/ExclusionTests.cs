using Dms.Freeze.Core;
using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Exclusions;

public class PathNormalizerTests
{
    private readonly FakePlatform _platform = new();
    private readonly FakeFileSystem _fs = new();

    private string Normalize(string raw) => PathNormalizer.NormalizeFile(raw, _platform, _fs).Text;

    [Theory]
    [InlineData(@"C:\Windows\System32")]
    [InlineData(@"c:\windows\system32")]
    [InlineData(@"C:/Windows/System32")]
    [InlineData(@"C:\Windows\System32\")]
    [InlineData(@"C:\Windows\System32\\")]
    [InlineData(@"C:\\Windows\\\System32")]
    [InlineData(@"C:\Windows\.\System32")]
    [InlineData(@"C:\Windows\Temp\..\System32")]
    [InlineData(@"C:\Windows\System32.")]
    [InlineData(@"C:\Windows\System32 ")]
    [InlineData(@"C:\Windows.\System32")]
    [InlineData(@"\\?\C:\Windows\System32")]
    [InlineData(@"\\.\C:\Windows\System32")]
    [InlineData(@"\??\C:\Windows\System32")]
    [InlineData(@"%SystemRoot%\System32")]
    [InlineData(@"%windir%\system32")]
    [InlineData(@"  C:\Windows\System32  ")]
    public void Equivalent_spellings_normalise_to_one_canonical_path(string raw)
    {
        string normalized = Normalize(raw);
        Assert.Equal(@"C:\Windows\System32", normalized, ignoreCase: true);
        Assert.StartsWith("C:", normalized);
    }

    [Fact]
    public void The_drive_letter_is_upper_cased_and_segment_case_is_preserved()
    {
        Assert.Equal(@"D:\Data\MyFolder", Normalize(@"d:\Data\MyFolder"));
    }

    [Theory]
    [InlineData("C:", @"C:\")]
    [InlineData(@"C:\", @"C:\")]
    [InlineData(@"c:\\", @"C:\")]
    [InlineData(@"C:\Windows\..", @"C:\")]
    public void Volume_roots_normalise_to_the_root(string raw, string expected) => Assert.Equal(expected, Normalize(raw));

    [Theory]
    [InlineData("")]
    [InlineData("   ")]
    [InlineData(@"\Windows")]
    [InlineData(@"C:Windows")]
    [InlineData(@"Windows\System32")]
    [InlineData(@"\\server\share\folder")]
    [InlineData(@"\\?\UNC\server\share\folder")]
    [InlineData(@"\\?\Volume{12345678-1234-1234-1234-123456789012}\Windows")]
    [InlineData(@"C:\Windows\System32::$DATA")]
    [InlineData(@"C:\a:stream")]
    [InlineData(@"C:\foo*")]
    [InlineData(@"C:\fo?o")]
    [InlineData(@"C:\a|b")]
    [InlineData(@"C:\a<b")]
    [InlineData("C:\\a\tb")]
    [InlineData(@"C:\..")]
    [InlineData(@"C:\..\..\Windows")]
    [InlineData(@"C:\Windows\...")]
    [InlineData(@"%DOESNOTEXIST%\x")]
    [InlineData(@"%SystemRoot\x")]
    public void Anything_that_cannot_be_normalised_with_confidence_is_an_invalid_request(string raw)
    {
        FreezeException ex = Assert.Throws<FreezeException>(() => Normalize(raw));
        Assert.Equal(ErrorCodes.InvalidRequest, ex.Code);
    }

    [Fact]
    public void A_null_path_is_an_invalid_request()
    {
        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => PathNormalizer.NormalizeFile(null, _platform, _fs)).Code);
    }

    [Fact]
    public void An_over_long_path_is_rejected()
    {
        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => Normalize(@"C:\" + new string('a', 2000))).Code);
    }

    [Fact]
    public void Paths_through_a_junction_or_symlink_are_denied_because_the_target_cannot_be_checked()
    {
        _fs.ReparsePoints.Add(@"C:\Users\Public\link");
        FreezeException ex = Assert.Throws<FreezeException>(() => Normalize(@"C:\Users\Public\link\inner"));
        Assert.Equal(ErrorCodes.ExclusionDenied, ex.Code);
    }

    [Fact]
    public void Short_names_are_expanded_when_they_can_be_resolved()
    {
        _fs.ShortNames[@"C:\PROGRA~1"] = @"C:\Program Files";
        Assert.Equal(@"C:\Program Files\DMS", Normalize(@"C:\PROGRA~1\DMS"));
        Assert.Equal(@"C:\Program Files\DMS", Normalize(@"c:\progra~1\dms"), ignoreCase: true);
    }

    [Fact]
    public void A_short_looking_name_that_cannot_be_resolved_is_rejected()
    {
        FreezeException ex = Assert.Throws<FreezeException>(() => Normalize(@"C:\PROGRA~9\x"));
        Assert.Equal(ErrorCodes.InvalidRequest, ex.Code);
        Assert.Contains("short", ex.Message, StringComparison.OrdinalIgnoreCase);
    }

    [Fact]
    public void A_genuine_long_name_that_merely_looks_like_8_3_is_accepted_when_it_exists()
    {
        _fs.WithDirectory(@"C:\my~1");
        Assert.Equal(@"C:\my~1", Normalize(@"C:\my~1"));
    }

    [Fact]
    public void Volume_relative_form_starts_with_a_backslash()
    {
        Assert.Equal(@"\ProgramData\DMS", PathNormalizer.NormalizeFile(@"C:\ProgramData\DMS", _platform, _fs).VolumeRelative);
        Assert.Equal(@"\", PathNormalizer.NormalizeFile(@"C:\", _platform, _fs).VolumeRelative);
    }

    [Theory]
    [InlineData(@"HKLM\SOFTWARE\X")]
    [InlineData(@"HKEY_LOCAL_MACHINE\SOFTWARE\X")]
    [InlineData(@"hklm\software\x")]
    [InlineData(@"\Registry\Machine\SOFTWARE\X")]
    [InlineData(@"Computer\HKEY_LOCAL_MACHINE\SOFTWARE\X")]
    [InlineData(@"MACHINE\SOFTWARE\X")]
    [InlineData(@"HKLM\SOFTWARE\X\")]
    [InlineData(@"  HKLM\SOFTWARE\X  ")]
    public void Registry_hive_aliases_normalise_to_HKLM(string raw)
    {
        Assert.Equal(@"HKLM\SOFTWARE\X", PathNormalizer.NormalizeRegistry(raw).Text, ignoreCase: true);
    }

    [Theory]
    [InlineData(@"HKCU\Software\X")]
    [InlineData(@"HKEY_CURRENT_USER\Software\X")]
    [InlineData(@"HKU\.DEFAULT")]
    [InlineData(@"HKEY_USERS\S-1-5-18")]
    [InlineData(@"HKCR\.txt")]
    [InlineData(@"HKEY_CLASSES_ROOT\.txt")]
    [InlineData(@"HKCC\System")]
    [InlineData(@"HKEY_CURRENT_CONFIG\x")]
    [InlineData(@"\Registry\User\S-1-5-18")]
    public void Only_HKLM_keys_can_be_excluded_other_hives_are_denied(string raw)
    {
        Assert.Equal(ErrorCodes.ExclusionDenied, Assert.Throws<FreezeException>(() => PathNormalizer.NormalizeRegistry(raw)).Code);
    }

    [Theory]
    [InlineData("")]
    [InlineData(@"NOTAHIVE\x")]
    [InlineData(@"HKLM\\SOFTWARE")]
    [InlineData(@"HKLM\SOFTWARE\..\SYSTEM")]
    [InlineData(@"HKLM\SOFTWARE\.\X")]
    public void Malformed_registry_paths_are_invalid_requests(string raw)
    {
        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => PathNormalizer.NormalizeRegistry(raw)).Code);
    }
}

public class ExclusionPolicyTests
{
    private readonly FakePlatform _platform = new();
    private readonly FakeFileSystem _fs = new();
    private readonly ExclusionPolicy _policy;

    public ExclusionPolicyTests()
    {
        _fs.ShortNames[@"C:\PROGRA~1"] = @"C:\Program Files";
        _fs.ShortNames[@"C:\WINDOW~1"] = @"C:\Windows";
        _policy = new ExclusionPolicy(_platform, _fs);
    }

    [Theory]
    // volume roots
    [InlineData("C:")]
    [InlineData(@"C:\")]
    [InlineData(@"D:\")]
    [InlineData(@"c:\\")]
    [InlineData(@"\\?\C:\")]
    // Windows and System32
    [InlineData(@"C:\Windows")]
    [InlineData(@"C:\Windows\")]
    [InlineData(@"C:\WINDOWS")]
    [InlineData(@"C:\Windows\System32")]
    [InlineData(@"C:\Windows\SysWOW64")]
    [InlineData(@"C:\Windows\System32\evil.dll")]
    [InlineData(@"C:\Windows\System32\cmd.exe")]
    [InlineData(@"C:\Windows\System32\LogFiles")]
    [InlineData(@"C:\Windows\SysWOW64\evil.dll")]
    [InlineData(@"C:\Windows\System32\WindowsPowerShell\v1.0\Modules")]
    [InlineData(@"C:\Windows\System32\Drivers")]
    [InlineData(@"C:\Windows\System32\drivers\etc")]
    [InlineData(@"C:\Windows\System32\DriverStore")]
    [InlineData(@"C:\Windows\System32\DriverStore\FileRepository\x")]
    [InlineData(@"C:\Windows\System32\config")]
    [InlineData(@"C:\Windows\System32\config\SAM")]
    [InlineData(@"C:\Windows\System32\config\systemprofile\AppData")]
    [InlineData(@"C:\Windows\System32\Tasks\Microsoft\Evil")]
    [InlineData(@"C:\Windows\Tasks")]
    [InlineData(@"C:\Windows\System32\wbem\Repository")]
    [InlineData(@"C:\Windows\System32\GroupPolicy")]
    [InlineData(@"C:\Windows\System32\CodeIntegrity")]
    [InlineData(@"C:\Windows\inf")]
    [InlineData(@"C:\Windows\WinSxS")]
    [InlineData(@"C:\Windows\BOOTSTAT.DAT")]
    // Program Files, ProgramData, profiles
    [InlineData(@"C:\Program Files")]
    [InlineData(@"C:\Program Files (x86)")]
    [InlineData(@"C:\ProgramData")]
    [InlineData(@"C:\Users")]
    [InlineData(@"C:\Users\Bob")]
    [InlineData(@"C:\Users\Public")]
    [InlineData(@"C:\Users\Default")]
    [InlineData(@"C:\Users\Bob\NTUSER.DAT")]
    // autorun folders and their ancestors
    [InlineData(@"C:\ProgramData\Microsoft\Windows\Start Menu\Programs\StartUp")]
    [InlineData(@"C:\ProgramData\Microsoft\Windows\Start Menu\Programs\StartUp\evil.lnk")]
    [InlineData(@"C:\ProgramData\Microsoft\Windows\Start Menu")]
    [InlineData(@"C:\ProgramData\Microsoft")]
    [InlineData(@"C:\Users\Bob\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup")]
    [InlineData(@"C:\Users\Bob\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup\x.exe")]
    [InlineData(@"C:\Users\Bob\AppData\Roaming")]
    // DMS binaries and tamper protection data
    [InlineData(@"C:\ProgramData\DMS\Security")]
    [InlineData(@"C:\ProgramData\DMS\Security\backup\Dms.Agent.Service.exe")]
    [InlineData(@"C:\ProgramData\DMS")]
    [InlineData(@"C:\ProgramData\DMS\agent\agent")]
    [InlineData(@"C:\Program Files\DMS Freeze")]
    [InlineData(@"C:\Program Files\DMS Freeze\Dms.Freeze.Service.exe")]
    [InlineData(@"C:\Program Files\DMS Agent\Dms.Agent.Service.exe")]
    // boot files, paging, recovery
    [InlineData(@"C:\Boot")]
    [InlineData(@"C:\EFI\Microsoft\Boot\BOOTSTAT.DAT")]
    [InlineData(@"C:\pagefile.sys")]
    [InlineData(@"C:\hiberfil.sys")]
    [InlineData(@"C:\swapfile.sys")]
    [InlineData(@"C:\Recovery")]
    [InlineData(@"C:\System Volume Information")]
    // Microsoft's "never exclude" list, wherever the file is (contract amendment C-3)
    [InlineData(@"C:\Windows\System32\config\SYSTEM")]
    [InlineData(@"C:\Windows\System32\config\SOFTWARE")]
    [InlineData(@"C:\Windows\System32\config\SECURITY")]
    [InlineData(@"C:\Windows\System32\config\DEFAULT")]
    [InlineData(@"C:\Data\NTUSER.DAT")]
    [InlineData(@"D:\x\y\ntuser.dat")]
    [InlineData(@"C:\Whatever\NTUSER.DAT.LOG1")]
    [InlineData(@"C:\Whatever\ntuser.dat.LOG2")]
    [InlineData(@"C:\Users\Bob\AppData\Local\Microsoft\Windows\UsrClass.dat")]
    [InlineData(@"C:\Whatever\UsrClass.dat")]
    [InlineData(@"E:\profiles\bob\usrclass.dat.LOG1")]
    [InlineData(@"C:\Windows\System32\BOOTSTAT.DAT")]
    [InlineData(@"C:\Boot\BOOTSTAT.DAT")]
    [InlineData(@"C:\Data\bootstat.dat")]
    [InlineData(@"D:\pagefile.sys")]
    [InlineData(@"C:\Data\pagefile.sys")]
    [InlineData(@"C:\Data\swapfile.sys")]
    [InlineData(@"E:\folder\hiberfil.sys")]
    public void The_deny_list_rejects_every_listed_location(string path)
    {
        FreezeException ex = Assert.Throws<FreezeException>(() => _policy.ValidateFile(path, "config"));
        Assert.Equal(ErrorCodes.ExclusionDenied, ex.Code);
        Assert.NotNull(ex.Details);
        Assert.Contains("not allowed", ex.Message);
    }

    [Theory]
    [InlineData(@"c:/windows/system32/config")]
    [InlineData(@"C:\Windows\System32\..\System32\config")]
    [InlineData(@"C:\Users\Public\..\..\Windows")]
    [InlineData(@"C:\Windows\System32\config\.")]
    [InlineData(@"C:\Windows\System32.\config")]
    [InlineData(@"%SystemRoot%\System32\config")]
    [InlineData(@"\\?\C:\Windows\System32\config")]
    [InlineData(@"\??\C:\Windows\System32\config")]
    [InlineData(@"C:\Windows\System32\Config ")]
    [InlineData(@"C:\Windows\System32\config...")]
    [InlineData(@"C:\PROGRA~1")]
    [InlineData(@"C:\PROGRA~1\DMS Freeze")]
    [InlineData(@"C:\WINDOW~1\System32\config")]
    [InlineData(@"C:\Windows\\System32\\\config")]
    public void Normalisation_tricks_do_not_get_around_the_deny_list(string path)
    {
        FreezeException ex = Assert.Throws<FreezeException>(() => _policy.ValidateFile(path, "config"));
        Assert.True(ex.Code is ErrorCodes.ExclusionDenied or ErrorCodes.InvalidRequest, $"{path} -> {ex.Code}");
        Assert.NotEqual(ErrorCodes.InternalError, ex.Code);
    }

    [Theory]
    [InlineData(@"C:\ProgramData\DMS\Telemetry")]
    [InlineData(@"C:\ProgramData\DMS\Logs")]
    [InlineData(@"C:\ProgramData\DMS\Agent\state")]
    [InlineData(@"C:\ProgramData\DMS\Freeze\state")]
    [InlineData(@"C:\ProgramData\DMS\Freeze\secrets")]
    [InlineData(@"C:\ProgramData\Microsoft\Windows Defender")]
    [InlineData(@"C:\Users\Public\Public Documents")]
    [InlineData(@"C:\Users\Bob\Documents")]
    [InlineData(@"C:\Users\Bob\AppData\Local\Vendor")]
    [InlineData(@"C:\Users\Bob\AppData\Roaming\Vendor")]
    [InlineData(@"C:\myfolder\myfile.txt")]
    [InlineData(@"D:\Data")]
    [InlineData(@"C:\Program Files\CustomApp")]
    [InlineData(@"C:\Windows\Temp")]
    [InlineData(@"C:\Windows\Logs\CBS")]
    [InlineData(@"C:\Windows\System32\LogFiles\Vendor")]
    [InlineData(@"C:\Windows\WindowsUpdate.log")]
    public void Legitimate_locations_are_allowed(string path)
    {
        ExclusionEntry entry = _policy.ValidateFile(path, "config");
        Assert.Equal(ExclusionKind.File, entry.Kind);
        Assert.Equal("config", entry.Source);
    }

    [Theory]
    [InlineData(@"C:\Data\NTUSER.DATA")]
    [InlineData(@"C:\Data\my-bootstat.dat.txt")]
    [InlineData(@"C:\Data\pagefile.sys.bak")]
    [InlineData(@"C:\Data\hiberfil.txt")]
    [InlineData(@"C:\Data\UsrClass.dat2")]
    public void The_never_exclude_file_names_match_exactly_not_by_substring(string path)
    {
        Assert.Equal(ExclusionKind.File, _policy.ValidateFile(path, "config").Kind);
    }

    [Theory]
    [InlineData(@"C:\Windows\System32\BOOTSTAT.DAT", "0x7E")]
    [InlineData(@"C:\Data\bootstat.dat", "0x7E")]
    [InlineData(@"C:\Data\NTUSER.DAT", "NTUSER.DAT")]
    [InlineData(@"C:\Data\UsrClass.dat", "UsrClass.dat")]
    [InlineData(@"D:\pagefile.sys", "paging file")]
    [InlineData(@"E:\folder\hiberfil.sys", "hibernation")]
    public void The_denial_explains_why(string path, string expectedText)
    {
        FreezeException ex = Assert.Throws<FreezeException>(() => _policy.ValidateFile(path, "config"));
        Assert.Equal(ErrorCodes.ExclusionDenied, ex.Code);
        Assert.Contains(expectedText, ex.Message);
    }

    [Fact]
    public void The_decision_names_the_rule_that_matched()
    {
        PolicyDecision exact = _policy.EvaluateFile(_policy.NormalizeFile(@"C:\Windows"));
        Assert.False(exact.Allowed);
        Assert.Equal("Windows folder", exact.Reason);

        PolicyDecision ancestor = _policy.EvaluateFile(_policy.NormalizeFile(@"C:\ProgramData\DMS"));
        Assert.False(ancestor.Allowed);
        Assert.Contains("would include a protected location", ancestor.Reason);

        PolicyDecision inside = _policy.EvaluateFile(_policy.NormalizeFile(@"C:\ProgramData\DMS\Security\x"));
        Assert.False(inside.Allowed);
        Assert.Contains("protected location", inside.Reason);
    }

    [Theory]
    [InlineData(@"HKLM")]
    [InlineData(@"HKLM\SYSTEM")]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet")]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet\Services")]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet\Services\Evil")]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet\services\Wlansvc")]
    [InlineData(@"HKLM\SYSTEM\ControlSet001\Services\Evil")]
    [InlineData(@"HKLM\SYSTEM\ControlSet002\Services")]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet\Control")]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager")]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Environment")]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet\Control\Lsa")]
    [InlineData(@"HKLM\SOFTWARE")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Run")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Run\Evil")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\RunOnce")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\RunOnceEx")]
    [InlineData(@"HKLM\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Run")]
    [InlineData(@"HKLM\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\RunOnce")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows NT")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Winlogon")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Winlogon\Notify")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Image File Execution Options\notepad.exe")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Windows")]
    [InlineData(@"HKLM\SOFTWARE\Classes")]
    [InlineData(@"HKLM\SOFTWARE\Classes\exefile\shell\open\command")]
    [InlineData(@"HKLM\SECURITY")]
    [InlineData(@"HKLM\SECURITY\Policy")]
    [InlineData(@"HKLM\SECURITY\Policy\Secrets")]
    [InlineData(@"HKLM\SECURITY\Policy\Secrets\Other")]
    [InlineData(@"HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC\CurrVal")]
    [InlineData(@"HKLM\SAM")]
    [InlineData(@"HKLM\SAM\SAM\Domains")]
    [InlineData(@"HKLM\BCD00000000")]
    [InlineData(@"HKLM\COMPONENTS")]
    [InlineData(@"HKEY_LOCAL_MACHINE\SYSTEM\CurrentControlSet\Services")]
    [InlineData(@"\Registry\Machine\SYSTEM\CurrentControlSet\Services")]
    [InlineData(@"hklm\software\microsoft\windows\currentversion\run")]
    public void The_registry_deny_list_rejects_every_listed_key(string key)
    {
        FreezeException ex = Assert.Throws<FreezeException>(() => _policy.ValidateRegistry(key, "config"));
        Assert.Equal(ErrorCodes.ExclusionDenied, ex.Code);
    }

    [Theory]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Internet Explorer")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\DateTime\Servers\(Default)")]
    [InlineData(@"HKLM\SYSTEM\CurrentControlSet\Control\TimeZoneInformation")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Time Zones")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows Defender")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\wlansvc")]
    [InlineData(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\BITS\StateIndex")]
    [InlineData(@"HKLM\SOFTWARE\Policies\Microsoft\Windows\Wireless\GPTWirelessPolicy")]
    [InlineData(@"HKLM\SOFTWARE\Vendor\App")]
    public void Legitimate_registry_keys_are_allowed(string key)
    {
        ExclusionEntry entry = _policy.ValidateRegistry(key, "config");
        Assert.Equal(ExclusionKind.Registry, entry.Kind);
        Assert.StartsWith("HKLM\\", entry.Path);
    }

    [Theory]
    [InlineData(@"HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC")]
    [InlineData(@"HKEY_LOCAL_MACHINE\SECURITY\Policy\Secrets\$MACHINE.ACC")]
    [InlineData(@"hklm\security\policy\secrets\$machine.acc")]
    public void The_machine_account_secret_is_accepted_only_as_that_exact_key(string key)
    {
        ExclusionEntry entry = _policy.ValidateRegistry(key, "preset:domain_trust");
        Assert.True(ExclusionPolicy.IsDomainSecretKey(_policy.NormalizeRegistry(entry.Path)));
        Assert.Equal(ExclusionPolicy.DomainSecretKey, entry.Path, ignoreCase: true);
    }

    [Fact]
    public void Failures_carry_machine_readable_details_without_leaking_nothing_sensitive()
    {
        FreezeException ex = Assert.Throws<FreezeException>(() => _policy.ValidateFile(@"C:\Windows\System32", "config"));
        Assert.Equal(@"C:\Windows\System32", ex.Details!["path"]);
        Assert.NotNull(ex.Details["rule"]);
    }
}

public class ExclusionPresetTests
{
    private readonly FakePlatform _platform = new();
    private readonly FakeFileSystem _fs = new();

    [Fact]
    public void The_three_documented_presets_exist()
    {
        Assert.Equal(new[] { "dms_agent_state", "domain_trust", "defender_definitions" }, ExclusionPresets.Names.ToArray());
        Assert.True(ExclusionPresets.IsKnown("dms_agent_state"));
        Assert.False(ExclusionPresets.IsKnown("everything"));
        Assert.False(ExclusionPresets.IsKnown(null));
    }

    [Fact]
    public void An_unknown_preset_is_an_invalid_request()
    {
        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => ExclusionPresets.Resolve("wipe_everything", _platform)).Code);
    }

    [Theory]
    [InlineData("dms_agent_state")]
    [InlineData("domain_trust")]
    [InlineData("defender_definitions")]
    public void Every_preset_entry_passes_the_deny_list(string preset)
    {
        var policy = new ExclusionPolicy(_platform, _fs);
        foreach (PresetEntry entry in ExclusionPresets.Resolve(preset, _platform))
        {
            if (entry.Kind == ExclusionKind.File)
            {
                policy.ValidateFile(entry.Path, "preset:" + preset);
            }
            else
            {
                policy.ValidateRegistry(entry.Path, "preset:" + preset);
            }
        }
    }

    [Fact]
    public void The_agent_state_preset_covers_data_directories_only()
    {
        IReadOnlyList<PresetEntry> entries = ExclusionPresets.Resolve("dms_agent_state", _platform);
        var paths = entries.Select(e => e.Path).ToList();

        Assert.All(entries, e => Assert.Equal(ExclusionKind.File, e.Kind));
        Assert.All(entries, e => Assert.True(e.CreateIfMissing, "DMS owned directories are created before they are excluded"));
        Assert.Contains(@"C:\ProgramData\DMS\Telemetry", paths);
        Assert.Contains(@"C:\ProgramData\DMS\Logs", paths);
        Assert.Contains(@"C:\ProgramData\DMS\Diagnostics", paths);
        Assert.Contains(@"C:\ProgramData\DMS\Agent\state", paths);

        // Never binaries, never the tamper protection directory, never an exe/dll path.
        Assert.DoesNotContain(paths, p => p.Contains("Security", StringComparison.OrdinalIgnoreCase));
        Assert.DoesNotContain(paths, p => p.Contains("Program Files", StringComparison.OrdinalIgnoreCase));
        Assert.DoesNotContain(paths, p => p.EndsWith(".exe", StringComparison.OrdinalIgnoreCase) || p.EndsWith(".dll", StringComparison.OrdinalIgnoreCase));
        Assert.DoesNotContain(paths, p => string.Equals(p, @"C:\ProgramData\DMS", StringComparison.OrdinalIgnoreCase));
    }

    [Fact]
    public void The_domain_trust_preset_is_the_machine_account_secret()
    {
        PresetEntry entry = Assert.Single(ExclusionPresets.Resolve("domain_trust", _platform));
        Assert.Equal(ExclusionKind.Registry, entry.Kind);
        Assert.Equal(@"HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC", entry.Path);
    }

    [Fact]
    public void The_defender_preset_lists_only_the_definition_data_location_and_its_product_key()
    {
        IReadOnlyList<PresetEntry> entries = ExclusionPresets.Resolve("defender_definitions", _platform);
        Assert.Contains(entries, e => e.Kind == ExclusionKind.File && e.Path == @"C:\ProgramData\Microsoft\Windows Defender");
        Assert.Contains(entries, e => e.Kind == ExclusionKind.Registry && e.Path == @"HKLM\SOFTWARE\Microsoft\Windows Defender");
        Assert.Equal(2, entries.Count);
        Assert.All(entries, e => Assert.False(e.CreateIfMissing, "Defender locations are never created by the engine"));
        Assert.DoesNotContain(entries, e => e.Path.Contains("Program Files", StringComparison.OrdinalIgnoreCase));
        Assert.DoesNotContain(entries, e => e.Path.Contains(@"\Services\", StringComparison.OrdinalIgnoreCase));
    }
}

public class ExclusionPlannerTests : IDisposable
{
    private readonly TempDirectory _temp = new();
    private readonly FakePlatform _platform = new();
    private readonly FakeFileSystem _fs = new();
    private readonly ExclusionPolicy _policy;
    private readonly ExclusionPlanner _planner;
    private readonly EngineLayout _layout;

    public ExclusionPlannerTests()
    {
        _fs.RealRoot = _temp.Path;
        _policy = new ExclusionPolicy(_platform, _fs);
        _planner = new ExclusionPlanner(_policy, _platform, _fs);
        _layout = new EngineLayout(_temp.Combine("Freeze"));
    }

    public void Dispose() => _temp.Dispose();

    [Fact]
    public void The_engine_data_directories_are_always_excluded_first()
    {
        ExclusionPlan plan = _planner.Plan(new ProtectionConfiguration { ExclusionPresets = [] }, domainJoined: false, _layout);

        var engine = plan.Files.Take(4).ToList();
        Assert.All(engine, e => Assert.True(e.EngineRequired));
        Assert.All(engine, e => Assert.Equal("engine", e.Source));
        Assert.Equal(
            new[] { "state", "events", "logs", "secrets" },
            engine.Select(e => System.IO.Path.GetFileName(e.Path)).ToArray());
        Assert.All(_layout.PersistentDirectories, d => Assert.Contains(plan.DirectoriesToCreate, c => string.Equals(c, d, StringComparison.OrdinalIgnoreCase)));
    }

    [Fact]
    public void Engine_directories_and_built_in_presets_may_be_junctions_but_configured_paths_may_not()
    {
        // DMS Native Protection keeps the engine and agent state on the host volume behind junctions on exactly these directories
        // (seen on the lab VM: configure failed with exclusion_denied before this). A configured path through a junction stays denied.
        foreach (string directory in _layout.PersistentDirectories)
        {
            _fs.ReparsePoints.Add(directory);
        }

        _fs.ReparsePoints.Add(@"C:\ProgramData\DMS\Telemetry");
        _fs.ReparsePoints.Add(@"C:\Users\Public\link");

        ExclusionPlan plan = _planner.Plan(new ProtectionConfiguration(), domainJoined: false, _layout);
        Assert.Equal(4, plan.Files.Count(f => f.EngineRequired));
        Assert.Contains(plan.Files, f => f.Path == @"C:\ProgramData\DMS\Telemetry");

        FreezeException denied = Assert.Throws<FreezeException>(() =>
            _planner.Plan(new ProtectionConfiguration { FileExclusions = [@"C:\Users\Public\link\inner"] }, domainJoined: false, _layout));
        Assert.Equal(ErrorCodes.ExclusionDenied, denied.Code);
    }

    [Fact]
    public void An_engine_defined_path_still_obeys_the_deny_list()
    {
        FreezeException denied = Assert.Throws<FreezeException>(() => _policy.ValidateEngineDefinedFile(@"C:\Windows\System32", "engine"));
        Assert.Equal(ErrorCodes.ExclusionDenied, denied.Code);
    }

    [Fact]
    public void Without_presets_in_the_configuration_the_defaults_apply()
    {
        ExclusionPlan plain = _planner.Plan(new ProtectionConfiguration(), domainJoined: false, _layout);
        Assert.Contains(plain.Files, f => f.Path == @"C:\ProgramData\DMS\Telemetry");
        Assert.False(plain.PersistDomainSecret);
        Assert.Empty(plain.Registry);

        ExclusionPlan domain = _planner.Plan(new ProtectionConfiguration(), domainJoined: true, _layout);
        Assert.True(domain.PersistDomainSecret);
        Assert.Contains(domain.Registry, r => r.Path == ExclusionPolicy.DomainSecretKey);

        ExclusionPlan unknownDomain = _planner.Plan(null, domainJoined: null, _layout);
        Assert.False(unknownDomain.PersistDomainSecret);
    }

    [Fact]
    public void An_explicit_empty_preset_list_selects_no_presets()
    {
        ExclusionPlan plan = _planner.Plan(new ProtectionConfiguration { ExclusionPresets = [] }, domainJoined: true, _layout);
        Assert.Equal(4, plan.Files.Count);
        Assert.Empty(plan.Registry);
        Assert.False(plan.PersistDomainSecret);
    }

    [Fact]
    public void A_denied_exclusion_fails_the_whole_plan_before_anything_is_applied()
    {
        var config = new ProtectionConfiguration
        {
            ExclusionPresets = [],
            FileExclusions = [@"C:\ProgramData\DMS\Telemetry", @"C:\Windows\System32"],
        };

        FreezeException ex = Assert.Throws<FreezeException>(() => _planner.Plan(config, false, _layout));
        Assert.Equal(ErrorCodes.ExclusionDenied, ex.Code);

        var registryConfig = new ProtectionConfiguration
        {
            ExclusionPresets = [],
            RegistryExclusions = [@"HKLM\SYSTEM\CurrentControlSet\Services\Evil"],
        };
        Assert.Equal(ErrorCodes.ExclusionDenied, Assert.Throws<FreezeException>(() => _planner.Plan(registryConfig, false, _layout)).Code);
    }

    [Fact]
    public void Duplicates_are_removed_case_insensitively_across_presets_and_lists()
    {
        var config = new ProtectionConfiguration
        {
            ExclusionPresets = ["dms_agent_state"],
            FileExclusions = [@"c:\programdata\dms\telemetry", @"C:\ProgramData\DMS\Telemetry\"],
        };

        ExclusionPlan plan = _planner.Plan(config, false, _layout);

        Assert.Single(plan.Files, f => f.Path.EndsWith("Telemetry", StringComparison.OrdinalIgnoreCase));
    }

    [Fact]
    public void Missing_DMS_directories_are_created_but_missing_foreign_ones_are_skipped()
    {
        var config = new ProtectionConfiguration { ExclusionPresets = ["dms_agent_state", "defender_definitions"] };

        ExclusionPlan missing = _planner.Plan(config, false, _layout);
        Assert.Contains(@"C:\ProgramData\DMS\Telemetry", missing.DirectoriesToCreate);
        Assert.DoesNotContain(missing.Files, f => f.Path.Contains("Windows Defender"));
        Assert.Contains(missing.Skipped, s => s.Contains("Windows Defender") && s.Contains("skipped"));
        Assert.Contains(missing.Registry, r => r.Path == @"HKLM\SOFTWARE\Microsoft\Windows Defender");

        _fs.WithDirectory(@"C:\ProgramData\Microsoft\Windows Defender");
        ExclusionPlan present = _planner.Plan(config, false, _layout);
        Assert.Contains(present.Files, f => f.Path == @"C:\ProgramData\Microsoft\Windows Defender");
        Assert.DoesNotContain(@"C:\ProgramData\Microsoft\Windows Defender", present.DirectoriesToCreate);
    }

    [Fact]
    public void An_explicit_machine_account_registry_entry_turns_on_domain_secret_persistence()
    {
        var config = new ProtectionConfiguration
        {
            ExclusionPresets = [],
            RegistryExclusions = [@"HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC"],
        };
        Assert.True(_planner.Plan(config, false, _layout).PersistDomainSecret);
    }

    [Fact]
    public void An_unknown_preset_is_an_invalid_request()
    {
        var config = new ProtectionConfiguration { ExclusionPresets = ["nope"] };
        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => _planner.Plan(config, false, _layout)).Code);
    }

    [Fact]
    public void Too_many_exclusions_are_rejected()
    {
        var config = new ProtectionConfiguration
        {
            ExclusionPresets = [],
            FileExclusions = Enumerable.Range(0, ExclusionPlanner.MaxExclusions + 5).Select(i => $@"C:\ProgramData\DMS\Many\Dir{i}").ToList(),
        };
        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => _planner.Plan(config, false, _layout)).Code);
    }

    [Fact]
    public void The_matcher_treats_files_below_an_excluded_directory_as_covered()
    {
        var list = new[] { @"C:\ProgramData\DMS\Freeze\state" };
        Assert.True(ExclusionMatcher.IsCovered(@"C:\ProgramData\DMS\Freeze\state\state.a.json", list));
        Assert.True(ExclusionMatcher.IsCovered(@"c:\programdata\dms\freeze\STATE", list));
        Assert.False(ExclusionMatcher.IsCovered(@"C:\ProgramData\DMS\Freeze\state2\x", list));
        Assert.False(ExclusionMatcher.IsCovered(@"C:\ProgramData\DMS\Freeze", list));
        Assert.False(ExclusionMatcher.IsCovered(@"C:\x", null));
    }
}

using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Text.Json;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Platform;

/// <summary>
/// Best effort host facts from the registry, a few read-only Win32 calls and (for BitLocker) one read-only CIM query.
/// Every failure becomes <c>null</c> (unknown); nothing here ever mutates the machine.
/// </summary>
public sealed class WindowsSystemInfo : ISystemInfo
{
    private const string CurrentVersionKey = @"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion";
    private const string SessionPowerKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power";
    private const string PowerKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Power";
    private const string FastStartupPolicyKey = @"HKLM\SOFTWARE\Policies\Microsoft\Windows\System";
    private const string SecureBootStateKey = @"HKLM\SYSTEM\CurrentControlSet\Control\SecureBoot\State";

    private const string BitLockerScript = """
        $vols = @(Get-CimInstance -Namespace 'root/CIMV2/Security/MicrosoftVolumeEncryption' -ClassName Win32_EncryptableVolume)
        $list = @()
        foreach ($v in $vols) { $list += [ordered]@{ drive = [string]$v.DriveLetter; status = [int]$v.ProtectionStatus } }
        [ordered]@{ volumes = $list }
        """;

    private readonly IRegistryAccess _registry;
    private readonly PowerShellRunner _powerShell;
    private readonly IClock _clock;

    public WindowsSystemInfo(IRegistryAccess registry, IProcessRunner processRunner, IPlatform platform, IClock? clock = null)
    {
        _registry = registry;
        _powerShell = new PowerShellRunner(processRunner, platform);
        _clock = clock ?? SystemClock.Instance;
    }

    public Task<SystemFacts> GetFactsAsync(CancellationToken cancellationToken)
    {
        string? editionId = _registry.GetString(CurrentVersionKey, "EditionID");
        string? build = _registry.GetString(CurrentVersionKey, "CurrentBuildNumber");
        string? productName = _registry.GetString(CurrentVersionKey, "ProductName");

        FirmwareType? firmware = ReadFirmware();
        bool? hibernation = ReadHibernation();

        var facts = new SystemFacts
        {
            OsCaption = BuildCaption(productName, build),
            EditionId = string.IsNullOrWhiteSpace(editionId) ? null : editionId.Trim(),
            Build = string.IsNullOrWhiteSpace(build) ? null : build.Trim(),
            Architecture = RuntimeInformation.OSArchitecture switch
            {
                Architecture.X64 => "x64",
                Architecture.X86 => "x86",
                Architecture.Arm64 => "arm64",
                Architecture.Arm => "arm",
                _ => null,
            },
            Firmware = firmware,
            SecureBoot = ReadSecureBoot(firmware),
            HibernationEnabled = hibernation,
            FastStartupEnabled = ReadFastStartup(hibernation),
            DomainJoined = ReadDomainJoined(),
        };

        return Task.FromResult(facts);
    }

    public async Task<IReadOnlyDictionary<string, string>?> GetBitLockerAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        PowerShellResult result = await _powerShell
            .RunAsync(BitLockerScript, null, TimeSpan.FromSeconds(20), cancellationToken)
            .ConfigureAwait(false);
        if (!result.Ok || result.Json is not { ValueKind: JsonValueKind.Object } root
            || !root.TryGetProperty("volumes", out JsonElement list) || list.ValueKind != JsonValueKind.Array)
        {
            return null;
        }

        var map = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        foreach (JsonElement entry in list.EnumerateArray())
        {
            string? drive = entry.TryGetProperty("drive", out JsonElement d) ? d.GetString() : null;
            if (string.IsNullOrWhiteSpace(drive))
            {
                continue;
            }

            string state = "unknown";
            if (entry.TryGetProperty("status", out JsonElement s) && s.TryGetInt32(out int status))
            {
                state = status switch { 1 => "on", 0 => "off", _ => "unknown" };
            }

            map[drive.Trim().ToUpperInvariant()] = state;
        }

        // Only report volumes we were asked about; others are not relevant to the report.
        var filtered = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        foreach (string volume in volumes)
        {
            string key = volume.ToUpperInvariant();
            filtered[key] = map.TryGetValue(key, out string? value) ? value : "unknown";
        }

        return filtered;
    }

    public VolumeFacts GetVolumeFacts(string volume)
    {
        try
        {
            var drive = new DriveInfo(volume);
            if (!drive.IsReady)
            {
                return new VolumeFacts(volume, drive.IsReady, null, null, null, drive.DriveType == DriveType.Fixed);
            }

            return new VolumeFacts(volume, true, drive.DriveFormat, drive.TotalSize, drive.AvailableFreeSpace, drive.DriveType == DriveType.Fixed);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or ArgumentException)
        {
            return new VolumeFacts(volume, false, null, null, null, null);
        }
    }

    public BootInfo GetBootInfo()
    {
        TimeSpan uptime = TimeSpan.FromMilliseconds(Environment.TickCount64);
        return new BootInfo(_clock.UtcNow - uptime, uptime);
    }

    public bool IsProcessElevated()
    {
        if (!OperatingSystem.IsWindows())
        {
            return false;
        }

        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        if (identity.User is not null && identity.User.IsWellKnown(WellKnownSidType.LocalSystemSid))
        {
            return true;
        }

        return new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator);
    }

    public string CurrentIdentityName()
    {
        try
        {
            using WindowsIdentity identity = WindowsIdentity.GetCurrent();
            return identity.Name;
        }
        catch (Exception ex) when (ex is InvalidOperationException or PlatformNotSupportedException)
        {
            return "unknown";
        }
    }

    internal static string? BuildCaption(string? productName, string? build)
    {
        if (string.IsNullOrWhiteSpace(productName))
        {
            return null;
        }

        string name = productName.Trim();

        // ProductName still says "Windows 10" on Windows 11 (build >= 22000); correct it for display.
        if (int.TryParse(build, out int buildNumber) && buildNumber >= 22000
            && name.StartsWith("Windows 10", StringComparison.OrdinalIgnoreCase))
        {
            name = "Windows 11" + name["Windows 10".Length..];
        }

        return name.StartsWith("Microsoft ", StringComparison.OrdinalIgnoreCase) ? name : "Microsoft " + name;
    }

    private static FirmwareType? ReadFirmware()
    {
        if (!OperatingSystem.IsWindows())
        {
            return null;
        }

        try
        {
            if (NativeMethods.GetFirmwareType(out uint type))
            {
                return type switch { 1 => FirmwareType.Bios, 2 => FirmwareType.Uefi, _ => null };
            }
        }
        catch (Exception ex) when (ex is EntryPointNotFoundException or DllNotFoundException)
        {
            // Pre Windows 8: unknown.
        }

        return null;
    }

    private bool? ReadSecureBoot(FirmwareType? firmware)
    {
        if (firmware == FirmwareType.Bios)
        {
            return false;
        }

        int? value = _registry.GetDword(SecureBootStateKey, "UEFISecureBootEnabled");
        return value is null ? null : value != 0;
    }

    private bool? ReadHibernation()
    {
        int? enabled = _registry.GetDword(PowerKey, "HibernateEnabled");
        enabled ??= _registry.GetDword(PowerKey, "HibernateEnabledDefault");
        return enabled is null ? null : enabled != 0;
    }

    private bool? ReadFastStartup(bool? hibernation)
    {
        int? policy = _registry.GetDword(FastStartupPolicyKey, "HiberbootEnabled");
        int? setting = policy ?? _registry.GetDword(SessionPowerKey, "HiberbootEnabled");
        if (setting is null)
        {
            return null;
        }

        if (setting == 0)
        {
            return false;
        }

        // Hybrid boot needs the hibernation file; without hibernation fast startup cannot happen.
        return hibernation != false;
    }

    private static bool? ReadDomainJoined()
    {
        if (!OperatingSystem.IsWindows())
        {
            return null;
        }

        IntPtr buffer = IntPtr.Zero;
        try
        {
            int status = NativeMethods.NetGetJoinInformation(null, out buffer, out int joinStatus);
            if (status != 0)
            {
                return null;
            }

            // NETSETUP_JOIN_STATUS: 1 = unjoined, 2 = workgroup, 3 = domain.
            return joinStatus switch { 3 => true, 1 or 2 => false, _ => null };
        }
        catch (Exception ex) when (ex is EntryPointNotFoundException or DllNotFoundException)
        {
            return null;
        }
        finally
        {
            if (buffer != IntPtr.Zero)
            {
                NativeMethods.NetApiBufferFree(buffer);
            }
        }
    }
}

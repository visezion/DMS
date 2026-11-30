using System.Text;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>Result of mapping a drive letter to its volume device instance id.</summary>
public sealed record VolumeDeviceResolution(string? InstanceId, string? Error)
{
    public static VolumeDeviceResolution Found(string instanceId) => new(instanceId, null);

    public static VolumeDeviceResolution Failed(string error) => new(null, error);
}

/// <summary>
/// The Device Manager side of the native provider: drive letter to volume device instance id, and the per device
/// <c>UpperFilters</c> list. Replaced by a fake in tests; the real one calls CfgMgr32.
/// </summary>
public interface IVolumeDeviceAccess
{
    /// <summary>Maps <c>D:</c> to the instance id of its <c>STORAGE\VOLUME</c> devnode, for example <c>STORAGE\VOLUME\{...}#0000000000100000</c>.</summary>
    VolumeDeviceResolution ResolveInstanceId(string driveLetter);

    /// <summary>Instance ids of every present volume device (STORAGE volume devnodes); <c>null</c> when they cannot be listed.</summary>
    IReadOnlyList<string>? ListVolumeInstanceIds();

    /// <summary>The device's <c>UpperFilters</c> (empty when it has none); <c>null</c> when it cannot be read.</summary>
    IReadOnlyList<string>? GetUpperFilters(string instanceId);

    /// <summary>Replaces the device's <c>UpperFilters</c> (per device, never per class). Returns an error text, or <c>null</c> on success.</summary>
    string? SetUpperFilters(string instanceId, IReadOnlyList<string> filters);
}

/// <summary>Never resolves anything (the default of a provider built without Device Manager access).</summary>
public sealed class UnavailableVolumeDeviceAccess : IVolumeDeviceAccess
{
    public VolumeDeviceResolution ResolveInstanceId(string driveLetter) => VolumeDeviceResolution.Failed("no device manager access is configured");

    public IReadOnlyList<string>? ListVolumeInstanceIds() => null;

    public IReadOnlyList<string>? GetUpperFilters(string instanceId) => null;

    public string? SetUpperFilters(string instanceId, IReadOnlyList<string> filters) => "no device manager access is configured";
}

/// <summary>Pure parsers for the two buffer formats CfgMgr32 uses. Unit tested.</summary>
public static class DeviceManagerBuffers
{
    /// <summary>Decodes a REG_MULTI_SZ (UTF-16LE, strings separated by NUL, ended by an empty string).</summary>
    public static IReadOnlyList<string> ParseMultiSz(ReadOnlySpan<byte> data)
    {
        string text = Encoding.Unicode.GetString(data);
        var list = new List<string>();
        foreach (string part in text.Split('\0'))
        {
            if (part.Length == 0)
            {
                break;
            }

            list.Add(part);
        }

        return list;
    }

    /// <summary>Encodes a REG_MULTI_SZ. An empty list gives an empty array (CM_Set_DevNode_Registry_Property then removes the value).</summary>
    public static byte[] BuildMultiSz(IReadOnlyList<string> values)
    {
        if (values.Count == 0)
        {
            return Array.Empty<byte>();
        }

        return Encoding.Unicode.GetBytes(string.Join('\0', values) + "\0\0");
    }

    /// <summary>Splits a CM_Get_Device_ID_List buffer (strings separated by NUL, ended by an extra NUL).</summary>
    public static IReadOnlyList<string> ParseDeviceIdList(ReadOnlySpan<char> buffer)
    {
        var list = new List<string>();
        int start = 0;
        for (int i = 0; i < buffer.Length; i++)
        {
            if (buffer[i] != '\0')
            {
                continue;
            }

            if (i == start)
            {
                break;
            }

            list.Add(new string(buffer[start..i]));
            start = i + 1;
        }

        return list;
    }

    /// <summary>Reads a REG_SZ property buffer (UTF-16LE, NUL terminated).</summary>
    public static string ParseSz(ReadOnlySpan<byte> data)
    {
        string text = Encoding.Unicode.GetString(data);
        int nul = text.IndexOf('\0', StringComparison.Ordinal);
        return nul >= 0 ? text[..nul] : text;
    }

    /// <summary>True when <paramref name="instanceId"/> is a volume devnode (<c>STORAGE\VOLUME\...</c>).</summary>
    public static bool IsVolumeInstanceId(string instanceId) =>
        instanceId.StartsWith(@"STORAGE\VOLUME\", StringComparison.OrdinalIgnoreCase);
}

/// <summary>
/// The real <see cref="IVolumeDeviceAccess"/>. Letter to instance id: <c>QueryDosDevice("D:")</c> gives the NT name of the volume
/// (<c>\Device\HarddiskVolume5</c>); every present <c>STORAGE\VOLUME\*</c> devnode is enumerated and the one whose
/// <c>CM_DRP_PHYSICAL_DEVICE_OBJECT_NAME</c> equals that NT name is the volume. This is the method the lab scripts use
/// (<c>DEVPKEY_Device_PDOName</c>). <c>UpperFilters</c> are read and written with <c>CM_*_DevNode_Registry_Property(CM_DRP_UPPERFILTERS)</c>,
/// which writes the value on that one device instance only.
/// </summary>
public sealed class WindowsVolumeDeviceAccess : IVolumeDeviceAccess
{
    public VolumeDeviceResolution ResolveInstanceId(string driveLetter)
    {
        string letter = driveLetter.TrimEnd('\\');
        var target = new char[1024];
        uint length = NativeDriverMethods.QueryDosDeviceW(letter, target, (uint)target.Length);
        if (length == 0)
        {
            return VolumeDeviceResolution.Failed($"no volume is mounted at {letter}");
        }

        string ntName = DeviceManagerBuffers.ParseDeviceIdList(target.AsSpan(0, (int)length)).FirstOrDefault() ?? string.Empty;
        if (ntName.Length == 0)
        {
            return VolumeDeviceResolution.Failed($"{letter} has no device name");
        }

        IReadOnlyList<string>? volumeIds = ListVolumeInstanceIds();
        if (volumeIds is null)
        {
            return VolumeDeviceResolution.Failed("the device list could not be read");
        }

        foreach (string id in volumeIds)
        {
            if (NativeDriverMethods.CM_Locate_DevNodeW(out uint devInst, id, 0) != NativeDriverMethods.CrSuccess)
            {
                continue;
            }

            byte[]? pdo = ReadProperty(devInst, NativeDriverMethods.CmDrpPhysicalDeviceObjectName);
            if (pdo is not null && string.Equals(DeviceManagerBuffers.ParseSz(pdo), ntName, StringComparison.OrdinalIgnoreCase))
            {
                return VolumeDeviceResolution.Found(id);
            }
        }

        return VolumeDeviceResolution.Failed($"no volume device was found for {letter} ({ntName})");
    }

    public IReadOnlyList<string>? ListVolumeInstanceIds()
    {
        if (NativeDriverMethods.CM_Get_Device_ID_List_SizeW(out uint size, "STORAGE", NativeDriverMethods.CmGetIdListFilterEnumerator) != NativeDriverMethods.CrSuccess
            || size == 0)
        {
            return null;
        }

        var ids = new char[size];
        if (NativeDriverMethods.CM_Get_Device_ID_ListW("STORAGE", ids, size, NativeDriverMethods.CmGetIdListFilterEnumerator) != NativeDriverMethods.CrSuccess)
        {
            return null;
        }

        return DeviceManagerBuffers.ParseDeviceIdList(ids).Where(DeviceManagerBuffers.IsVolumeInstanceId).ToList();
    }

    public IReadOnlyList<string>? GetUpperFilters(string instanceId)
    {
        if (NativeDriverMethods.CM_Locate_DevNodeW(out uint devInst, instanceId, 0) != NativeDriverMethods.CrSuccess)
        {
            return null;
        }

        uint length = 0;
        uint result = NativeDriverMethods.CM_Get_DevNode_Registry_PropertyW(devInst, NativeDriverMethods.CmDrpUpperFilters, out _, null, ref length, 0);
        if (result == NativeDriverMethods.CrNoSuchValue)
        {
            return Array.Empty<string>();
        }

        byte[]? data = ReadProperty(devInst, NativeDriverMethods.CmDrpUpperFilters);
        return data is null ? null : DeviceManagerBuffers.ParseMultiSz(data);
    }

    public string? SetUpperFilters(string instanceId, IReadOnlyList<string> filters)
    {
        uint located = NativeDriverMethods.CM_Locate_DevNodeW(out uint devInst, instanceId, 0);
        if (located != NativeDriverMethods.CrSuccess)
        {
            return $"CM_Locate_DevNode failed for {instanceId} (CONFIGRET {located})";
        }

        byte[] bytes = DeviceManagerBuffers.BuildMultiSz(filters);
        uint result = NativeDriverMethods.CM_Set_DevNode_Registry_PropertyW(
            devInst, NativeDriverMethods.CmDrpUpperFilters, bytes.Length == 0 ? null : bytes, (uint)bytes.Length, 0);
        return result == NativeDriverMethods.CrSuccess ? null : $"CM_Set_DevNode_Registry_Property(UpperFilters) failed for {instanceId} (CONFIGRET {result})";
    }

    private static byte[]? ReadProperty(uint devInst, uint property)
    {
        uint length = 0;
        uint result = NativeDriverMethods.CM_Get_DevNode_Registry_PropertyW(devInst, property, out _, null, ref length, 0);
        if (result is not (NativeDriverMethods.CrBufferSmall or NativeDriverMethods.CrSuccess) || length == 0)
        {
            return null;
        }

        var buffer = new byte[length];
        result = NativeDriverMethods.CM_Get_DevNode_Registry_PropertyW(devInst, property, out _, buffer, ref length, 0);
        return result == NativeDriverMethods.CrSuccess ? buffer.AsSpan(0, (int)length).ToArray() : null;
    }
}

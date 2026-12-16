using System.Globalization;
using System.Management;
using Microsoft.Win32;

namespace Dms.Agent.Core.Power;

/// <summary>The real <see cref="IWmi"/> over System.Management. Unit tests never use it.</summary>
public sealed class WindowsWmi : IWmi
{
    public IReadOnlyList<IReadOnlyDictionary<string, object?>> Query(string wmiNamespace, string wql)
    {
        try
        {
            using var searcher = new ManagementObjectSearcher(new ManagementScope(wmiNamespace), new ObjectQuery(wql));
            var rows = new List<IReadOnlyDictionary<string, object?>>();
            foreach (ManagementBaseObject obj in searcher.Get())
            {
                using (obj)
                {
                    rows.Add(obj.Properties.Cast<PropertyData>().ToDictionary(p => p.Name, p => p.Value, StringComparer.OrdinalIgnoreCase));
                }
            }

            return rows;
        }
        catch (ManagementException ex)
        {
            throw new WmiUnavailableException($"WMI {wmiNamespace} is not available ({ex.ErrorCode}).", ex);
        }
        catch (System.Runtime.InteropServices.COMException ex)
        {
            throw new WmiUnavailableException($"WMI {wmiNamespace} is not available.", ex);
        }
    }

    public IReadOnlyDictionary<string, object?> Invoke(string wmiNamespace, string className, string method, IReadOnlyDictionary<string, object?> arguments)
    {
        try
        {
            using var searcher = new ManagementObjectSearcher(new ManagementScope(wmiNamespace), new ObjectQuery($"SELECT * FROM {className}"));
            foreach (ManagementObject instance in searcher.Get().Cast<ManagementObject>())
            {
                using (instance)
                {
                    using ManagementBaseObject input = instance.GetMethodParameters(method);
                    foreach ((string name, object? value) in arguments)
                    {
                        input[name] = value;
                    }

                    using ManagementBaseObject output = instance.InvokeMethod(method, input, null);
                    return output.Properties.Cast<PropertyData>().ToDictionary(p => p.Name, p => p.Value, StringComparer.OrdinalIgnoreCase);
                }
            }

            throw new WmiUnavailableException($"{className} has no instance.");
        }
        catch (ManagementException ex)
        {
            throw new WmiUnavailableException($"WMI {className}.{method} is not available ({ex.ErrorCode}).", ex);
        }
        catch (System.Runtime.InteropServices.COMException ex)
        {
            throw new WmiUnavailableException($"WMI {className}.{method} is not available.", ex);
        }
    }
}

/// <summary>The real <see cref="IPowerRegistry"/> (HKLM only).</summary>
public sealed class WindowsPowerRegistry : IPowerRegistry
{
    private const string Prefix = @"HKLM\";

    public int? GetDword(string keyPath, string name)
    {
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(Sub(keyPath));
        return key?.GetValue(name) is int value ? value : null;
    }

    public void SetDword(string keyPath, string name, int value)
    {
        using RegistryKey key = Registry.LocalMachine.CreateSubKey(Sub(keyPath), writable: true);
        key.SetValue(name, value, RegistryValueKind.DWord);
    }

    private static string Sub(string path) =>
        path.StartsWith(Prefix, StringComparison.OrdinalIgnoreCase) ? path[Prefix.Length..] : throw new ArgumentException("Only HKLM paths are supported.");
}

/// <summary>
/// The real <see cref="INicPowerApi"/>: <c>MSFT_NetAdapter</c> for the list, <c>root\wmi</c> <c>MSPower_DeviceWakeEnable</c> and
/// <c>MSNdis_DeviceWakeOnMagicPacketOnly</c> for the Power Management tab, and the adapter's class registry key for advanced keywords.
/// It never disables, enables or restarts an adapter.
/// </summary>
public sealed class WindowsNicPowerApi : INicPowerApi
{
    private const string NetClassKey = @"SYSTEM\CurrentControlSet\Control\Class\{4d36e972-e325-11ce-bfc1-08002be10318}";

    public IReadOnlyList<NicAdapter> GetAdapters()
    {
        using var searcher = new ManagementObjectSearcher(new ManagementScope(@"root\StandardCimv2"), new ObjectQuery("SELECT * FROM MSFT_NetAdapter"));
        var list = new List<NicAdapter>();
        foreach (ManagementBaseObject obj in searcher.Get())
        {
            using (obj)
            {
                list.Add(new NicAdapter(
                    Name: Text(obj, "Name"),
                    Description: Text(obj, "InterfaceDescription"),
                    // MSFT_NetAdapter has PermanentAddress and MediaConnectState; "MacAddress" and "MediaConnectionState"
                    // are only PowerShell display names (Get-NetAdapter), and asking WMI for them throws.
                    Mac: Text(obj, "PermanentAddress"),
                    InterfaceGuid: Text(obj, "InterfaceGuid"),
                    PnpDeviceId: Text(obj, "PnPDeviceID"),
                    LinkUp: Number(obj, "MediaConnectState") == 1, // 1 connected, 2 disconnected, 0 unknown
                    InterfaceType: (int)Number(obj, "InterfaceType"),
                    NdisPhysicalMedium: (int)Number(obj, "NdisPhysicalMedium"),
                    HardwareInterface: Value(obj, "HardwareInterface") is true,
                    Virtual: Value(obj, "Virtual") is true));
            }
        }

        return list;
    }

    public bool? GetWakeEnable(NicAdapter nic) =>
        Find(@"root\wmi", "MSPower_DeviceWakeEnable", i => StartsWith(i, nic.PnpDeviceId)) is { } obj ? Using(obj, o => o["Enable"] as bool?) : null;

    public void SetWakeEnable(NicAdapter nic, bool enable)
    {
        ManagementObject obj = Find(@"root\wmi", "MSPower_DeviceWakeEnable", i => StartsWith(i, nic.PnpDeviceId)) ?? throw new InvalidOperationException("The card has no wake setting.");
        using (obj)
        {
            obj["Enable"] = enable;
            obj.Put();
        }
    }

    public bool? GetMagicOnly(NicAdapter nic) =>
        Find(@"root\wmi", "MSNdis_DeviceWakeOnMagicPacketOnly", i => MatchesNdis(i, nic)) is { } obj ? Using(obj, o => o["EnableWakeOnMagicPacketOnly"] as bool?) : null;

    public void SetMagicOnly(NicAdapter nic, bool enable)
    {
        ManagementObject obj = Find(@"root\wmi", "MSNdis_DeviceWakeOnMagicPacketOnly", i => MatchesNdis(i, nic)) ?? throw new InvalidOperationException("The card has no magic-packet setting.");
        using (obj)
        {
            obj["EnableWakeOnMagicPacketOnly"] = enable;
            obj.Put();
        }
    }

    public KeywordState GetKeyword(NicAdapter nic, string keyword)
    {
        using RegistryKey? key = OpenAdapterKey(nic, writable: false);
        if (key is null)
        {
            return new KeywordState(false, null);
        }

        using RegistryKey? param = key.OpenSubKey(@"Ndi\params\" + keyword);
        object? value = key.GetValue(keyword);
        return new KeywordState(param is not null || value is not null, Convert.ToString(value, CultureInfo.InvariantCulture));
    }

    public void SetKeyword(NicAdapter nic, string keyword, string value)
    {
        using RegistryKey key = OpenAdapterKey(nic, writable: true) ?? throw new InvalidOperationException("The card's registry key was not found.");
        key.SetValue(keyword, value, RegistryValueKind.String);
    }

    public void ClearKeyword(NicAdapter nic, string keyword)
    {
        using RegistryKey? key = OpenAdapterKey(nic, writable: true);
        key?.DeleteValue(keyword, throwOnMissingValue: false);
    }

    private static RegistryKey? OpenAdapterKey(NicAdapter nic, bool writable)
    {
        using RegistryKey? root = Registry.LocalMachine.OpenSubKey(NetClassKey);
        if (root is null)
        {
            return null;
        }

        foreach (string name in root.GetSubKeyNames().Where(n => n.Length == 4 && n.All(char.IsDigit)))
        {
            RegistryKey? candidate = root.OpenSubKey(name, writable);
            if (candidate is not null && string.Equals(candidate.GetValue("NetCfgInstanceId") as string, nic.InterfaceGuid, StringComparison.OrdinalIgnoreCase))
            {
                return candidate;
            }

            candidate?.Dispose();
        }

        return null;
    }

    private static bool StartsWith(string instanceName, string pnp) =>
        pnp.Length > 0 && instanceName.StartsWith(pnp, StringComparison.OrdinalIgnoreCase);

    private static bool MatchesNdis(string instanceName, NicAdapter nic) =>
        StartsWith(instanceName, nic.PnpDeviceId) || string.Equals(instanceName, nic.Description, StringComparison.OrdinalIgnoreCase);

    private static ManagementObject? Find(string ns, string cls, Func<string, bool> match)
    {
        using var searcher = new ManagementObjectSearcher(new ManagementScope(ns), new ObjectQuery($"SELECT * FROM {cls}"));
        ManagementObject? found = null;
        foreach (ManagementObject obj in searcher.Get().Cast<ManagementObject>())
        {
            if (found is null && obj["InstanceName"] is string name && match(name))
            {
                found = obj;
            }
            else
            {
                obj.Dispose();
            }
        }

        return found;
    }

    private static T Using<T>(ManagementObject obj, Func<ManagementObject, T> read)
    {
        using (obj)
        {
            return read(obj);
        }
    }

    private static string Text(ManagementBaseObject obj, string name) => Convert.ToString(Value(obj, name), CultureInfo.InvariantCulture) ?? string.Empty;

    private static long Number(ManagementBaseObject obj, string name) => Value(obj, name) is { } v ? Convert.ToInt64(v, CultureInfo.InvariantCulture) : 0;

    /// <summary>A property this Windows version does not have reads as null instead of failing the whole adapter list.</summary>
    private static object? Value(ManagementBaseObject obj, string name)
    {
        try
        {
            return obj[name];
        }
        catch (ManagementException)
        {
            return null;
        }
    }
}

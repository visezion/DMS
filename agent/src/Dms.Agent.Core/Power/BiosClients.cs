using System.Globalization;

namespace Dms.Agent.Core.Power;

/// <summary>What a BIOS says about Wake-on-LAN. <see cref="Wol"/> is enabled / disabled / unknown.</summary>
public sealed record BiosSnapshot(
    bool Interface,
    string Wol,
    bool? PasswordSet,
    string? WolSetting,
    string? WolValue,
    IReadOnlyList<string> WolChoices,
    string? DeepSleepSetting,
    string? DeepSleepValue);

public enum BiosSetOutcome
{
    Ok,
    PasswordRefused,
    Failed,
}

public sealed record BiosSetResult(BiosSetOutcome Outcome, string? Detail = null);

/// <summary>
/// One vendor's built-in BIOS WMI interface. It can only read and change Wake-on-LAN and the vendor's "deep sleep / S5 power saving" switch that
/// blocks it; no other setting is ever touched. Vendor strings (<c>Dell</c>, <c>HP</c>, <c>Lenovo</c>) come from <see cref="BiosClients.VendorOf"/>.
/// </summary>
public interface IBiosVendorClient
{
    string Vendor { get; }

    BiosSnapshot Read();

    /// <summary>The Wake-on-LAN value to set, or null when the BIOS offers none that is suitable.</summary>
    string? PickWolValue(BiosSnapshot snapshot);

    /// <summary>The value that turns the deep-sleep switch off (<c>Disabled</c> on Dell, <c>Disable</c> on HP).</summary>
    string? DeepSleepOffValue { get; }

    bool IsWolEnabled(string? value);

    /// <summary>Sets one of the two settings read in the snapshot. The password is used for this call only.</summary>
    BiosSetResult Set(string setting, string value, BiosPassword? password);
}

public static class BiosClients
{
    /// <summary>dell | hp | lenovo | other.</summary>
    public static string VendorOf(string? manufacturer)
    {
        string m = (manufacturer ?? string.Empty).Trim().ToLowerInvariant();
        if (m.Contains("dell"))
        {
            return "dell";
        }

        if (m == "hp" || m.StartsWith("hp ", StringComparison.Ordinal) || m.Contains("hewlett") || m.Contains("hp inc"))
        {
            return "hp";
        }

        return m.Contains("lenovo") ? "lenovo" : "other";
    }

    public static IBiosVendorClient? Create(string vendor, IWmi wmi) => vendor switch
    {
        "dell" => new DellBiosClient(wmi),
        "hp" => new HpBiosClient(wmi),
        "lenovo" => new LenovoBiosClient(wmi),
        _ => null,
    };

    internal static string? Str(IReadOnlyDictionary<string, object?> row, params string[] names)
    {
        foreach (string name in names)
        {
            if (row.TryGetValue(name, out object? value) && value is not null)
            {
                return value switch
                {
                    string s => s,
                    IEnumerable<string> list => list.FirstOrDefault(),
                    Array a => a.Length > 0 ? Convert.ToString(a.GetValue(0), CultureInfo.InvariantCulture) : null,
                    _ => Convert.ToString(value, CultureInfo.InvariantCulture),
                };
            }
        }

        return null;
    }

    internal static List<string> List(IReadOnlyDictionary<string, object?> row, params string[] names)
    {
        foreach (string name in names)
        {
            if (row.TryGetValue(name, out object? value) && value is not null)
            {
                if (value is string s)
                {
                    return s.Split([',', ';'], StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries).ToList();
                }

                if (value is Array array)
                {
                    return array.Cast<object?>().Select(o => Convert.ToString(o, CultureInfo.InvariantCulture) ?? string.Empty).Where(x => x.Length > 0).ToList();
                }
            }
        }

        return [];
    }

    internal static long? Number(IReadOnlyDictionary<string, object?> row, params string[] names)
    {
        foreach (string name in names)
        {
            if (row.TryGetValue(name, out object? value) && value is not null)
            {
                if (value is bool b)
                {
                    return b ? 1 : 0;
                }

                if (long.TryParse(Convert.ToString(value, CultureInfo.InvariantCulture), NumberStyles.Integer, CultureInfo.InvariantCulture, out long n))
                {
                    return n;
                }
            }
        }

        return null;
    }

    internal static string WolState(IBiosVendorClient client, string? value) =>
        value is null ? "unknown" : client.IsWolEnabled(value) ? "enabled" : "disabled";
}

/// <summary>Dell: <c>root\dcim\sysman\biosattributes</c> (<c>EnumerationAttribute</c>, <c>BIOSAttributeInterface</c>), password state from <c>wmisecurity</c>.</summary>
public sealed class DellBiosClient(IWmi wmi) : IBiosVendorClient
{
    private const string Namespace = @"root\dcim\sysman\biosattributes";
    private const string SecurityNamespace = @"root\dcim\sysman\wmisecurity";

    public string Vendor => "dell";

    public string? DeepSleepOffValue => "Disabled";

    public bool IsWolEnabled(string? value) =>
        value is not null && !value.Equals("Disabled", StringComparison.OrdinalIgnoreCase) && !value.Equals("WlanOnly", StringComparison.OrdinalIgnoreCase);

    public BiosSnapshot Read()
    {
        (string? value, List<string> choices, bool found) wol = Attribute("WakeOnLan");
        (string? value, List<string> choices, bool found) deep = Attribute("DeepSleepCtrl");
        if (!wol.found)
        {
            return new BiosSnapshot(false, "unknown", null, null, null, [], null, null);
        }

        return new BiosSnapshot(true, BiosClients.WolState(this, wol.value), AdminPasswordSet(), "WakeOnLan", wol.value, wol.choices,
            deep.found ? "DeepSleepCtrl" : null, deep.found ? deep.value : null);
    }

    public string? PickWolValue(BiosSnapshot snapshot)
    {
        string? lanOnly = snapshot.WolChoices.FirstOrDefault(c => c.Equals("LanOnly", StringComparison.OrdinalIgnoreCase));
        return lanOnly ?? snapshot.WolChoices.FirstOrDefault(c => !c.Equals("Disabled", StringComparison.OrdinalIgnoreCase) && !c.Equals("WlanOnly", StringComparison.OrdinalIgnoreCase));
    }

    public BiosSetResult Set(string setting, string value, BiosPassword? password)
    {
        // SecType 0 = no password, 1 = administrator password (UTF-8 bytes) as the Dell WMI interface documents it.
        byte[] handle = password is null ? [] : (byte[])password.Utf8Bytes.Clone();
        try
        {
            IReadOnlyDictionary<string, object?> output = wmi.Invoke(Namespace, "BIOSAttributeInterface", "SetAttribute", new Dictionary<string, object?>
            {
                ["SecType"] = (byte)(password is null ? 0 : 1),
                ["SecHndCount"] = (uint)handle.Length,
                ["SecHandle"] = handle,
                ["AttributeName"] = setting,
                ["AttributeValue"] = value,
            });
            long code = BiosClients.Number(output, "Status", "ReturnValue") ?? 1;
            return code switch
            {
                0 => new BiosSetResult(BiosSetOutcome.Ok),
                3 => new BiosSetResult(BiosSetOutcome.PasswordRefused),
                _ => new BiosSetResult(BiosSetOutcome.Failed, $"Dell BIOS status {code}"),
            };
        }
        catch (WmiUnavailableException ex)
        {
            return new BiosSetResult(BiosSetOutcome.Failed, ex.Message);
        }
        finally
        {
            System.Security.Cryptography.CryptographicOperations.ZeroMemory(handle);
        }
    }

    private (string? Value, List<string> Choices, bool Found) Attribute(string name)
    {
        try
        {
            IReadOnlyList<IReadOnlyDictionary<string, object?>> rows = wmi.Query(Namespace, $"SELECT * FROM EnumerationAttribute WHERE AttributeName='{name}'");
            if (rows.Count == 0)
            {
                return (null, [], false);
            }

            return (BiosClients.Str(rows[0], "CurrentValue"), BiosClients.List(rows[0], "PossibleValue", "PossibleValues"), true);
        }
        catch (WmiUnavailableException)
        {
            return (null, [], false);
        }
    }

    private bool? AdminPasswordSet()
    {
        try
        {
            IReadOnlyList<IReadOnlyDictionary<string, object?>> rows = wmi.Query(SecurityNamespace, "SELECT * FROM PasswordObject WHERE NameId='Admin'");
            return rows.Count == 0 ? null : BiosClients.Number(rows[0], "IsPasswordSet") is { } n ? n != 0 : null;
        }
        catch (WmiUnavailableException)
        {
            return null;
        }
    }
}

/// <summary>HP: <c>root\HP\InstrumentedBIOS</c> (<c>HP_BIOSEnumeration</c>, <c>HP_BIOSSettingInterface</c>), password state from <c>HP_BIOSPassword</c> "Setup Password".</summary>
public sealed class HpBiosClient(IWmi wmi) : IBiosVendorClient
{
    private const string Namespace = @"root\HP\InstrumentedBIOS";
    private const string WolName = "Wake On LAN";
    private const string DeepSleepName = "S5 Maximum Power Savings";

    public string Vendor => "hp";

    public string? DeepSleepOffValue => "Disable";

    public bool IsWolEnabled(string? value) => value is not null && !value.Equals("Disable", StringComparison.OrdinalIgnoreCase) && !value.Equals("Disabled", StringComparison.OrdinalIgnoreCase);

    public BiosSnapshot Read()
    {
        (string? value, List<string> choices, bool found) wol = Setting(WolName);
        (string? value, List<string> choices, bool found) deep = Setting(DeepSleepName);
        if (!wol.found)
        {
            return new BiosSnapshot(false, "unknown", null, null, null, [], null, null);
        }

        return new BiosSnapshot(true, BiosClients.WolState(this, wol.value), SetupPasswordSet(), WolName, wol.value, wol.choices,
            deep.found ? DeepSleepName : null, deep.found ? deep.value : null);
    }

    public string? PickWolValue(BiosSnapshot snapshot)
    {
        string? preferred = snapshot.WolChoices.FirstOrDefault(c => c.Equals("Boot to Hard Drive", StringComparison.OrdinalIgnoreCase));
        return preferred ?? snapshot.WolChoices.FirstOrDefault(c => IsWolEnabled(c));
    }

    public BiosSetResult Set(string setting, string value, BiosPassword? password)
    {
        string secret = password is null ? string.Empty : "<utf-16/>" + password.AsString();
        try
        {
            IReadOnlyDictionary<string, object?> output = wmi.Invoke(Namespace, "HP_BIOSSettingInterface", "SetBIOSSetting", new Dictionary<string, object?>
            {
                ["Name"] = setting,
                ["Value"] = value,
                ["Password"] = secret,
            });
            long code = BiosClients.Number(output, "Return", "ReturnValue") ?? 2;
            return code switch
            {
                0 => new BiosSetResult(BiosSetOutcome.Ok),
                6 => new BiosSetResult(BiosSetOutcome.PasswordRefused),
                _ => new BiosSetResult(BiosSetOutcome.Failed, $"HP BIOS return code {code}"),
            };
        }
        catch (WmiUnavailableException ex)
        {
            return new BiosSetResult(BiosSetOutcome.Failed, ex.Message);
        }
    }

    private (string? Value, List<string> Choices, bool Found) Setting(string name)
    {
        try
        {
            IReadOnlyList<IReadOnlyDictionary<string, object?>> rows = wmi.Query(Namespace, $"SELECT * FROM HP_BIOSEnumeration WHERE Name='{name}'");
            if (rows.Count == 0)
            {
                return (null, [], false);
            }

            return (BiosClients.Str(rows[0], "CurrentValue", "Value"), BiosClients.List(rows[0], "PossibleValues"), true);
        }
        catch (WmiUnavailableException)
        {
            return (null, [], false);
        }
    }

    private bool? SetupPasswordSet()
    {
        foreach (string cls in new[] { "HP_BIOSPassword", "HP_BIOSSetting" })
        {
            try
            {
                IReadOnlyList<IReadOnlyDictionary<string, object?>> rows = wmi.Query(Namespace, $"SELECT * FROM {cls} WHERE Name='Setup Password'");
                if (rows.Count > 0)
                {
                    return BiosClients.Number(rows[0], "IsSet") is { } n ? n != 0 : null;
                }
            }
            catch (WmiUnavailableException)
            {
                // try the next class
            }
        }

        return null;
    }
}

/// <summary>Lenovo: <c>root\wmi</c> <c>Lenovo_BiosSetting</c>, <c>Lenovo_GetBiosSelections</c>, <c>Lenovo_SetBiosSetting</c> and <c>Lenovo_SaveBiosSettings</c>.</summary>
public sealed class LenovoBiosClient(IWmi wmi) : IBiosVendorClient
{
    private const string Namespace = @"root\wmi";

    public string Vendor => "lenovo";

    public string? DeepSleepOffValue => null; // Lenovo has no separate switch

    public bool IsWolEnabled(string? value) => value is not null && !value.Equals("Disable", StringComparison.OrdinalIgnoreCase) && !value.Equals("Disabled", StringComparison.OrdinalIgnoreCase);

    public BiosSnapshot Read()
    {
        try
        {
            foreach (IReadOnlyDictionary<string, object?> row in wmi.Query(Namespace, "SELECT * FROM Lenovo_BiosSetting"))
            {
                string? current = BiosClients.Str(row, "CurrentSetting");
                if (string.IsNullOrEmpty(current))
                {
                    continue;
                }

                string[] parts = current.Split(',', 2);
                string name = parts[0].Trim();
                if (!name.Equals("WakeOnLAN", StringComparison.OrdinalIgnoreCase) && !name.Equals("Wake on LAN", StringComparison.OrdinalIgnoreCase))
                {
                    continue;
                }

                string? value = parts.Length > 1 ? parts[1].Split(';')[0].Trim() : null;
                return new BiosSnapshot(true, BiosClients.WolState(this, value), PasswordSet(), name, value, Selections(name), null, null);
            }
        }
        catch (WmiUnavailableException)
        {
            // no interface
        }

        return new BiosSnapshot(false, "unknown", null, null, null, [], null, null);
    }

    public string? PickWolValue(BiosSnapshot snapshot)
    {
        foreach (string preferred in new[] { "ACOnly", "Primary", "Enable" })
        {
            string? match = snapshot.WolChoices.FirstOrDefault(c => c.Equals(preferred, StringComparison.OrdinalIgnoreCase));
            if (match is not null)
            {
                return match;
            }
        }

        return snapshot.WolChoices.FirstOrDefault(c => IsWolEnabled(c));
    }

    public BiosSetResult Set(string setting, string value, BiosPassword? password)
    {
        string secret = password is null ? string.Empty : "," + password.AsString() + ",ascii,us";
        try
        {
            IReadOnlyDictionary<string, object?> set = wmi.Invoke(Namespace, "Lenovo_SetBiosSetting", "SetBiosSetting", new Dictionary<string, object?> { ["parameter"] = $"{setting},{value}{secret}" });
            BiosSetResult first = Interpret(BiosClients.Str(set, "return", "Return", "ReturnValue"));
            if (first.Outcome != BiosSetOutcome.Ok)
            {
                return first;
            }

            IReadOnlyDictionary<string, object?> save = wmi.Invoke(Namespace, "Lenovo_SaveBiosSettings", "SaveBiosSettings", new Dictionary<string, object?> { ["parameter"] = password is null ? string.Empty : password.AsString() + ",ascii,us" });
            return Interpret(BiosClients.Str(save, "return", "Return", "ReturnValue"));
        }
        catch (WmiUnavailableException ex)
        {
            return new BiosSetResult(BiosSetOutcome.Failed, ex.Message);
        }
    }

    private static BiosSetResult Interpret(string? text)
    {
        if (string.Equals(text, "Success", StringComparison.OrdinalIgnoreCase))
        {
            return new BiosSetResult(BiosSetOutcome.Ok);
        }

        if (text is not null && text.Contains("denied", StringComparison.OrdinalIgnoreCase))
        {
            return new BiosSetResult(BiosSetOutcome.PasswordRefused);
        }

        return new BiosSetResult(BiosSetOutcome.Failed, "Lenovo BIOS answered: " + (text is { Length: > 0 } ? text[..Math.Min(text.Length, 60)] : "nothing"));
    }

    private List<string> Selections(string name)
    {
        try
        {
            IReadOnlyDictionary<string, object?> output = wmi.Invoke(Namespace, "Lenovo_GetBiosSelections", "GetBiosSelections", new Dictionary<string, object?> { ["Item"] = name });
            return BiosClients.List(output, "Selections");
        }
        catch (WmiUnavailableException)
        {
            return [];
        }
    }

    private bool? PasswordSet()
    {
        try
        {
            IReadOnlyList<IReadOnlyDictionary<string, object?>> rows = wmi.Query(Namespace, "SELECT * FROM Lenovo_BiosPasswordSettings");
            // PasswordState bits: 1 power-on, 2 supervisor, 4 system management, 8 hard disk.
            return rows.Count == 0 ? null : BiosClients.Number(rows[0], "PasswordState") is { } n ? (n & 2) != 0 : null;
        }
        catch (WmiUnavailableException)
        {
            return null;
        }
    }
}

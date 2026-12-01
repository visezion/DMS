using System.Text.Json;
using System.Text.RegularExpressions;
using Microsoft.Win32;

namespace Dms.Agent.Core.Lockdown;

public sealed record DeviceControlRuleResult(bool Compliant, string Message, Dictionary<string, object?>? Extra = null);

/// <summary>Machine-wide policy registry (HKLM) behind an interface; tests use a fake. Paths are relative to HKLM.</summary>
public interface IPolicyRegistry
{
    object? GetValue(string subKey, string name);
    void SetDword(string subKey, string name, int value);
    void SetString(string subKey, string name, string value);
    void DeleteValue(string subKey, string name);
    void DeleteSubKeyTree(string subKey);

    /// <summary>The string values of a key (name to value); empty when the key does not exist.</summary>
    IReadOnlyDictionary<string, string> GetStringValues(string subKey);
}

public sealed class MachinePolicyRegistry : IPolicyRegistry
{
    public object? GetValue(string subKey, string name)
    {
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(subKey, false);
        return key?.GetValue(name);
    }

    public void SetDword(string subKey, string name, int value)
    {
        using RegistryKey key = Registry.LocalMachine.CreateSubKey(subKey, true);
        key.SetValue(name, value, RegistryValueKind.DWord);
    }

    public void SetString(string subKey, string name, string value)
    {
        using RegistryKey key = Registry.LocalMachine.CreateSubKey(subKey, true);
        key.SetValue(name, value, RegistryValueKind.String);
    }

    public void DeleteValue(string subKey, string name)
    {
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(subKey, true);
        key?.DeleteValue(name, false);
    }

    public void DeleteSubKeyTree(string subKey) => Registry.LocalMachine.DeleteSubKeyTree(subKey, false);

    public IReadOnlyDictionary<string, string> GetStringValues(string subKey)
    {
        var result = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(subKey, false);
        if (key is not null)
        {
            foreach (string name in key.GetValueNames())
            {
                if (key.GetValue(name) is string s)
                {
                    result[name] = s;
                }
            }
        }

        return result;
    }
}

public interface IDeviceControlRule
{
    Task<DeviceControlRuleResult> ApplyAsync(JsonElement config, bool apply, CancellationToken cancellationToken);
}

/// <summary>
/// The <c>device_control</c> rule: removable storage deny / read-only per class and device installation restrictions by class, hardware id and instance id,
/// written to the documented Group Policy registry values under HKLM (honoured on Pro, Education and Enterprise). The existing generic <c>registry</c> rule can
/// write single values; this rule owns the list-shaped keys, validates them (it refuses to deny classes the machine cannot work without) and verifies the result.
/// Sources: Policy CSP ADMX_RemovableStorage (Device scope, Pro/Ent/Edu, Windows 10 2004 with KB5005101 and later) and Policy CSP DeviceInstallation (Microsoft Learn).
/// </summary>
public sealed partial class DeviceControlRule(IPolicyRegistry registry) : IDeviceControlRule
{
    public const string RemovableRoot = @"SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices";
    public const string RestrictionsKey = @"SOFTWARE\Policies\Microsoft\Windows\DeviceInstall\Restrictions";

    /// <summary>Removable storage classes with the GUIDs of the ADMX policies.</summary>
    public static readonly IReadOnlyDictionary<string, string> StorageClasses = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase)
    {
        ["removable_disks"] = "{53f5630d-b6bf-11d0-94f2-00a0c91efb8b}",
        ["cd_dvd"] = "{53f56308-b6bf-11d0-94f2-00a0c91efb8b}",
        ["floppy"] = "{53f56311-b6bf-11d0-94f2-00a0c91efb8b}",
        ["tape"] = "{53f5630b-b6bf-11d0-94f2-00a0c91efb8b}",
        ["wpd"] = "{6AC27878-A6FA-4155-BA85-F98F491D4F33}",
    };

    /// <summary>Device setup classes that may never be denied: the PC needs them to take input, show a screen, reach its disks and the network, and to enumerate USB at all.</summary>
    public static readonly IReadOnlyDictionary<string, string> ProtectedClasses = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase)
    {
        ["{745a17a0-74d3-11d0-b6fe-00a0c90f57da}"] = "HIDClass",
        ["{4d36e96b-e325-11ce-bfc1-08002be10318}"] = "Keyboard",
        ["{4d36e96f-e325-11ce-bfc1-08002be10318}"] = "Mouse",
        ["{36fc9e60-c465-11cf-8056-444553540000}"] = "USB (controllers and hubs)",
        ["{4d36e967-e325-11ce-bfc1-08002be10318}"] = "DiskDrive",
        ["{4d36e97b-e325-11ce-bfc1-08002be10318}"] = "SCSIAdapter",
        ["{4d36e96a-e325-11ce-bfc1-08002be10318}"] = "hdc (disk controllers)",
        ["{71a27cdd-812a-11d0-bec7-08002be2092f}"] = "Volume",
        ["{4d36e97d-e325-11ce-bfc1-08002be10318}"] = "System",
        ["{4d36e972-e325-11ce-bfc1-08002be10318}"] = "Net",
        ["{4d36e968-e325-11ce-bfc1-08002be10318}"] = "Display",
        ["{4d36e96e-e325-11ce-bfc1-08002be10318}"] = "Monitor",
    };

    private static readonly string[] ListNames = ["deny_device_classes", "deny_device_ids", "deny_instance_ids", "allow_device_classes", "allow_device_ids", "allow_instance_ids"];

    private static readonly IReadOnlyDictionary<string, string> RegistryNames = new Dictionary<string, string>
    {
        ["deny_device_classes"] = "DenyDeviceClasses",
        ["deny_device_ids"] = "DenyDeviceIDs",
        ["deny_instance_ids"] = "DenyInstanceIDs",
        ["allow_device_classes"] = "AllowDeviceClasses",
        ["allow_device_ids"] = "AllowDeviceIDs",
        ["allow_instance_ids"] = "AllowInstanceIDs",
    };

    [GeneratedRegex(@"^\{[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\}$")]
    private static partial Regex ClassGuid();

    /// <summary>One value to hold (or to be absent). <c>Value</c> null means "absent".</summary>
    public sealed record Setting(string SubKey, string Name, int? Dword);

    /// <summary>A numbered list key: values "1".."N" must equal <c>Items</c>; empty means the key must not exist.</summary>
    public sealed record ListSetting(string SubKey, IReadOnlyList<string> Items);

    public sealed record Plan(IReadOnlyList<Setting> Settings, IReadOnlyList<ListSetting> Lists);

    public Task<DeviceControlRuleResult> ApplyAsync(JsonElement config, bool apply, CancellationToken cancellationToken)
    {
        if (!TryBuildPlan(config, out Plan plan, out string error))
        {
            return Task.FromResult(new DeviceControlRuleResult(false, "invalid_config: " + error, new Dictionary<string, object?> { ["error_code"] = "invalid_config" }));
        }

        if (apply)
        {
            Apply(plan);
        }

        List<string> drift = Check(plan);
        return Task.FromResult(new DeviceControlRuleResult(
            drift.Count == 0,
            drift.Count == 0 ? "device control policy matches" : "device control policy differs: " + string.Join(", ", drift.Take(10)),
            new Dictionary<string, object?> { ["settings"] = plan.Settings.Count, ["lists"] = plan.Lists.Count, ["drift"] = drift.Take(25).ToList() }));
    }

    public bool TryBuildPlan(JsonElement config, out Plan plan, out string error)
    {
        var settings = new List<Setting>();
        var lists = new List<ListSetting>();
        plan = new Plan(settings, lists);
        error = string.Empty;
        if (config.ValueKind != JsonValueKind.Object)
        {
            error = "config must be an object";
            return false;
        }

        if (config.TryGetProperty("removable_storage", out var storage) && storage.ValueKind == JsonValueKind.Object)
        {
            foreach (var (key, guid) in StorageClasses)
            {
                if (!storage.TryGetProperty(key, out var modeNode))
                {
                    continue;
                }

                string mode = modeNode.ValueKind == JsonValueKind.String ? modeNode.GetString()!.ToLowerInvariant() : string.Empty;
                if (mode is not ("allow" or "read_only" or "deny"))
                {
                    error = $"removable_storage.{key} must be allow, read_only or deny";
                    return false;
                }

                string subKey = RemovableRoot + "\\" + guid;
                settings.Add(new Setting(subKey, "Deny_Read", mode == "deny" ? 1 : null));
                settings.Add(new Setting(subKey, "Deny_Write", mode is "deny" or "read_only" ? 1 : null));
            }

            if (storage.TryGetProperty("deny_all", out var denyAll) && denyAll.ValueKind is JsonValueKind.True or JsonValueKind.False)
            {
                settings.Add(new Setting(RemovableRoot, "Deny_All", denyAll.GetBoolean() ? 1 : null));
            }
        }

        if (config.TryGetProperty("device_install", out var install) && install.ValueKind == JsonValueKind.Object)
        {
            bool retroactive = install.TryGetProperty("retroactive", out var r) && r.ValueKind == JsonValueKind.True;
            foreach (string listName in ListNames)
            {
                if (!install.TryGetProperty(listName, out var arr))
                {
                    continue;
                }

                if (arr.ValueKind != JsonValueKind.Array)
                {
                    error = $"device_install.{listName} must be an array";
                    return false;
                }

                var items = new List<string>();
                foreach (var item in arr.EnumerateArray())
                {
                    string? text = item.ValueKind == JsonValueKind.String ? item.GetString()?.Trim() : null;
                    string? problem = ValidateItem(listName, text);
                    if (problem is not null)
                    {
                        error = $"device_install.{listName}: {problem}";
                        return false;
                    }

                    items.Add(text!);
                }

                if (items.Count > 200)
                {
                    error = $"device_install.{listName}: at most 200 entries";
                    return false;
                }

                items = items.Distinct(StringComparer.OrdinalIgnoreCase).ToList();
                string regName = RegistryNames[listName];
                settings.Add(new Setting(RestrictionsKey, regName, items.Count > 0 ? 1 : null));
                lists.Add(new ListSetting(RestrictionsKey + "\\" + regName, items));
                if (listName.StartsWith("deny_", StringComparison.Ordinal))
                {
                    settings.Add(new Setting(RestrictionsKey, regName + "Retroactive", items.Count > 0 && retroactive ? 1 : null));
                }
            }

            if (install.TryGetProperty("layered", out var layered) && layered.ValueKind is JsonValueKind.True or JsonValueKind.False)
            {
                settings.Add(new Setting(RestrictionsKey, "AllowDenyLayered", layered.GetBoolean() ? 1 : null));
            }
        }

        if (settings.Count == 0 && lists.Count == 0)
        {
            error = "nothing to configure (removable_storage and/or device_install expected)";
            return false;
        }

        return true;
    }

    private static string? ValidateItem(string listName, string? text)
    {
        if (string.IsNullOrWhiteSpace(text) || text.Length > 200 || text.Any(char.IsControl))
        {
            return "empty, too long or contains control characters";
        }

        if (listName.EndsWith("_classes", StringComparison.Ordinal))
        {
            if (!ClassGuid().IsMatch(text))
            {
                return $"'{text}' is not a class GUID in braces";
            }

            if (listName.StartsWith("deny_", StringComparison.Ordinal) && ProtectedClasses.TryGetValue(text, out string? name))
            {
                return $"class {name} {text} can not be denied (the PC would lose input, display, disks, network or USB)";
            }
        }
        else if (text.Contains('*') || text.Contains('?'))
        {
            return "wildcards are not supported by Windows device installation restrictions";
        }

        return null;
    }

    public void Apply(Plan plan)
    {
        foreach (Setting s in plan.Settings)
        {
            if (s.Dword is int v)
            {
                registry.SetDword(s.SubKey, s.Name, v);
            }
            else
            {
                registry.DeleteValue(s.SubKey, s.Name);
            }
        }

        foreach (ListSetting list in plan.Lists)
        {
            registry.DeleteSubKeyTree(list.SubKey);
            for (int i = 0; i < list.Items.Count; i++)
            {
                registry.SetString(list.SubKey, (i + 1).ToString(System.Globalization.CultureInfo.InvariantCulture), list.Items[i]);
            }
        }
    }

    public List<string> Check(Plan plan)
    {
        var drift = new List<string>();
        foreach (Setting s in plan.Settings)
        {
            object? actual = registry.GetValue(s.SubKey, s.Name);
            bool ok = s.Dword is int v ? actual is int i && i == v : actual is null;
            if (!ok)
            {
                drift.Add($"{Short(s.SubKey)}\\{s.Name}");
            }
        }

        foreach (ListSetting list in plan.Lists)
        {
            IReadOnlyDictionary<string, string> actual = registry.GetStringValues(list.SubKey);
            bool ok = actual.Count == list.Items.Count;
            for (int i = 0; ok && i < list.Items.Count; i++)
            {
                ok = actual.TryGetValue((i + 1).ToString(System.Globalization.CultureInfo.InvariantCulture), out string? value) && string.Equals(value, list.Items[i], StringComparison.OrdinalIgnoreCase);
            }

            if (!ok)
            {
                drift.Add(Short(list.SubKey) + " (list)");
            }
        }

        return drift;
    }

    private static string Short(string subKey) => subKey.Replace(@"SOFTWARE\Policies\Microsoft\Windows\", string.Empty, StringComparison.Ordinal);
}

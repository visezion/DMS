using System.Security;
using Dms.Freeze.Core.Abstractions;
using Microsoft.Win32;

namespace Dms.Freeze.Core.Platform;

/// <summary>Real HKLM access using the 64-bit registry view. Reads never throw: unreadable means <c>null</c>/empty.</summary>
public sealed class WindowsRegistryAccess : IRegistryAccess
{
    private const string HklmPrefix = "HKLM\\";

    public bool KeyExists(string keyPath)
    {
        using var key = OpenReadOnly(keyPath);
        return key is not null;
    }

    public object? GetValue(string keyPath, string valueName)
    {
        try
        {
            using var key = OpenReadOnly(keyPath);
            return key?.GetValue(valueName);
        }
        catch (Exception ex) when (ex is SecurityException or UnauthorizedAccessException or IOException)
        {
            return null;
        }
    }

    public IReadOnlyList<string> GetSubKeyNames(string keyPath)
    {
        try
        {
            using var key = OpenReadOnly(keyPath);
            return key?.GetSubKeyNames() ?? Array.Empty<string>();
        }
        catch (Exception ex) when (ex is SecurityException or UnauthorizedAccessException or IOException)
        {
            return Array.Empty<string>();
        }
    }

    public IReadOnlyList<string> GetValueNames(string keyPath)
    {
        try
        {
            using var key = OpenReadOnly(keyPath);
            return key?.GetValueNames() ?? Array.Empty<string>();
        }
        catch (Exception ex) when (ex is SecurityException or UnauthorizedAccessException or IOException)
        {
            return Array.Empty<string>();
        }
    }

    public void SetValue(string keyPath, string valueName, object value, RegistryValueType type)
    {
        using var hklm = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);
        using var key = hklm.CreateSubKey(SubPath(keyPath), writable: true)
            ?? throw new IOException($"Cannot open or create registry key {keyPath}");
        RegistryValueKind kind = type switch
        {
            RegistryValueType.DWord => RegistryValueKind.DWord,
            RegistryValueType.Binary => RegistryValueKind.Binary,
            RegistryValueType.MultiString => RegistryValueKind.MultiString,
            _ => RegistryValueKind.String,
        };
        key.SetValue(valueName, value, kind);
    }

    public bool DeleteValue(string keyPath, string valueName)
    {
        using var hklm = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);
        using var key = hklm.OpenSubKey(SubPath(keyPath), writable: true);
        if (key is null || Array.IndexOf(key.GetValueNames(), valueName) < 0)
        {
            return false;
        }

        key.DeleteValue(valueName, throwOnMissingValue: false);
        return true;
    }

    private static RegistryKey? OpenReadOnly(string keyPath)
    {
        using var hklm = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);
        return hklm.OpenSubKey(SubPath(keyPath), writable: false);
    }

    private static string SubPath(string keyPath)
    {
        if (!keyPath.StartsWith(HklmPrefix, StringComparison.OrdinalIgnoreCase))
        {
            throw new ArgumentException($"Only HKLM keys are supported: {keyPath}", nameof(keyPath));
        }

        return keyPath[HklmPrefix.Length..];
    }
}

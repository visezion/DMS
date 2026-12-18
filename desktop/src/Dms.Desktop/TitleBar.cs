using System.Runtime.InteropServices;
using Dms.Desktop.Core;
using Microsoft.Win32;

namespace Dms.Desktop;

/// <summary>Makes the window's own title bar follow the Windows app mode: dark title bar when Windows is dark, light when light.</summary>
internal static class TitleBar
{
    // DWMWA_USE_IMMERSIVE_DARK_MODE: 20 on Windows 10 20H1 and later and on Windows 11; 19 on the 2019 builds before it.
    private const int DarkModeAttribute = 20;
    private const int DarkModeAttributeBefore20H1 = 19;

    [DllImport("dwmapi.dll")]
    private static extern int DwmSetWindowAttribute(IntPtr hwnd, int attribute, ref int value, int size);

    public static bool WindowsIsDark()
    {
        try
        {
            using var key = Registry.CurrentUser.OpenSubKey(WindowTheme.PersonalizeKey);
            return WindowTheme.IsDark(key?.GetValue(WindowTheme.AppsUseLightThemeValue));
        }
        catch (Exception ex) when (ex is System.Security.SecurityException or UnauthorizedAccessException or IOException)
        {
            return false;
        }
    }

    /// <summary>Applies the mode to the title bar. Returns false on Windows versions without a dark title bar.</summary>
    public static bool Apply(IntPtr hwnd, bool dark)
    {
        if (hwnd == IntPtr.Zero || !OperatingSystem.IsWindowsVersionAtLeast(10, 0, 17763))
        {
            return false;
        }

        var value = dark ? 1 : 0;
        try
        {
            return DwmSetWindowAttribute(hwnd, DarkModeAttribute, ref value, sizeof(int)) == 0
                || DwmSetWindowAttribute(hwnd, DarkModeAttributeBefore20H1, ref value, sizeof(int)) == 0;
        }
        catch (Exception ex) when (ex is DllNotFoundException or EntryPointNotFoundException)
        {
            return false;
        }
    }
}

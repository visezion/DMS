namespace Dms.Desktop.Core;

/// <summary>Reads the Windows app mode (Settings, Personalization, Colors: "Choose your app mode").</summary>
public static class WindowTheme
{
    public const string PersonalizeKey = @"Software\Microsoft\Windows\CurrentVersion\Themes\Personalize";
    public const string AppsUseLightThemeValue = "AppsUseLightTheme";

    /// <summary>
    /// True when Windows apps are set to dark. The registry value is 0 for dark and 1 for light; a missing or unreadable
    /// value means light, which is the Windows default.
    /// </summary>
    public static bool IsDark(object? appsUseLightTheme) => appsUseLightTheme switch
    {
        int i => i == 0,
        long l => l == 0,
        _ => false,
    };
}

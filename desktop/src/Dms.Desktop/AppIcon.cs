using System.Reflection;

namespace Dms.Desktop;

internal static class AppIcon
{
    /// <summary>The shield icon embedded in the exe (also set as the exe's file icon via ApplicationIcon).</summary>
    public static Icon? Load()
    {
        using var stream = Assembly.GetExecutingAssembly().GetManifestResourceStream("app.ico");
        return stream is null ? null : new Icon(stream);
    }
}

using System.Text.Json;

namespace Dms.Desktop.Core;

public sealed class AppSettings
{
    /// <summary>Server origin such as https://host; empty until the first run dialog is done.</summary>
    public string Server { get; set; } = string.Empty;

    public int? WindowLeft { get; set; }
    public int? WindowTop { get; set; }
    public int? WindowWidth { get; set; }
    public int? WindowHeight { get; set; }
    public bool Maximized { get; set; }
    public double ZoomFactor { get; set; } = 1.0;
}

/// <summary>Reads and writes settings.json. Never throws on a missing or corrupt file.</summary>
public sealed class SettingsStore
{
    private static readonly JsonSerializerOptions Options = new() { WriteIndented = true };

    public SettingsStore(string path)
    {
        Path = path;
    }

    public string Path { get; }

    public AppSettings Load()
    {
        try
        {
            if (!File.Exists(Path))
            {
                return new AppSettings();
            }

            var settings = JsonSerializer.Deserialize<AppSettings>(File.ReadAllText(Path));
            return Sanitize(settings);
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException or NotSupportedException)
        {
            return new AppSettings();
        }
    }

    public void Save(AppSettings settings)
    {
        var directory = System.IO.Path.GetDirectoryName(Path);
        if (!string.IsNullOrEmpty(directory))
        {
            Directory.CreateDirectory(directory);
        }

        var temp = Path + ".tmp";
        File.WriteAllText(temp, JsonSerializer.Serialize(settings, Options));
        File.Move(temp, Path, overwrite: true);
    }

    private static AppSettings Sanitize(AppSettings? settings)
    {
        if (settings is null)
        {
            return new AppSettings();
        }

        // A hand-edited or damaged address is dropped so the first-run dialog asks again.
        settings.Server = ServerAddress.NormalizeOrNull(settings.Server) ?? string.Empty;
        if (double.IsNaN(settings.ZoomFactor) || settings.ZoomFactor < 0.25 || settings.ZoomFactor > 5.0)
        {
            settings.ZoomFactor = 1.0;
        }

        return settings;
    }
}

public static class AppPaths
{
    public static string DataRoot { get; } = System.IO.Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "DMS Desktop");

    public static string SettingsFile => System.IO.Path.Combine(DataRoot, "settings.json");

    public static string WebView2Folder => System.IO.Path.Combine(DataRoot, "WebView2");
}

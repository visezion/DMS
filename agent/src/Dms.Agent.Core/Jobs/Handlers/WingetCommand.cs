using System.Text.RegularExpressions;

namespace Dms.Agent.Core.Jobs.Handlers;

/// <summary>
/// Finds winget.exe and builds its command lines. The agent runs as LocalSystem, whose PATH usually does not contain the per-user
/// App Installer alias, so winget is also looked up in the App Installer package folder under Program Files\WindowsApps (the highest
/// version wins). Every value that goes onto the command line is checked against a strict pattern first, so nothing can add an argument.
/// </summary>
public static class WingetCommand
{
    public const string NotFoundCode = "winget_not_found";

    public const string NotFoundMessage = "winget (App Installer) is not installed on this PC. Install App Installer from Microsoft, or use an MSI or EXE package instead.";

    private static readonly Regex IdPattern = new("^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$", RegexOptions.Compiled);
    private static readonly Regex VersionPattern = new("^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$", RegexOptions.Compiled);
    private static readonly Regex SourcePattern = new("^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$", RegexOptions.Compiled);
    private static readonly Regex AppInstallerFolder = new(@"^Microsoft\.DesktopAppInstaller_(?<version>[0-9.]+)_(x64|arm64)__8wekyb3d8bbwe$", RegexOptions.Compiled | RegexOptions.IgnoreCase);

    /// <summary>The installer types winget can be asked for (--installer-type), for a package that offers several (for example MSI and MSIX).</summary>
    private static readonly HashSet<string> InstallerTypes = new(StringComparer.Ordinal) { "msi", "msix", "exe", "wix", "inno", "nullsoft", "burn", "portable", "zip", "appx" };

    /// <summary>The validated options of one winget job.</summary>
    public sealed record Options(string Id, string? Scope, string? Version, string Source, string? InstallerType = null);

    /// <summary>Reads and checks winget_id, scope (machine|user), version and source (default winget). Returns null with a reason when one is not acceptable.</summary>
    public static Options? Parse(Dictionary<string, object?> payload, out string problem)
    {
        string id = Read(payload, "winget_id");
        string scope = Read(payload, "scope").ToLowerInvariant();
        string version = Read(payload, "version");
        string source = Read(payload, "source");
        string installerType = Read(payload, "installer_type").ToLowerInvariant();
        problem = string.Empty;
        if (!IdPattern.IsMatch(id))
        {
            problem = id.Length == 0 ? "winget_id missing" : "winget_id is not a valid winget package id.";
            return null;
        }
        if (scope.Length > 0 && scope is not ("machine" or "user"))
        {
            problem = "scope must be machine or user.";
            return null;
        }
        if (version.Length > 0 && !VersionPattern.IsMatch(version))
        {
            problem = "version is not a valid package version.";
            return null;
        }
        if (installerType.Length > 0 && !InstallerTypes.Contains(installerType))
        {
            problem = "installer_type must be one of: " + string.Join(", ", InstallerTypes.Order()) + ".";
            return null;
        }
        if (source.Length == 0)
        {
            source = "winget";
        }
        if (!SourcePattern.IsMatch(source))
        {
            problem = "source is not a valid winget source name.";
            return null;
        }

        return new Options(id, scope.Length > 0 ? scope : null, version.Length > 0 ? version : null, source, installerType.Length > 0 ? installerType : null);
    }

    public static string InstallArguments(Options o)
    {
        var words = new List<string> { "install", "--id", o.Id, "--exact", "--source", o.Source };
        if (o.Version is not null)
        {
            words.AddRange(["--version", o.Version]);
        }
        if (o.Scope is not null)
        {
            words.AddRange(["--scope", o.Scope]);
        }
        if (o.InstallerType is not null)
        {
            words.AddRange(["--installer-type", o.InstallerType]);
        }
        words.AddRange(["--silent", "--accept-package-agreements", "--accept-source-agreements", "--disable-interactivity"]);
        return string.Join(' ', words);
    }

    /// <summary>
    /// No --source and no --scope: they only narrow which installed packages match, and on a lab PC "--source winget" did not match a
    /// PowerShell that winget had installed, so winget answered "no installed package found" and the uninstall counted as already done.
    /// The id alone finds the app however it was installed.
    /// </summary>
    public static string UninstallArguments(Options o) =>
        string.Join(' ', new[] { "uninstall", "--id", o.Id, "--exact", "--silent", "--accept-source-agreements", "--disable-interactivity" });

    private static readonly Regex VcLibsFolder = new(@"^Microsoft\.VCLibs\.140\.00(\.UWPDesktop)?_(?<version>[0-9.]+)_(?<arch>x64|arm64)__8wekyb3d8bbwe$", RegexOptions.Compiled | RegexOptions.IgnoreCase);

    /// <summary>Where and with which DLL folders winget has to start (see <see cref="StartEnvironment(string, Func{string, IEnumerable{string}})"/>).</summary>
    public sealed record RunEnvironment(string WorkingDirectory, string? PathPrefix);

    /// <summary>The real machine.</summary>
    public static RunEnvironment StartEnvironment(string wingetPath) =>
        StartEnvironment(wingetPath, dir => Directory.Exists(dir) ? Directory.EnumerateDirectories(dir) : []);

    /// <summary>
    /// winget.exe from the App Installer package needs the Visual C++ runtime that Windows normally supplies from the VCLibs framework
    /// packages it depends on. Started directly (as SYSTEM, without the app alias) those folders are not searched and winget fails at start
    /// with STATUS_DLL_NOT_FOUND (0xC0000135) on PCs without the Visual C++ Redistributable. So it is started in its own folder, with its
    /// folder and the newest VCLibs (UWPDesktop and plain) folders of the same architecture in front of PATH.
    /// </summary>
    public static RunEnvironment StartEnvironment(string wingetPath, Func<string, IEnumerable<string>> directories)
    {
        string folder = Path.GetDirectoryName(wingetPath) ?? string.Empty;
        string? windowsApps = Path.GetDirectoryName(folder);
        Match installer = AppInstallerFolder.Match(Path.GetFileName(folder));
        if (!installer.Success || string.IsNullOrEmpty(windowsApps))
        {
            return new RunEnvironment(folder, null); // a winget on PATH or the user alias finds its DLLs itself
        }
        string arch = folder.Contains("_arm64__", StringComparison.OrdinalIgnoreCase) ? "arm64" : "x64";

        var best = new Dictionary<bool, (Version Version, string Path)>();
        IEnumerable<string> candidates;
        try
        {
            candidates = directories(windowsApps).ToList();
        }
        catch (Exception)
        {
            candidates = [];
        }
        foreach (string candidate in candidates)
        {
            Match m = VcLibsFolder.Match(Path.GetFileName(candidate.TrimEnd('\\', '/')));
            if (!m.Success || !string.Equals(m.Groups["arch"].Value, arch, StringComparison.OrdinalIgnoreCase) || !Version.TryParse(m.Groups["version"].Value, out Version? version))
            {
                continue;
            }
            bool desktop = m.Groups[1].Success;
            if (!best.TryGetValue(desktop, out var current) || version > current.Version)
            {
                best[desktop] = (version, candidate);
            }
        }

        var prefix = new List<string> { folder };
        foreach (bool desktop in new[] { true, false })
        {
            if (best.TryGetValue(desktop, out var hit))
            {
                prefix.Add(hit.Path);
            }
        }

        return new RunEnvironment(folder, string.Join(';', prefix));
    }

    /// <summary>The real machine: PATH, then Program Files\WindowsApps, then the user's WindowsApps alias.</summary>
    public static string? Resolve() => Resolve(
        File.Exists,
        dir => Directory.Exists(dir) ? Directory.EnumerateDirectories(dir) : [],
        Environment.GetEnvironmentVariable("PATH"),
        Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles),
        Environment.GetEnvironmentVariable("LOCALAPPDATA"));

    /// <summary>The lookup itself, with the file system passed in (tests).</summary>
    public static string? Resolve(Func<string, bool> fileExists, Func<string, IEnumerable<string>> directories, string? path, string programFiles, string? localAppData)
    {
        foreach (string dir in (path ?? string.Empty).Split(';', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries))
        {
            string candidate = Path.Combine(dir, "winget.exe");
            if (fileExists(candidate))
            {
                return candidate;
            }
        }

        string windowsApps = Path.Combine(programFiles, "WindowsApps");
        string? best = null;
        Version? bestVersion = null;
        IEnumerable<string> folders;
        try
        {
            folders = directories(windowsApps).ToList();
        }
        catch (Exception)
        {
            folders = []; // SYSTEM can list it; an ordinary user cannot, which only means "not found here"
        }
        foreach (string folder in folders)
        {
            Match m = AppInstallerFolder.Match(Path.GetFileName(folder.TrimEnd('\\', '/')));
            if (!m.Success || !Version.TryParse(m.Groups["version"].Value, out Version? version))
            {
                continue;
            }
            string candidate = Path.Combine(folder, "winget.exe");
            if ((bestVersion is null || version > bestVersion) && fileExists(candidate))
            {
                best = candidate;
                bestVersion = version;
            }
        }
        if (best is not null)
        {
            return best;
        }

        if (!string.IsNullOrEmpty(localAppData))
        {
            string alias = Path.Combine(localAppData, "Microsoft", "WindowsApps", "winget.exe");
            if (fileExists(alias))
            {
                return alias;
            }
        }

        return null;
    }

    private static string Read(Dictionary<string, object?> payload, string key) =>
        payload.TryGetValue(key, out object? value) && value is not null ? (value.ToString() ?? string.Empty).Trim() : string.Empty;
}

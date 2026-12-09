using System.Text;
using System.Text.RegularExpressions;
using Microsoft.Win32;

namespace Dms.Agent.Core.Printing;

/// <summary>Where the PaperCut client lives and its autostart entry. The real one reads Program Files and the registry; tests substitute a fake.</summary>
public interface IPaperCutHost
{
    /// <summary>The install folder (containing <c>pc-client.exe</c>) found in the fixed Program Files locations or the MSI uninstall key; never a payload value.</summary>
    string? FindInstallDirectory();

    /// <summary>Whether the client already starts with Windows (a Run value or a Startup folder item that is not DMS's).</summary>
    bool HasStartupEntry();

    bool HasDmsRunEntry();

    void SetDmsRunEntry(string command);

    void RemoveDmsRunEntry();
}

public sealed record PaperCutOutcome(string Status, string Message);

/// <summary>
/// Writes only the allowlisted keys <c>server-name</c>, <c>server-ip</c> and <c>server-port</c> into the PaperCut client's
/// <c>config.properties</c> (atomically, every other line untouched) and adds an HKLM Run autostart only when the client has none. Everything
/// DMS wrote is recorded in the ledger; <c>present=false</c> undoes exactly that.
/// </summary>
public sealed class PaperCutClientConfigurator(IPaperCutHost host, PrintLedger ledger)
{
    public const string ConfigFileName = "config.properties";
    public const string ClientExe = "pc-client.exe";
    public const string RunArguments = "--silent --minimized";

    internal static readonly string[] AllowedKeys = ["server-name", "server-ip", "server-port"];

    private static readonly Encoding Latin1 = Encoding.Latin1;

    public PaperCutOutcome Apply(PaperCutDesired? desired)
    {
        if (desired is null)
        {
            return new PaperCutOutcome("not_managed", string.Empty);
        }

        try
        {
            return desired.Present ? Configure(desired) : Undo();
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or System.Security.SecurityException)
        {
            return new PaperCutOutcome("failed", Truncate(ex.Message));
        }
    }

    private PaperCutOutcome Configure(PaperCutDesired desired)
    {
        string? directory = host.FindInstallDirectory();
        if (directory is null)
        {
            return new PaperCutOutcome("not_installed", "The PaperCut client is not installed.");
        }

        string path = Path.Combine(directory, ConfigFileName);
        string original = File.Exists(path) ? Latin1.GetString(File.ReadAllBytes(path)) : string.Empty;
        string eol = original.Contains("\r\n", StringComparison.Ordinal) ? "\r\n" : original.Contains('\n') ? "\n" : "\r\n";
        List<string> lines = SplitLines(original);
        bool changed = false;
        LedgerPaperCut record = ledger.PaperCut;
        var wanted = new (string Key, string Value)[]
        {
            ("server-name", desired.ServerName), ("server-ip", desired.ServerIp), ("server-port", desired.ServerPort),
        };

        foreach ((string key, string value) in wanted)
        {
            string? current = Get(lines, key);
            if (value.Length == 0)
            {
                if (current is not null)
                {
                    Remember(record, key, string.Empty, current);
                    RemoveKey(lines, key);
                    changed = true;
                }

                continue;
            }

            if (string.Equals(current, value, StringComparison.Ordinal))
            {
                continue;
            }

            Remember(record, key, value, current);
            Set(lines, key, value);
            changed = true;
        }

        if (changed)
        {
            WriteAtomic(path, string.Join(eol, lines) + eol);
        }

        bool runAdded = false;
        if (!host.HasDmsRunEntry() && (record.RunEntryAdded || !host.HasStartupEntry()))
        {
            host.SetDmsRunEntry($"\"{Path.Combine(directory, ClientExe)}\" {RunArguments}");
            record.RunEntryAdded = true;
            runAdded = true;
        }

        ledger.SavePaperCut();
        return changed || runAdded
            ? new PaperCutOutcome("configured", runAdded ? "Configuration written; autostart added." : "Configuration written.")
            : new PaperCutOutcome("unchanged", string.Empty);
    }

    private static void Remember(LedgerPaperCut record, string key, string written, string? previous)
    {
        // The first record keeps the line DMS originally replaced; later changes only update the value DMS wrote.
        if (record.Keys.TryGetValue(key, out LedgerPaperCutKey? existing))
        {
            existing.Written = written;
            return;
        }

        record.Keys[key] = new LedgerPaperCutKey { Written = written, Previous = previous };
    }

    private PaperCutOutcome Undo()
    {
        LedgerPaperCut record = ledger.PaperCut;
        if (record.IsEmpty)
        {
            return new PaperCutOutcome("unchanged", string.Empty);
        }

        bool changed = false;
        string? directory = record.Keys.Count > 0 ? host.FindInstallDirectory() : null;
        if (directory is not null)
        {
            string path = Path.Combine(directory, ConfigFileName);
            if (File.Exists(path))
            {
                string original = Latin1.GetString(File.ReadAllBytes(path));
                string eol = original.Contains("\r\n", StringComparison.Ordinal) ? "\r\n" : original.Contains('\n') ? "\n" : "\r\n";
                List<string> lines = SplitLines(original);
                foreach ((string key, LedgerPaperCutKey entry) in record.Keys)
                {
                    if (!AllowedKeys.Contains(key, StringComparer.Ordinal))
                    {
                        continue;
                    }

                    string? current = Get(lines, key);
                    // Only a value that is still the one DMS wrote is undone; a value somebody changed since is theirs.
                    if (!string.Equals(current ?? string.Empty, entry.Written, StringComparison.Ordinal))
                    {
                        continue;
                    }

                    if (entry.Previous is null)
                    {
                        RemoveKey(lines, key);
                    }
                    else
                    {
                        Set(lines, key, entry.Previous);
                    }

                    changed = true;
                }

                if (changed)
                {
                    WriteAtomic(path, string.Join(eol, lines) + eol);
                }
            }
        }

        if (record.RunEntryAdded)
        {
            if (host.HasDmsRunEntry())
            {
                host.RemoveDmsRunEntry();
                changed = true;
            }
        }

        record.Keys.Clear();
        record.RunEntryAdded = false;
        ledger.SavePaperCut();
        return changed ? new PaperCutOutcome("removed", "What DMS added was removed.") : new PaperCutOutcome("unchanged", string.Empty);
    }

    // ---- config.properties line handling (key = value, # and ! comments, every other line kept as it is) ----

    private static List<string> SplitLines(string text)
    {
        if (text.Length == 0)
        {
            return [];
        }

        List<string> lines = text.Split(["\r\n", "\n"], StringSplitOptions.None).ToList();
        if (lines.Count > 0 && lines[^1].Length == 0)
        {
            lines.RemoveAt(lines.Count - 1);
        }

        return lines;
    }

    private static bool IsKeyLine(string line, string key, out string value)
    {
        value = string.Empty;
        Match m = Regex.Match(line, @"^\s*([^\s=:#!][^\s=:]*)\s*[=:]\s*(.*?)\s*\z", RegexOptions.CultureInvariant);
        if (!m.Success || !string.Equals(m.Groups[1].Value, key, StringComparison.Ordinal))
        {
            return false;
        }

        value = m.Groups[2].Value;
        return true;
    }

    private static string? Get(List<string> lines, string key)
    {
        string? found = null;
        foreach (string line in lines)
        {
            if (IsKeyLine(line, key, out string value))
            {
                found = value; // the last assignment wins, as in java.util.Properties
            }
        }

        return found;
    }

    private static void Set(List<string> lines, string key, string value)
    {
        int first = -1;
        for (int i = lines.Count - 1; i >= 0; i--)
        {
            if (IsKeyLine(lines[i], key, out _))
            {
                if (first >= 0)
                {
                    lines.RemoveAt(first);
                }

                first = i;
            }
        }

        string line = $"{key}={value}";
        if (first >= 0)
        {
            lines[first] = line;
        }
        else
        {
            lines.Add(line);
        }
    }

    private static void RemoveKey(List<string> lines, string key) => lines.RemoveAll(l => IsKeyLine(l, key, out _));

    private static void WriteAtomic(string path, string content)
    {
        string temp = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            File.WriteAllBytes(temp, Latin1.GetBytes(content));
            File.Move(temp, path, true);
        }
        finally
        {
            if (File.Exists(temp))
            {
                File.Delete(temp);
            }
        }
    }

    private static string Truncate(string message) => message.Length <= 300 ? message : message[..300];
}

/// <summary>The real <see cref="IPaperCutHost"/>.</summary>
public sealed class SystemPaperCutHost : IPaperCutHost
{
    private const string RunKeyPath = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Run";
    public const string DmsRunValueName = "DMS PaperCut Client";

    private static readonly string[] FolderNames = ["PaperCut MF Client", "PaperCut NG Client", "PaperCut Client", "PaperCut"];

    public string? FindInstallDirectory()
    {
        foreach (string root in ProgramFilesRoots())
        {
            foreach (string name in FolderNames)
            {
                string candidate = Path.Combine(root, name);
                if (File.Exists(Path.Combine(candidate, PaperCutClientConfigurator.ClientExe)))
                {
                    return candidate;
                }
            }
        }

        foreach (RegistryView view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
        {
            try
            {
                using RegistryKey baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view);
                using RegistryKey? uninstall = baseKey.OpenSubKey(@"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall");
                foreach (string sub in uninstall?.GetSubKeyNames() ?? [])
                {
                    using RegistryKey? app = uninstall!.OpenSubKey(sub);
                    string display = app?.GetValue("DisplayName") as string ?? string.Empty;
                    string location = (app?.GetValue("InstallLocation") as string ?? string.Empty).Trim().TrimEnd('\\');
                    if (display.StartsWith("PaperCut", StringComparison.OrdinalIgnoreCase) && display.Contains("Client", StringComparison.OrdinalIgnoreCase)
                        && location.Length > 0 && UnderProgramFiles(location) && File.Exists(Path.Combine(location, PaperCutClientConfigurator.ClientExe)))
                    {
                        return location;
                    }
                }
            }
            catch (Exception ex) when (ex is System.Security.SecurityException or UnauthorizedAccessException or IOException)
            {
                // Registry unreadable: fall through to "not installed".
            }
        }

        return null;
    }

    public bool HasStartupEntry()
    {
        foreach (RegistryView view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
        {
            try
            {
                using RegistryKey baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view);
                using RegistryKey? run = baseKey.OpenSubKey(RunKeyPath);
                foreach (string name in run?.GetValueNames() ?? [])
                {
                    if (!string.Equals(name, DmsRunValueName, StringComparison.OrdinalIgnoreCase)
                        && (run!.GetValue(name)?.ToString() ?? string.Empty).Contains("pc-client", StringComparison.OrdinalIgnoreCase))
                    {
                        return true;
                    }
                }
            }
            catch (Exception ex) when (ex is System.Security.SecurityException or UnauthorizedAccessException or IOException)
            {
            }
        }

        try
        {
            string startup = Environment.GetFolderPath(Environment.SpecialFolder.CommonStartup);
            return startup.Length > 0 && Directory.Exists(startup)
                && Directory.EnumerateFiles(startup).Any(f => Path.GetFileName(f).Contains("PaperCut", StringComparison.OrdinalIgnoreCase) || Path.GetFileName(f).Contains("pc-client", StringComparison.OrdinalIgnoreCase));
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return false;
        }
    }

    public bool HasDmsRunEntry()
    {
        using RegistryKey? run = Registry.LocalMachine.OpenSubKey(RunKeyPath);
        return run?.GetValue(DmsRunValueName) is not null;
    }

    public void SetDmsRunEntry(string command)
    {
        using RegistryKey run = Registry.LocalMachine.CreateSubKey(RunKeyPath);
        run.SetValue(DmsRunValueName, command, RegistryValueKind.String);
    }

    public void RemoveDmsRunEntry()
    {
        using RegistryKey? run = Registry.LocalMachine.OpenSubKey(RunKeyPath, writable: true);
        run?.DeleteValue(DmsRunValueName, throwOnMissingValue: false);
    }

    private static IEnumerable<string> ProgramFilesRoots()
    {
        foreach (Environment.SpecialFolder folder in new[] { Environment.SpecialFolder.ProgramFiles, Environment.SpecialFolder.ProgramFilesX86 })
        {
            string path = Environment.GetFolderPath(folder);
            if (path.Length > 0)
            {
                yield return path;
            }
        }
    }

    private static bool UnderProgramFiles(string location)
    {
        string full = Path.GetFullPath(location);
        return ProgramFilesRoots().Any(root => full.StartsWith(Path.GetFullPath(root) + Path.DirectorySeparatorChar, StringComparison.OrdinalIgnoreCase));
    }
}

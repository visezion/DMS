using System.Diagnostics.Eventing.Reader;
using System.Text;
using System.Xml.Linq;
using Dms.Agent.Core.Jobs.Handlers;
using Microsoft.Win32;

namespace Dms.Agent.Core.Lockdown;

/// <summary>Runs a program and returns its exit code and output. Tests substitute a fake; production uses <see cref="ProcessRunner"/>.</summary>
public interface IProcessExecutor
{
    Task<(int ExitCode, string StdOut, string StdErr)> RunAsync(string fileName, string arguments, CancellationToken cancellationToken);
}

/// <summary>Facts about this Windows that decide how App Control is deployed.</summary>
public interface IAppControlOsInfo
{
    int BuildNumber { get; }
    string EditionId { get; }
    string DisplayVersion { get; }

    /// <summary><c>true</c>/<c>false</c> when known, <c>null</c> when the machine cannot tell (not UEFI, no key).</summary>
    bool? SecureBootEnabled { get; }
}

/// <summary>Turns policy XML into the binary <c>.cip</c> format (<c>ConvertFrom-CIPolicy</c> in the ConfigCI module).</summary>
public interface IPolicyCompiler
{
    Task<(bool Ok, string Message)> CompileAsync(string xmlPath, string cipPath, CancellationToken cancellationToken);
}

/// <summary>Where the inbox sample policies and the policy folders are. Injectable so that tests stay in a temp folder.</summary>
public sealed class AppControlPaths
{
    public AppControlPaths(string windowsDirectory, string systemDirectory, string programFiles, string stateDirectory, string workDirectory)
    {
        WindowsDirectory = windowsDirectory;
        SystemDirectory = systemDirectory;
        ProgramFiles = programFiles;
        StateDirectory = stateDirectory;
        WorkDirectory = workDirectory;
    }

    public string WindowsDirectory { get; }
    public string SystemDirectory { get; }
    public string ProgramFiles { get; }

    /// <summary>Must be a folder that survives a restart of a protected device (the agent state folder <c>%ProgramData%\DMS\Agent\state</c> is excluded from the restore).</summary>
    public string StateDirectory { get; }

    public string WorkDirectory { get; }

    public string ExamplePoliciesDirectory => Path.Combine(WindowsDirectory, "schemas", "CodeIntegrity", "ExamplePolicies");
    public string ActivePoliciesDirectory => Path.Combine(SystemDirectory, "CodeIntegrity", "CiPolicies", "Active");
    public string CiToolPath => Path.Combine(SystemDirectory, "CiTool.exe");
    public string PowerShellPath => Path.Combine(SystemDirectory, "WindowsPowerShell", "v1.0", "powershell.exe");

    public IReadOnlyList<string> DefaultDmsPaths => [Path.Combine(ProgramFiles, "DMS Agent") + @"\*", Path.Combine(ProgramFiles, "DMS Freeze") + @"\*"];

    public static AppControlPaths Default()
    {
        string programData = Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData);
        return new AppControlPaths(
            Environment.GetFolderPath(Environment.SpecialFolder.Windows),
            Environment.SystemDirectory,
            Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles),
            Path.Combine(programData, "DMS", "Agent", "state", "app-control"),
            Path.Combine(programData, "DMS", "Agent", "state", "app-control", "work"));
    }
}

/// <summary>One event of the <c>Microsoft-Windows-CodeIntegrity/Operational</c> log.</summary>
public sealed record CodeIntegrityEvent(int EventId, DateTimeOffset TimeUtc, IReadOnlyDictionary<string, string> Data);

public interface ICodeIntegrityEventSource
{
    /// <summary>Events 3076 and 3077 since <paramref name="sinceUtc"/>, newest first, at most <paramref name="maxEvents"/>. <c>Truncated</c> says that more existed.</summary>
    (IReadOnlyList<CodeIntegrityEvent> Events, bool Truncated) Read(DateTimeOffset sinceUtc, int maxEvents);
}

public sealed class ProcessRunnerExecutor : IProcessExecutor
{
    private static readonly TimeSpan Timeout = TimeSpan.FromMinutes(3);

    public async Task<(int ExitCode, string StdOut, string StdErr)> RunAsync(string fileName, string arguments, CancellationToken cancellationToken)
    {
        using var cts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        cts.CancelAfter(Timeout);
        return await ProcessRunner.RunAsync(fileName, arguments, cts.Token).ConfigureAwait(false);
    }
}

public sealed class RegistryAppControlOsInfo : IAppControlOsInfo
{
    public int BuildNumber { get; } = Environment.OSVersion.Version.Build;
    public string EditionId { get; } = ReadString("EditionID");
    public string DisplayVersion { get; } = ReadString("DisplayVersion");

    public bool? SecureBootEnabled
    {
        get
        {
            try
            {
                using RegistryKey? key = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Control\SecureBoot\State");
                return key?.GetValue("UEFISecureBootEnabled") is int v ? v == 1 : null;
            }
            catch (Exception)
            {
                return null;
            }
        }
    }

    private static string ReadString(string name)
    {
        try
        {
            using RegistryKey? key = Registry.LocalMachine.OpenSubKey(@"SOFTWARE\Microsoft\Windows NT\CurrentVersion");
            return key?.GetValue(name) as string ?? string.Empty;
        }
        catch (Exception)
        {
            return string.Empty;
        }
    }
}

/// <summary>Compiles with <c>ConvertFrom-CIPolicy</c> through Windows PowerShell 5.1 (the ConfigCI module is not in PowerShell 7). Available on Pro, Education and Enterprise; not on Home.</summary>
public sealed class PowerShellPolicyCompiler(IProcessExecutor executor, AppControlPaths paths) : IPolicyCompiler
{
    public async Task<(bool Ok, string Message)> CompileAsync(string xmlPath, string cipPath, CancellationToken cancellationToken)
    {
        string script = "$ErrorActionPreference='Stop'; if (-not (Get-Command ConvertFrom-CIPolicy -ErrorAction SilentlyContinue)) { Write-Error 'ConvertFrom-CIPolicy is not available (ConfigCI module missing)'; exit 3 }; "
            + $"ConvertFrom-CIPolicy -XmlFilePath {PowerShellQuote(xmlPath)} -BinaryFilePath {PowerShellQuote(cipPath)} | Out-Null";
        (int code, string output, string error) = await executor.RunAsync(paths.PowerShellPath, EncodedArguments(script), cancellationToken).ConfigureAwait(false);
        if (code == 0 && File.Exists(cipPath))
        {
            return (true, "compiled");
        }

        string text = (error + " " + output).Trim();
        return (false, code == 3 ? "compiler_unavailable: ConvertFrom-CIPolicy is not available on this edition; supply a pre-compiled custom_cip_base64" : "compile_failed: " + Clip(text, 300));
    }

    public static string PowerShellQuote(string value) => "'" + value.Replace("'", "''") + "'";

    /// <summary>Arguments for <c>powershell.exe</c> with the script passed as <c>-EncodedCommand</c> (no script file, no execution policy override).</summary>
    public static string EncodedArguments(string script)
        => "-NoLogo -NoProfile -NonInteractive -EncodedCommand " + Convert.ToBase64String(Encoding.Unicode.GetBytes(script));

    private static string Clip(string text, int max) => text.Length <= max ? text : text[..max];
}

/// <summary>Reads events 3076/3077 with <see cref="EventLogReader"/> (newest first, bounded).</summary>
public sealed class EventLogCodeIntegrityEventSource : ICodeIntegrityEventSource
{
    public const string LogName = "Microsoft-Windows-CodeIntegrity/Operational";

    public (IReadOnlyList<CodeIntegrityEvent> Events, bool Truncated) Read(DateTimeOffset sinceUtc, int maxEvents)
    {
        var result = new List<CodeIntegrityEvent>();
        string since = sinceUtc.UtcDateTime.ToString("yyyy-MM-ddTHH:mm:ss.fffZ", System.Globalization.CultureInfo.InvariantCulture);
        string query = $"*[System[(EventID=3076 or EventID=3077) and TimeCreated[@SystemTime>='{since}']]]";
        try
        {
            using var reader = new EventLogReader(new EventLogQuery(LogName, PathType.LogName, query) { ReverseDirection = true });
            for (EventRecord? record = reader.ReadEvent(); record is not null; record = reader.ReadEvent())
            {
                using (record)
                {
                    if (result.Count >= maxEvents)
                    {
                        return (result, true);
                    }

                    var data = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
                    foreach (XElement d in XElement.Parse(record.ToXml()).Descendants().Where(e => e.Name.LocalName == "Data"))
                    {
                        if ((string?)d.Attribute("Name") is { } name)
                        {
                            data[name] = d.Value;
                        }
                    }

                    result.Add(new CodeIntegrityEvent(record.Id, new DateTimeOffset(record.TimeCreated?.ToUniversalTime() ?? DateTime.UtcNow, TimeSpan.Zero), data));
                }
            }
        }
        catch (EventLogNotFoundException)
        {
            // The log does not exist (no policy has ever been loaded).
        }
        catch (EventLogException)
        {
            // Unreadable: report what was read.
        }

        return (result, false);
    }
}

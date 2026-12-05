using System.Diagnostics.Eventing.Reader;
using System.Globalization;
using System.Net.Security;
using System.Net.Sockets;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text.RegularExpressions;
using System.Xml.Linq;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Security;
using Microsoft.Win32;

namespace Dms.Agent.Core.Identity.Logon;

/// <summary>Where the DMS Identity Agent lives on disk. Every path can be moved for tests; production uses <see cref="FromEnvironment"/>.</summary>
public sealed record LogonPaths(string InstallRoot, string DataRoot, string StagingRoot)
{
    public const string ServiceName = "DmsLogonService";
    public const string ServiceDisplayName = "DMS Logon Service";
    public const string PipeName = "DmsLogon.v1";
    public const string ProviderDllName = "DmsCredentialProvider.dll";
    public const string ServiceExeName = "DmsLogonService.exe";
    public const string ManifestName = "identity-manifest.json";

    /// <summary>The pointer to the active version (written atomically, read by humans and tools; the service itself is registered with the version folder).</summary>
    public string CurrentPointer => Path.Combine(InstallRoot, "current.json");

    public string ConfigFile => Path.Combine(DataRoot, "config.json");

    /// <summary>Written by the logon service, read here. May be missing.</summary>
    public string StatusFile => Path.Combine(DataRoot, "status.json");

    /// <summary>What the agent knows about its own install (versions, CLSIDs, crash flag).</summary>
    public string StateFile => Path.Combine(DataRoot, "agent-state.json");

    public string VersionDirectory(string version) => Path.Combine(InstallRoot, version);

    public static LogonPaths FromEnvironment()
    {
        string programFiles = Environment.GetEnvironmentVariable("ProgramFiles") ?? @"C:\Program Files";
        string programData = Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData";
        string data = Path.Combine(programData, "DMS", "Identity");
        return new LogonPaths(Path.Combine(programFiles, "DMS", "Identity"), data, Path.Combine(data, "staging"));
    }
}

/// <summary>Controls the Windows service of the logon component. Production calls <c>sc.exe</c>; tests record the calls.</summary>
public interface ILogonServiceControl
{
    bool Exists();

    bool IsRunning();

    /// <summary>Creates the service (automatic start, LocalSystem, recovery options) or points an existing one at <paramref name="binaryPath"/>.</summary>
    Task CreateOrUpdateAsync(string binaryPath, CancellationToken cancellationToken);

    Task StartAsync(CancellationToken cancellationToken);

    /// <summary>Stops the service and waits until it is stopped. Does nothing when there is no service.</summary>
    Task StopAsync(CancellationToken cancellationToken);

    Task DeleteAsync(CancellationToken cancellationToken);
}

/// <summary>Registers the credential provider with Windows (COM class plus the <c>Credential Providers</c> key). Production writes HKLM; tests keep a list.</summary>
public interface ICredentialProviderRegistry
{
    bool IsRegistered(string clsid);

    void Register(string clsid, string dllPath);

    void Unregister(string clsid);

    /// <summary>The DLL path the COM class currently points at, or <c>null</c>.</summary>
    string? RegisteredPath(string clsid);

    /// <summary>The "University sign-in only" filter (same DLL, its own COM class, the <c>Credential Provider Filters</c> key). It acts only when config.json says so.</summary>
    bool IsFilterRegistered(string clsid);

    void RegisterFilter(string clsid, string dllPath);

    void UnregisterFilter(string clsid);
}

/// <summary>The Windows policy <c>HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System\DontDisplayLastUserName</c> (DWORD). Production writes HKLM; tests keep a value.</summary>
public interface ILogonSignInPolicy
{
    /// <summary>The current value, or <c>null</c> when it does not exist.</summary>
    int? GetDontDisplayLastUserName();

    /// <summary>Writes the DWORD, or deletes the value when <paramref name="value"/> is <c>null</c>.</summary>
    void SetDontDisplayLastUserName(int? value);
}

/// <summary>Applies the "SYSTEM and Administrators only" ACL.</summary>
public interface ILogonAcl
{
    void RestrictDirectory(string path);

    void RestrictFile(string path);
}

/// <summary>Short reachability test of one bridge URL (never sends credentials or any request body).</summary>
public interface IBridgeProbe
{
    Task<bool> IsReachableAsync(Uri bridge, TimeSpan timeout, CancellationToken cancellationToken);
}

/// <summary>Reads LogonUI crash evidence that names the DMS credential provider.</summary>
public interface ILogonCrashSource
{
    /// <summary>Times of the faults of LogonUI.exe in <c>DmsCredentialProvider.dll</c> since <paramref name="sinceUtc"/>.</summary>
    IReadOnlyList<DateTimeOffset> ReadFaults(DateTimeOffset sinceUtc);
}

/// <summary>Downloads the package under the agent's download rules and reports the measured hash and the signature state.</summary>
public interface ILogonPackageFetcher
{
    Task<ArtifactFetcher.Result> FetchAsync(string url, string destinationPath, string sha256, string fileName, string? signature, CancellationToken cancellationToken);
}

/// <summary>Everything the lifecycle needs from the outside world, in one place.</summary>
public sealed class LogonPlatform
{
    public required ILogonServiceControl Services { get; init; }

    public required ICredentialProviderRegistry Providers { get; init; }

    public required ILogonAcl Acl { get; init; }

    public required ILogonSignInPolicy SignInPolicy { get; init; }

    public required IBridgeProbe Bridge { get; init; }

    public required ILogonCrashSource Crashes { get; init; }

    public required ILogonPackageFetcher Fetcher { get; init; }

    /// <summary>True when the logon pipe exists (checked without connecting to it).</summary>
    public Func<string, bool> PipeExists { get; init; } = EnginePipe.Exists;

    public Func<DateTimeOffset> Clock { get; init; } = () => DateTimeOffset.UtcNow;

    public Func<TimeSpan, CancellationToken, Task> Delay { get; init; } = (time, token) => Task.Delay(time, token);

    public static LogonPlatform CreateDefault() => new()
    {
        Services = new ScLogonServiceControl(),
        Providers = new RegistryCredentialProviderRegistry(),
        Acl = new Win32LogonAcl(),
        SignInPolicy = new RegistryLogonSignInPolicy(),
        Bridge = new TlsBridgeProbe(),
        Crashes = new EventLogLogonCrashSource(),
        Fetcher = new ArtifactLogonPackageFetcher(),
    };
}

/// <summary>The agent's secured download (<c>ArtifactFetcher</c>): mandatory SHA-256, DMS or policy origin, package signature rules of the signed policy.</summary>
public sealed class ArtifactLogonPackageFetcher : ILogonPackageFetcher
{
    public Task<ArtifactFetcher.Result> FetchAsync(string url, string destinationPath, string sha256, string fileName, string? signature, CancellationToken cancellationToken) =>
        new ArtifactFetcher(AgentSecurityContext.Current).DownloadAsync(url, destinationPath, sha256, fileName, signature, agentUpdate: false, cancellationToken);
}

/// <summary>The real service control: <c>sc.exe</c> (the way the protection engine is handled), never PowerShell.</summary>
public sealed class ScLogonServiceControl : ILogonServiceControl
{
    private static readonly TimeSpan StopTimeout = TimeSpan.FromSeconds(30);

    private readonly Func<string, string, CancellationToken, Task<(int ExitCode, string StdOut, string StdErr)>> _run;
    private readonly TimeSpan _queryTimeout;

    public ScLogonServiceControl() : this(null, null)
    {
    }

    /// <param name="run">Test seam: replaces the sc.exe process call.</param>
    /// <param name="queryTimeout">How long <c>sc query</c> may take (default 10 s) before it is killed and the service counts as "unknown / not running".</param>
    public ScLogonServiceControl(Func<string, string, CancellationToken, Task<(int ExitCode, string StdOut, string StdErr)>>? run, TimeSpan? queryTimeout)
    {
        _run = run ?? ProcessRunner.RunAsync;
        _queryTimeout = queryTimeout ?? TimeSpan.FromSeconds(10);
    }

    public bool Exists() => Query().ExitCode == 0;

    public bool IsRunning()
    {
        (int exit, string output) = Query();
        return exit == 0 && output.Contains("RUNNING", StringComparison.OrdinalIgnoreCase);
    }

    public async Task CreateOrUpdateAsync(string binaryPath, CancellationToken cancellationToken)
    {
        string bin = $"binPath= \"\\\"{binaryPath}\\\"\"";
        string verb = Exists() ? "config" : "create";
        await RunAsync($"{verb} {LogonPaths.ServiceName} {bin} start= auto DisplayName= \"{LogonPaths.ServiceDisplayName}\"", cancellationToken).ConfigureAwait(false);
        // Restart after 5 s, 30 s and 60 s; the failure counter resets after a day.
        await RunAsync($"failure {LogonPaths.ServiceName} reset= 86400 actions= restart/5000/restart/30000/restart/60000", cancellationToken).ConfigureAwait(false);
    }

    public Task StartAsync(CancellationToken cancellationToken) => RunAsync($"start {LogonPaths.ServiceName}", cancellationToken, okCodes: [0, 1056]);

    public async Task StopAsync(CancellationToken cancellationToken)
    {
        if (!Exists())
        {
            return;
        }

        await RunAsync($"stop {LogonPaths.ServiceName}", cancellationToken, okCodes: [0, 1062]).ConfigureAwait(false);
        DateTime deadline = DateTime.UtcNow + StopTimeout;
        while (IsRunning() && DateTime.UtcNow < deadline)
        {
            await Task.Delay(500, cancellationToken).ConfigureAwait(false);
        }

        if (IsRunning())
        {
            throw new LogonStepException("E_SERVICE_STOP", "The logon service did not stop in time.");
        }
    }

    public Task DeleteAsync(CancellationToken cancellationToken) => Exists() ? RunAsync($"delete {LogonPaths.ServiceName}", cancellationToken, okCodes: [0, 1060, 1072]) : Task.CompletedTask;

    /// <summary>
    /// <c>sc query</c> with a hard timeout: a hung sc.exe is killed and reported as exit code -1 (neither present nor running), so the status job
    /// always answers. The kill goes through <c>ProcessRunner.KillOnCancel</c>, which the runner honours for the current flow.
    /// </summary>
    private (int ExitCode, string Output) Query()
    {
        using var cts = new CancellationTokenSource(_queryTimeout);
        CancellationToken previousKill = ProcessRunner.KillOnCancel.Value;
        ProcessRunner.KillOnCancel.Value = cts.Token;
        try
        {
            var result = _run("sc.exe", $"query {LogonPaths.ServiceName}", cts.Token).GetAwaiter().GetResult();
            return (result.ExitCode, result.StdOut);
        }
        catch (Exception ex) when (ex is OperationCanceledException or System.ComponentModel.Win32Exception or InvalidOperationException)
        {
            return (-1, string.Empty);
        }
        finally
        {
            ProcessRunner.KillOnCancel.Value = previousKill;
        }
    }

    private static async Task RunAsync(string arguments, CancellationToken cancellationToken, int[]? okCodes = null)
    {
        var result = await ProcessRunner.RunAsync("sc.exe", arguments, cancellationToken).ConfigureAwait(false);
        if (!(okCodes ?? [0]).Contains(result.ExitCode))
        {
            throw new LogonStepException("E_SERVICE_CONTROL", $"sc.exe {arguments.Split(' ')[0]} failed with exit code {result.ExitCode}.");
        }
    }
}

/// <summary>
/// The real provider registration: <c>HKLM\SOFTWARE\Classes\CLSID\{clsid}\InprocServer32</c> and
/// <c>HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers\{clsid}</c> (64-bit view). No regsvr32 and no DLL code is run.
/// </summary>
public sealed class RegistryCredentialProviderRegistry : ICredentialProviderRegistry
{
    private const string ProviderKey = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Providers";
    private const string DisplayName = "DMS Credential Provider";
    private const string FilterKey = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication\Credential Provider Filters";
    private const string FilterDisplayName = "DMS Credential Provider Filter";

    private static RegistryKey Hklm() => RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);

    public bool IsRegistered(string clsid)
    {
        using RegistryKey hklm = Hklm();
        using RegistryKey? key = hklm.OpenSubKey($@"{ProviderKey}\{clsid}");
        return key is not null;
    }

    public string? RegisteredPath(string clsid)
    {
        using RegistryKey hklm = Hklm();
        using RegistryKey? key = hklm.OpenSubKey($@"SOFTWARE\Classes\CLSID\{clsid}\InprocServer32");
        return key?.GetValue(null) as string;
    }

    public void Register(string clsid, string dllPath)
    {
        using RegistryKey hklm = Hklm();
        using (RegistryKey clsidKey = hklm.CreateSubKey($@"SOFTWARE\Classes\CLSID\{clsid}"))
        {
            clsidKey.SetValue(null, DisplayName);
            using RegistryKey inproc = clsidKey.CreateSubKey("InprocServer32");
            inproc.SetValue(null, dllPath);
            inproc.SetValue("ThreadingModel", "Apartment");
        }

        using RegistryKey provider = hklm.CreateSubKey($@"{ProviderKey}\{clsid}");
        provider.SetValue(null, DisplayName);
    }

    public void Unregister(string clsid)
    {
        using RegistryKey hklm = Hklm();
        // The provider key goes first: that is what stops LogonUI from loading the DLL.
        hklm.DeleteSubKeyTree($@"{ProviderKey}\{clsid}", throwOnMissingSubKey: false);
        hklm.DeleteSubKeyTree($@"SOFTWARE\Classes\CLSID\{clsid}", throwOnMissingSubKey: false);
    }

    public bool IsFilterRegistered(string clsid)
    {
        using RegistryKey hklm = Hklm();
        using RegistryKey? key = hklm.OpenSubKey($@"{FilterKey}\{clsid}");
        return key is not null;
    }

    public void RegisterFilter(string clsid, string dllPath)
    {
        using RegistryKey hklm = Hklm();
        using (RegistryKey clsidKey = hklm.CreateSubKey($@"SOFTWARE\Classes\CLSID\{clsid}"))
        {
            clsidKey.SetValue(null, FilterDisplayName);
            using RegistryKey inproc = clsidKey.CreateSubKey("InprocServer32");
            inproc.SetValue(null, dllPath);
            inproc.SetValue("ThreadingModel", "Apartment");
        }

        using RegistryKey filter = hklm.CreateSubKey($@"{FilterKey}\{clsid}");
        filter.SetValue(null, FilterDisplayName);
    }

    public void UnregisterFilter(string clsid)
    {
        using RegistryKey hklm = Hklm();
        hklm.DeleteSubKeyTree($@"{FilterKey}\{clsid}", throwOnMissingSubKey: false);
        hklm.DeleteSubKeyTree($@"SOFTWARE\Classes\CLSID\{clsid}", throwOnMissingSubKey: false);
    }
}

/// <summary>The real policy value in the 64-bit HKLM view.</summary>
public sealed class RegistryLogonSignInPolicy : ILogonSignInPolicy
{
    private const string PolicyKey = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System";
    private const string ValueName = "DontDisplayLastUserName";

    public int? GetDontDisplayLastUserName()
    {
        using RegistryKey hklm = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);
        using RegistryKey? key = hklm.OpenSubKey(PolicyKey);
        return key?.GetValue(ValueName) is int value ? value : null;
    }

    public void SetDontDisplayLastUserName(int? value)
    {
        using RegistryKey hklm = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);
        if (value is null)
        {
            using RegistryKey? existing = hklm.OpenSubKey(PolicyKey, writable: true);
            existing?.DeleteValue(ValueName, throwOnMissingValue: false);
            return;
        }

        using RegistryKey key = hklm.CreateSubKey(PolicyKey);
        key.SetValue(ValueName, value.Value, RegistryValueKind.DWord);
    }
}

/// <summary>The real ACL: SYSTEM and Administrators with full control, nothing inherited.</summary>
public sealed class Win32LogonAcl : ILogonAcl
{
    public void RestrictDirectory(string path) => DirectoryAcl.RestrictToSystemAndAdministrators(path);

    public void RestrictFile(string path)
    {
        var security = new FileSecurity();
        security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
        foreach (WellKnownSidType sid in new[] { WellKnownSidType.LocalSystemSid, WellKnownSidType.BuiltinAdministratorsSid })
        {
            security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(sid, null), FileSystemRights.FullControl, AccessControlType.Allow));
        }

        new FileInfo(path).SetAccessControl(security);
    }
}

/// <summary>TCP connect plus a TLS handshake, nothing more. The certificate is deliberately not judged here (the logon service pins the CA); this only says whether the bridge answers.</summary>
public sealed class TlsBridgeProbe : IBridgeProbe
{
    public async Task<bool> IsReachableAsync(Uri bridge, TimeSpan timeout, CancellationToken cancellationToken)
    {
        using var cts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        cts.CancelAfter(timeout);
        try
        {
            using var client = new TcpClient();
            await client.ConnectAsync(bridge.Host, bridge.Port, cts.Token).ConfigureAwait(false);
            using var ssl = new SslStream(client.GetStream(), false, (_, _, _, _) => true);
            await ssl.AuthenticateAsClientAsync(new SslClientAuthenticationOptions { TargetHost = bridge.Host }, cts.Token).ConfigureAwait(false);
            return true;
        }
        catch (Exception ex) when (ex is SocketException or IOException or System.Security.Authentication.AuthenticationException or OperationCanceledException or InvalidOperationException)
        {
            return false;
        }
    }
}

/// <summary>Application Error events (id 1000) for LogonUI.exe that name <c>DmsCredentialProvider.dll</c> as the faulting module.</summary>
public sealed class EventLogLogonCrashSource : ILogonCrashSource
{
    public IReadOnlyList<DateTimeOffset> ReadFaults(DateTimeOffset sinceUtc)
    {
        var faults = new List<DateTimeOffset>();
        string since = sinceUtc.UtcDateTime.ToString("yyyy-MM-ddTHH:mm:ss.fffZ", CultureInfo.InvariantCulture);
        string query = $"*[System[Provider[@Name='Application Error'] and (EventID=1000) and TimeCreated[@SystemTime>='{since}']]]";
        try
        {
            using var reader = new EventLogReader(new EventLogQuery("Application", PathType.LogName, query) { ReverseDirection = true });
            for (EventRecord? record = reader.ReadEvent(); record is not null; record = reader.ReadEvent())
            {
                using (record)
                {
                    string text = string.Concat(XElement.Parse(record.ToXml()).Descendants().Where(e => e.Name.LocalName == "Data").Select(e => e.Value + "|"));
                    if (text.Contains("LogonUI.exe", StringComparison.OrdinalIgnoreCase) && text.Contains(LogonPaths.ProviderDllName, StringComparison.OrdinalIgnoreCase))
                    {
                        faults.Add(new DateTimeOffset(record.TimeCreated?.ToUniversalTime() ?? DateTime.UtcNow, TimeSpan.Zero));
                    }

                    if (faults.Count >= 50)
                    {
                        break;
                    }
                }
            }
        }
        catch (EventLogException)
        {
            // Unreadable log: no evidence, so nothing is unregistered.
        }

        return faults;
    }
}

/// <summary>A step of the lifecycle failed with a code that goes into the job result.</summary>
public sealed class LogonStepException(string code, string message) : Exception(message)
{
    public string Code { get; } = code;
}

internal static partial class LogonText
{
    [GeneratedRegex("^[0-9A-Za-z][0-9A-Za-z.+-]{0,39}$")]
    public static partial Regex VersionPattern();

    [GeneratedRegex("^[0-9a-fA-F]{64}$")]
    public static partial Regex Sha256Pattern();
}

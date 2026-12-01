using System.Net;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Freeze.Core.Protocol;

namespace Dms.Agent.Core.Protection.Platform;

/// <summary>Connection state of a Windows session (WTS_CONNECTSTATE_CLASS).</summary>
public enum WtsConnectState
{
    Active = 0,
    Connected = 1,
    ConnectQuery = 2,
    Shadow = 3,
    Disconnected = 4,
    Idle = 5,
    Listen = 6,
    Reset = 7,
    Down = 8,
    Init = 9,
}

/// <summary>One Windows (terminal services) session.</summary>
public sealed record WtsSession(int SessionId, string? UserName, string? Domain, WtsConnectState State)
{
    /// <summary>A person is signed in (the services session and listeners have no user name).</summary>
    public bool HasUser => !string.IsNullOrWhiteSpace(UserName);

    /// <summary>The session can show a message right now.</summary>
    public bool CanDisplay => HasUser && State is WtsConnectState.Active or WtsConnectState.Connected;
}

/// <summary>
/// The terminal services calls the agent needs. The real implementation (<see cref="WtsApi"/>) pops windows up on user screens and
/// logs users off, so nothing in the unit tests uses it; they use fakes.
/// </summary>
public interface IWtsApi
{
    /// <summary>All sessions of this computer. Throws when the API fails (callers then assume somebody is signed in).</summary>
    IReadOnlyList<WtsSession> EnumerateSessions();

    /// <summary>Shows a message box in the session (<c>WTSSendMessage</c>, not waiting for an answer). Returns false when it could not be delivered.</summary>
    bool SendMessage(int sessionId, string title, string message, int timeoutSeconds);

    /// <summary>Logs the session's user off (<c>WTSLogoffSession</c>, not waiting).</summary>
    bool Logoff(int sessionId);

    /// <summary>Disconnects the session, which returns the console to the sign-in screen (the way a service locks a workstation).</summary>
    bool Disconnect(int sessionId);
}

/// <summary>The real <see cref="IWtsApi"/> over <c>wtsapi32.dll</c>.</summary>
public sealed class WtsApi : IWtsApi
{
    private static readonly IntPtr CurrentServer = IntPtr.Zero;
    private const int InfoClassUserName = 5;
    private const int InfoClassDomainName = 7;
    private const int MessageBoxOkInformation = 0x00000040; // MB_OK | MB_ICONINFORMATION

    public IReadOnlyList<WtsSession> EnumerateSessions()
    {
        if (!WTSEnumerateSessionsW(CurrentServer, 0, 1, out IntPtr buffer, out int count))
        {
            throw new System.ComponentModel.Win32Exception(Marshal.GetLastWin32Error(), "WTSEnumerateSessions failed.");
        }

        try
        {
            var sessions = new List<WtsSession>();
            int size = Marshal.SizeOf<WtsSessionInfo>();
            for (int i = 0; i < count; i++)
            {
                WtsSessionInfo info = Marshal.PtrToStructure<WtsSessionInfo>(IntPtr.Add(buffer, i * size));
                sessions.Add(new WtsSession(
                    info.SessionId,
                    QueryString(info.SessionId, InfoClassUserName),
                    QueryString(info.SessionId, InfoClassDomainName),
                    Enum.IsDefined(typeof(WtsConnectState), info.State) ? (WtsConnectState)info.State : WtsConnectState.Down));
            }

            return sessions;
        }
        finally
        {
            WTSFreeMemory(buffer);
        }
    }

    public bool SendMessage(int sessionId, string title, string message, int timeoutSeconds) =>
        WTSSendMessageW(
            CurrentServer, sessionId, title, title.Length * 2, message, message.Length * 2,
            MessageBoxOkInformation, Math.Clamp(timeoutSeconds, 0, 3600), out _, false);

    public bool Logoff(int sessionId) => WTSLogoffSession(CurrentServer, sessionId, false);

    public bool Disconnect(int sessionId) => WTSDisconnectSession(CurrentServer, sessionId, false);

    private static string? QueryString(int sessionId, int infoClass)
    {
        if (!WTSQuerySessionInformationW(CurrentServer, sessionId, infoClass, out IntPtr buffer, out _))
        {
            return null;
        }

        try
        {
            return Marshal.PtrToStringUni(buffer);
        }
        finally
        {
            WTSFreeMemory(buffer);
        }
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct WtsSessionInfo
    {
        public int SessionId;
        public IntPtr WinStationName;
        public int State;
    }

    [DllImport("wtsapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WTSEnumerateSessionsW(IntPtr server, int reserved, int version, out IntPtr sessionInfo, out int count);

    [DllImport("wtsapi32.dll")]
    private static extern void WTSFreeMemory(IntPtr memory);

    [DllImport("wtsapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WTSQuerySessionInformationW(IntPtr server, int sessionId, int infoClass, out IntPtr buffer, out int bytesReturned);

    [DllImport("wtsapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WTSSendMessageW(
        IntPtr server, int sessionId, string title, int titleLength, string message, int messageLength,
        int style, int timeout, out int response, [MarshalAs(UnmanagedType.Bool)] bool wait);

    [DllImport("wtsapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WTSLogoffSession(IntPtr server, int sessionId, [MarshalAs(UnmanagedType.Bool)] bool wait);

    [DllImport("wtsapi32.dll", SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WTSDisconnectSession(IntPtr server, int sessionId, [MarshalAs(UnmanagedType.Bool)] bool wait);
}

/// <summary>Sends one UDP datagram (Wake-on-LAN magic packets). Tests use a fake or the loopback interface.</summary>
public interface IUdpSender
{
    Task SendAsync(byte[] payload, IPEndPoint destination, CancellationToken cancellationToken);
}

/// <summary>The real <see cref="IUdpSender"/>: a broadcast-enabled IPv4 UDP socket, one datagram per call.</summary>
public sealed class UdpSender : IUdpSender
{
    public async Task SendAsync(byte[] payload, IPEndPoint destination, CancellationToken cancellationToken)
    {
        using var client = new UdpClient(AddressFamily.InterNetwork) { EnableBroadcast = true };
        await client.SendAsync(payload.AsMemory(), destination, cancellationToken).ConfigureAwait(false);
    }
}

/// <summary>A downloaded file with the size and SHA-256 measured on disk.</summary>
public sealed record DownloadedArtifact(string Path, string Sha256Hex, long SizeBytes);

/// <summary>Downloads an artifact. The default uses the agent's existing download helper; tests write a prepared file instead.</summary>
public interface IArtifactDownloader
{
    /// <summary>Downloads <paramref name="url"/> and returns where it went. Hash and size are measured, not trusted; the caller verifies them.</summary>
    Task<DownloadedArtifact> DownloadAsync(string url, string fileName, CancellationToken cancellationToken);
}

/// <summary>The agent's secured download (<c>ArtifactFetcher</c>) without a hash check of its own (the caller verifies the measured hash and reports the exact error code).</summary>
public sealed class ArtifactDownloader : IArtifactDownloader
{
    public async Task<DownloadedArtifact> DownloadAsync(string url, string fileName, CancellationToken cancellationToken)
    {
        // The URL rules of the agent apply (DMS server origin or an origin of the signed policy, HTTPS); the hash is measured here and the caller verifies it.
        string programData = Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData";
        string root = Path.Combine(programData, "DMS", "Packages", DateTime.UtcNow.ToString("yyyyMMddHHmmss"));
        string path = Path.Combine(root, string.IsNullOrWhiteSpace(fileName) ? "package.bin" : Path.GetFileName(fileName));
        Dms.Agent.Core.Security.ArtifactFetcher.Result fetched = await new Dms.Agent.Core.Security.ArtifactFetcher(Dms.Agent.Core.Security.AgentSecurityContext.Current)
            .DownloadMeasuredAsync(url, path, cancellationToken).ConfigureAwait(false);
        return new DownloadedArtifact(fetched.Path, fetched.Sha256, new FileInfo(fetched.Path).Length);
    }
}

/// <summary>Tells whether the engine's named pipe exists, without connecting to it (a missing pipe makes a client wait for its connect timeout).</summary>
public static class EnginePipe
{
    private const int ErrorFileNotFound = 2;

    /// <summary>True when a server owns the pipe, even if every instance is busy.</summary>
    public static bool Exists(string pipeName = ProtocolLimits.PipeName)
    {
        try
        {
            if (WaitNamedPipeW(@"\\.\pipe\" + pipeName, 1))
            {
                return true;
            }

            return Marshal.GetLastWin32Error() != ErrorFileNotFound;
        }
        catch (Exception)
        {
            // Cannot tell: let the engine call decide.
            return true;
        }
    }

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WaitNamedPipeW(string name, uint timeoutMilliseconds);
}

/// <summary>Well-known locations of this computer (injectable so that tests stay inside a temp folder).</summary>
public sealed class ProtectionPaths
{
    public ProtectionPaths(string programData, string programFiles, string systemDirectory)
    {
        ProgramData = programData;
        ProgramFiles = programFiles;
        SystemDirectory = systemDirectory;
    }

    public string ProgramData { get; }

    public string ProgramFiles { get; }

    public string SystemDirectory { get; }

    public string DmsDirectory => Path.Combine(ProgramData, "DMS");

    /// <summary>
    /// The agent's state directory. It is the one the engine's <c>dms_agent_state</c> exclusion preset covers (<c>DMS\Agent\state</c>), so
    /// what the maintenance orchestrator writes there survives the restarts of a protected device.
    /// </summary>
    public string AgentStateDirectory => Path.Combine(DmsDirectory, "Agent", "state");

    public string MaintenanceStateDirectory => Path.Combine(AgentStateDirectory, "maintenance");

    /// <summary>Where the engine installer puts the program files.</summary>
    public string EngineInstallDirectory => Path.Combine(ProgramFiles, "DMS Freeze");

    /// <summary>The engine's own data directory. The agent never deletes it.</summary>
    public string EngineDataDirectory => Path.Combine(DmsDirectory, "Freeze");

    /// <summary>The engine's console (<c>dmsfreeze.exe</c>), which the native-protection jobs run as SYSTEM.</summary>
    public string EngineConsoleExe => Path.Combine(EngineInstallDirectory, "dmsfreeze.exe");

    /// <summary>The durable record of a running <c>protection_native_install</c> (survives an agent restart; the engine's agent-state exclusion keeps it).</summary>
    public string NativeInstallStateDirectory => Path.Combine(AgentStateDirectory, "native-install");

    /// <summary>Where an image path baseline (WIM) is downloaded to: Program Files, like the engine staging, so that a standard user cannot swap the file after its hash was checked.</summary>
    public string NativeStagingRoot => Path.Combine(ProgramFiles, "DMS Agent", "native-staging");

    /// <summary>
    /// Where an engine package is unpacked before its installer runs as SYSTEM. It is under Program Files, where a standard user cannot create
    /// folders: a place under <c>C:\ProgramData</c> could be created in advance by a user (or made a junction to somewhere else) and would let
    /// them swap the installer after its hash was checked, or aim the clean-up of old staging folders at something else.
    /// </summary>
    public string EngineStagingRoot => Path.Combine(ProgramFiles, "DMS Agent", "engine-staging");

    public string ShutdownExe => Path.Combine(SystemDirectory, "shutdown.exe");

    public string PowerShellExe => Path.Combine(SystemDirectory, "WindowsPowerShell", "v1.0", "powershell.exe");

    public static ProtectionPaths FromEnvironment() => new(
        Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData",
        Environment.GetEnvironmentVariable("ProgramFiles") ?? @"C:\Program Files",
        Environment.SystemDirectory);
}

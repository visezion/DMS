using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;

namespace Dms.Agent.Core.Classroom;

/// <summary>The Windows hosts file behind an interface (tests use an in-memory one).</summary>
public interface IHostsFile
{
    string ReadAll();

    void WriteAll(string content);
}

public sealed class WindowsHostsFile : IHostsFile
{
    private static string Path => System.IO.Path.Combine(Environment.SystemDirectory, "drivers", "etc", "hosts");

    public string ReadAll() => File.Exists(Path) ? File.ReadAllText(Path) : string.Empty;

    public void WriteAll(string content) => File.WriteAllText(Path, content, new UTF8Encoding(false));
}

/// <summary>A running program in a user session.</summary>
public sealed record UserProcess(int Pid, string Name, int SessionId, string? Path, bool HasWindow);

/// <summary>Lists and closes programs. The real implementation uses <see cref="Process"/> (no PowerShell: App Control puts it in Constrained Language mode).</summary>
public interface IProcessCatalog
{
    IReadOnlyList<UserProcess> List();

    bool Kill(int pid);
}

public sealed class SystemProcessCatalog : IProcessCatalog
{
    public IReadOnlyList<UserProcess> List()
    {
        var list = new List<UserProcess>();
        foreach (Process p in Process.GetProcesses())
        {
            try
            {
                if (p.SessionId == 0)
                {
                    continue;
                }

                string? path = null;
                try { path = p.MainModule?.FileName; } catch (Exception) { /* protected process */ }
                list.Add(new UserProcess(p.Id, p.ProcessName, p.SessionId, path, p.MainWindowHandle != IntPtr.Zero));
            }
            catch (Exception)
            {
                // exited meanwhile
            }
            finally
            {
                p.Dispose();
            }
        }

        return list;
    }

    public bool Kill(int pid)
    {
        try
        {
            using Process p = Process.GetProcessById(pid);
            p.Kill(entireProcessTree: true);
            return true;
        }
        catch (Exception)
        {
            return false;
        }
    }
}

/// <summary>Starts, finds and stops the lock-screen helper in a user's session.</summary>
public interface ILockHelperLauncher
{
    /// <summary>The full path the helper is expected at (under the agent's install directory, which only administrators can write).</summary>
    string HelperPath { get; }

    /// <summary>The helper exists and (when a <c>.sha256</c> file sits next to it) matches its recorded hash.</summary>
    bool IsHelperTrusted(out string reason);

    bool IsRunning(int sessionId);

    bool Launch(int sessionId, string lockFilePath);

    void Stop(int sessionId);
}

/// <summary>
/// The real launcher: <c>WTSQueryUserToken</c> + <c>CreateProcessAsUser</c> on <c>winsta0\default</c> of the session, so the helper runs as the signed-in user in
/// their session. Only the file under the install directory is ever started, never a path from a job.
/// </summary>
public sealed class SessionHelperLauncher : ILockHelperLauncher
{
    public const string HelperProcessName = "Dms.Agent.SessionHelper";

    public string HelperPath { get; } = Path.Combine(AppContext.BaseDirectory, "SessionHelper", HelperProcessName + ".exe");

    public bool IsHelperTrusted(out string reason)
    {
        if (!File.Exists(HelperPath))
        {
            reason = "The session helper is not installed next to the agent.";
            return false;
        }

        string hashFile = HelperPath + ".sha256";
        if (File.Exists(hashFile))
        {
            string expected = File.ReadAllText(hashFile).Trim().Split(' ', '\t')[0];
            string actual = Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(HelperPath)));
            if (!string.Equals(expected, actual, StringComparison.OrdinalIgnoreCase))
            {
                reason = "The session helper does not match its recorded SHA-256 hash and was not started.";
                return false;
            }
        }

        reason = string.Empty;
        return true;
    }

    public bool IsRunning(int sessionId) => FindHelpers(sessionId).Count > 0;

    public void Stop(int sessionId)
    {
        foreach (Process p in FindHelpers(sessionId))
        {
            try { p.Kill(); } catch (Exception) { /* already gone */ }
            p.Dispose();
        }
    }

    private List<Process> FindHelpers(int sessionId)
    {
        var found = new List<Process>();
        foreach (Process p in Process.GetProcessesByName(HelperProcessName))
        {
            try
            {
                if (p.SessionId == sessionId && string.Equals(p.MainModule?.FileName, HelperPath, StringComparison.OrdinalIgnoreCase))
                {
                    found.Add(p);
                    continue;
                }
            }
            catch (Exception)
            {
                // not ours or not readable: ignore
            }

            p.Dispose();
        }

        return found;
    }

    public bool Launch(int sessionId, string lockFilePath)
    {
        if (!WTSQueryUserToken((uint)sessionId, out IntPtr userToken))
        {
            return false;
        }

        IntPtr primary = IntPtr.Zero, env = IntPtr.Zero;
        try
        {
            const uint MaximumAllowed = 0x02000000;
            if (!DuplicateTokenEx(userToken, MaximumAllowed, IntPtr.Zero, 2 /* SecurityImpersonation */, 1 /* TokenPrimary */, out primary))
            {
                return false;
            }

            CreateEnvironmentBlock(out env, primary, false);
            var si = new STARTUPINFO { cb = Marshal.SizeOf<STARTUPINFO>(), lpDesktop = @"winsta0\default" };
            string cmd = $"\"{HelperPath}\" --lock-file \"{lockFilePath}\"";
            const uint CreateUnicodeEnvironment = 0x00000400, CreateNoWindow = 0x08000000;
            bool ok = CreateProcessAsUserW(primary, null, cmd, IntPtr.Zero, IntPtr.Zero, false, CreateUnicodeEnvironment | CreateNoWindow, env,
                Path.GetDirectoryName(HelperPath), ref si, out PROCESS_INFORMATION pi);
            if (ok)
            {
                CloseHandle(pi.hProcess);
                CloseHandle(pi.hThread);
            }

            return ok;
        }
        finally
        {
            if (env != IntPtr.Zero) { DestroyEnvironmentBlock(env); }
            if (primary != IntPtr.Zero) { CloseHandle(primary); }
            CloseHandle(userToken);
        }
    }

    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    private struct STARTUPINFO
    {
        public int cb;
        public string? lpReserved;
        public string? lpDesktop;
        public string? lpTitle;
        public int dwX, dwY, dwXSize, dwYSize, dwXCountChars, dwYCountChars, dwFillAttribute, dwFlags;
        public short wShowWindow, cbReserved2;
        public IntPtr lpReserved2, hStdInput, hStdOutput, hStdError;
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct PROCESS_INFORMATION
    {
        public IntPtr hProcess, hThread;
        public int dwProcessId, dwThreadId;
    }

    [DllImport("wtsapi32.dll", SetLastError = true)]
    private static extern bool WTSQueryUserToken(uint sessionId, out IntPtr token);

    [DllImport("advapi32.dll", SetLastError = true)]
    private static extern bool DuplicateTokenEx(IntPtr existing, uint access, IntPtr attributes, int impersonationLevel, int tokenType, out IntPtr newToken);

    [DllImport("userenv.dll", SetLastError = true)]
    private static extern bool CreateEnvironmentBlock(out IntPtr environment, IntPtr token, bool inherit);

    [DllImport("userenv.dll", SetLastError = true)]
    private static extern bool DestroyEnvironmentBlock(IntPtr environment);

    [DllImport("advapi32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool CreateProcessAsUserW(IntPtr token, string? application, string commandLine, IntPtr processAttributes, IntPtr threadAttributes,
        bool inheritHandles, uint flags, IntPtr environment, string? currentDirectory, ref STARTUPINFO startup, out PROCESS_INFORMATION info);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool CloseHandle(IntPtr handle);
}

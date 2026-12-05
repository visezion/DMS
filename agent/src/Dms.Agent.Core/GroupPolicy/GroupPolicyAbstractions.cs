using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Text;

namespace Dms.Agent.Core.GroupPolicy;

/// <summary>What a finished (or killed) child process left behind. Output is capped at <see cref="SystemGpoProcess.MaxCapturedBytes"/> per stream.</summary>
public sealed record GpoProcessResult(int ExitCode, string StdOut, string StdErr, bool TimedOut, long DurationMs);

/// <summary>Runs <c>gpresult.exe</c> / <c>gpupdate.exe</c>. The real implementation changes the machine (gpupdate), so unit tests use a fake.</summary>
public interface IGpoProcess
{
    Task<GpoProcessResult> RunAsync(string exe, IReadOnlyList<string> args, TimeSpan timeout, CancellationToken ct);
}

/// <summary>Whether this computer is a member of an Active Directory domain.</summary>
public interface IDomainInfo
{
    bool IsDomainJoined();

    string ComputerName { get; }
}

/// <summary>The real <see cref="IDomainInfo"/> over <c>NetGetJoinInformation</c>; any error means "not domain joined".</summary>
public sealed class SystemDomainInfo : IDomainInfo
{
    private const int NetSetupDomainName = 3;

    public string ComputerName => Environment.MachineName;

    public bool IsDomainJoined()
    {
        IntPtr buffer = IntPtr.Zero;
        try
        {
            int status = NetGetJoinInformation(null, out buffer, out int joinStatus);
            return status == 0 && joinStatus == NetSetupDomainName;
        }
        catch
        {
            return false;
        }
        finally
        {
            if (buffer != IntPtr.Zero)
            {
                try
                {
                    _ = NetApiBufferFree(buffer);
                }
                catch
                {
                    // Nothing to do about a failed free.
                }
            }
        }
    }

    [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
    private static extern int NetGetJoinInformation(string? server, out IntPtr nameBuffer, out int bufferType);

    [DllImport("netapi32.dll")]
    private static extern int NetApiBufferFree(IntPtr buffer);
}

/// <summary>
/// The real <see cref="IGpoProcess"/>. Arguments go through <see cref="ProcessStartInfo.ArgumentList"/> (never one command line string), stdin is
/// closed at once (so <c>gpupdate</c>'s "OK to restart? (Y/N)" reads end of input, which is "No"), and the whole process tree is killed on
/// timeout or cancellation.
/// </summary>
public sealed class SystemGpoProcess : IGpoProcess
{
    public const int MaxCapturedBytes = 64 * 1024;

    public async Task<GpoProcessResult> RunAsync(string exe, IReadOnlyList<string> args, TimeSpan timeout, CancellationToken ct)
    {
        var psi = new ProcessStartInfo(exe)
        {
            UseShellExecute = false,
            CreateNoWindow = true,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            RedirectStandardInput = true,
        };
        foreach (string arg in args)
        {
            psi.ArgumentList.Add(arg);
        }

        var stopwatch = Stopwatch.StartNew();
        using var process = new Process { StartInfo = psi };
        process.Start();
        try
        {
            process.StandardInput.Close();
        }
        catch (IOException)
        {
            // The child already exited.
        }

        Task<string> stdout = ReadCappedAsync(process.StandardOutput);
        Task<string> stderr = ReadCappedAsync(process.StandardError);
        using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(ct);
        timeoutCts.CancelAfter(timeout);
        bool timedOut = false;
        try
        {
            await process.WaitForExitAsync(timeoutCts.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            KillTree(process);
            if (ct.IsCancellationRequested)
            {
                throw;
            }

            timedOut = true;
        }

        // The pipes close when the process (tree) is gone; bound the wait in case a grandchild keeps them open.
        await Task.WhenAny(Task.WhenAll(stdout, stderr), Task.Delay(TimeSpan.FromSeconds(5), CancellationToken.None)).ConfigureAwait(false);
        string outText = stdout.IsCompletedSuccessfully ? stdout.Result : string.Empty;
        string errText = stderr.IsCompletedSuccessfully ? stderr.Result : string.Empty;
        int exitCode = -1;
        try
        {
            exitCode = process.HasExited ? process.ExitCode : -1;
        }
        catch (InvalidOperationException)
        {
        }

        stopwatch.Stop();
        return new GpoProcessResult(exitCode, outText, errText, timedOut, stopwatch.ElapsedMilliseconds);
    }

    private static void KillTree(Process process)
    {
        try
        {
            process.Kill(entireProcessTree: true);
        }
        catch (Exception ex) when (ex is InvalidOperationException or System.ComponentModel.Win32Exception or NotSupportedException)
        {
            // Already gone.
        }
    }

    /// <summary>Reads to the end but keeps at most <see cref="MaxCapturedBytes"/> characters (the rest is drained so the child never blocks on a full pipe).</summary>
    private static async Task<string> ReadCappedAsync(StreamReader reader)
    {
        var sb = new StringBuilder();
        var buffer = new char[4096];
        try
        {
            int read;
            while ((read = await reader.ReadAsync(buffer.AsMemory()).ConfigureAwait(false)) > 0)
            {
                int room = MaxCapturedBytes - sb.Length;
                if (room > 0)
                {
                    sb.Append(buffer, 0, Math.Min(room, read));
                }
            }
        }
        catch (Exception ex) when (ex is IOException or ObjectDisposedException or InvalidOperationException)
        {
        }

        return sb.ToString();
    }
}

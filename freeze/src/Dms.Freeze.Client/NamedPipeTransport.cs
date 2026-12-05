using System.Diagnostics;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Text.RegularExpressions;

namespace Dms.Freeze.Client;

/// <summary>How the client reaches the engine. The only production implementation is the named pipe; tests substitute streams.</summary>
internal interface IFreezeTransport
{
    /// <summary>Opens one connection. Throws <see cref="FreezeEngineUnavailableException"/> or <see cref="FreezeNotElevatedException"/>.</summary>
    Task<Stream> ConnectAsync(TimeSpan timeout, CancellationToken cancellationToken);
}

/// <summary>
/// Connects to <c>\\.\pipe\{name}</c> on this computer. The impersonation level is <c>Identification</c>, so a rogue process that
/// created the pipe first can see who is calling but can never act as the caller (the classic pipe server impersonation attack).
/// <para>
/// Waiting for a busy or not yet existing pipe is done with <c>Task.Delay</c> between instant connection attempts. The framework's own
/// <c>ConnectAsync(timeout)</c> would instead park a thread pool thread in a spin loop for the whole wait, which starves the pool
/// when several calls wait at once.
/// </para>
/// </summary>
internal sealed partial class NamedPipeTransport : IFreezeTransport
{
    private const int ErrorFileNotFound = 2;
    private const int FirstRetryMilliseconds = 10;
    private const int MaxRetryMilliseconds = 100;

    private readonly string _pipeName;

    public NamedPipeTransport(string pipeName)
    {
        if (!ValidPipeName().IsMatch(pipeName))
        {
            throw new ArgumentException("A pipe name is 1 to 64 letters, digits, '-' or '_'.", nameof(pipeName));
        }

        _pipeName = pipeName;
    }

    [GeneratedRegex("^[A-Za-z0-9_-]{1,64}$")]
    private static partial Regex ValidPipeName();

    public async Task<Stream> ConnectAsync(TimeSpan timeout, CancellationToken cancellationToken)
    {
        var waited = Stopwatch.StartNew();
        int retry = FirstRetryMilliseconds;
        while (true)
        {
            cancellationToken.ThrowIfCancellationRequested();
            var client = new NamedPipeClientStream(".", _pipeName, PipeDirection.InOut, PipeOptions.Asynchronous, TokenImpersonationLevel.Identification);
            try
            {
                // One millisecond: an attempt never waits; the waiting happens below, without holding a thread.
                client.Connect(1);
                return client;
            }
            catch (TimeoutException)
            {
                client.Dispose();
                if (waited.Elapsed >= timeout)
                {
                    bool exists = PipeExists(_pipeName);
                    throw new FreezeEngineUnavailableException(
                        exists
                            ? $"The DMS Freeze engine is busy and did not accept the connection within {(int)Math.Ceiling(timeout.TotalSeconds)} seconds."
                            : $"The DMS Freeze engine is not running (the pipe '\\\\.\\pipe\\{_pipeName}' does not exist). Start the 'DmsFreeze' service.",
                        serviceNotRunning: !exists);
                }
            }
            catch (UnauthorizedAccessException ex)
            {
                client.Dispose();
                throw new FreezeNotElevatedException(
                    "Access to the DMS Freeze engine was denied. Run from an elevated prompt (Run as administrator) or as SYSTEM.", ex);
            }
            catch (IOException ex)
            {
                client.Dispose();
                throw new FreezeEngineUnavailableException($"The connection to the DMS Freeze engine failed: {ex.Message}", inner: ex);
            }
            catch
            {
                client.Dispose();
                throw;
            }

            TimeSpan remaining = timeout - waited.Elapsed;
            int delay = (int)Math.Max(1, Math.Min(retry, remaining.TotalMilliseconds));
            await Task.Delay(delay, cancellationToken).ConfigureAwait(false);
            retry = Math.Min(MaxRetryMilliseconds, retry + (retry / 2) + 1);
        }
    }

    /// <summary>True when a pipe of this name exists (a server owns it), even if every instance is busy. Does not connect to it.</summary>
    internal static bool PipeExists(string pipeName)
    {
        if (WaitNamedPipeW(@"\\.\pipe\" + pipeName, 1))
        {
            return true;
        }

        return Marshal.GetLastWin32Error() != ErrorFileNotFound;
    }

    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool WaitNamedPipeW(string name, uint timeoutMilliseconds);
}

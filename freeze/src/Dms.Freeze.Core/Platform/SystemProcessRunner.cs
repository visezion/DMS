using System.ComponentModel;
using System.Diagnostics;
using System.Text;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Platform;

/// <summary>
/// The real <see cref="IProcessRunner"/>. Arguments go through <see cref="ProcessStartInfo.ArgumentList"/> so they
/// are never re-parsed by a shell, output is capped, and a timeout kills the whole process tree.
/// </summary>
public sealed class SystemProcessRunner : IProcessRunner
{
    private const int MaxCapturedChars = 4 * 1024 * 1024;

    public async Task<ProcessResult> RunAsync(ProcessRequest request, CancellationToken cancellationToken)
    {
        var startInfo = new ProcessStartInfo
        {
            FileName = request.FileName,
            UseShellExecute = false,
            CreateNoWindow = true,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            RedirectStandardInput = request.StandardInput is not null,
            StandardOutputEncoding = Encoding.UTF8,
            StandardErrorEncoding = Encoding.UTF8,
        };

        foreach (string argument in request.Arguments)
        {
            startInfo.ArgumentList.Add(argument);
        }

        if (request.Environment is not null)
        {
            foreach (var pair in request.Environment)
            {
                startInfo.Environment[pair.Key] = pair.Value;
            }
        }

        using var process = new Process { StartInfo = startInfo };
        try
        {
            if (!process.Start())
            {
                return new ProcessResult(-1, string.Empty, string.Empty, StartError: "process did not start");
            }
        }
        catch (Win32Exception ex)
        {
            return new ProcessResult(-1, string.Empty, string.Empty, StartError: ex.Message);
        }
        catch (InvalidOperationException ex)
        {
            return new ProcessResult(-1, string.Empty, string.Empty, StartError: ex.Message);
        }

        var stdout = new StringBuilder();
        var stderr = new StringBuilder();
        Task outTask = PumpAsync(process.StandardOutput, stdout, request.OnOutput);
        Task errTask = PumpAsync(process.StandardError, stderr, request.OnOutput);

        if (request.StandardInput is not null)
        {
            try
            {
                await process.StandardInput.WriteAsync(request.StandardInput.AsMemory(), cancellationToken).ConfigureAwait(false);
                process.StandardInput.Close();
            }
            catch (IOException)
            {
                // The process exited before reading its input; the exit code tells the story.
            }
        }

        using var timeout = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
        timeout.CancelAfter(request.Timeout);
        try
        {
            await process.WaitForExitAsync(timeout.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            TryKill(process);
            await Task.WhenAny(Task.WhenAll(outTask, errTask), Task.Delay(TimeSpan.FromSeconds(2), CancellationToken.None)).ConfigureAwait(false);
            if (cancellationToken.IsCancellationRequested)
            {
                throw;
            }

            return new ProcessResult(-1, stdout.ToString(), stderr.ToString(), TimedOut: true);
        }

        await Task.WhenAll(outTask, errTask).ConfigureAwait(false);
        return new ProcessResult(process.ExitCode, stdout.ToString(), stderr.ToString());
    }

    private static async Task PumpAsync(StreamReader reader, StringBuilder sink, Action<string>? onLine = null)
    {
        var buffer = new char[4096];
        var line = new StringBuilder();
        int read;
        while ((read = await reader.ReadAsync(buffer.AsMemory()).ConfigureAwait(false)) > 0)
        {
            if (sink.Length < MaxCapturedChars)
            {
                sink.Append(buffer, 0, Math.Min(read, MaxCapturedChars - sink.Length));
            }

            if (onLine is null)
            {
                continue;
            }

            for (int i = 0; i < read; i++)
            {
                if (buffer[i] == (char)13 || buffer[i] == (char)10)
                {
                    if (line.Length > 0)
                    {
                        Notify(onLine, line.ToString());
                        line.Clear();
                    }
                }
                else if (line.Length < 2000)
                {
                    line.Append(buffer[i]);
                }
            }
        }

        if (onLine is not null && line.Length > 0)
        {
            Notify(onLine, line.ToString());
        }
    }

    private static void Notify(Action<string> onLine, string text)
    {
        try
        {
            onLine(text);
        }
        catch (Exception)
        {
            // A progress callback must never break the process pump.
        }
    }

    private static void TryKill(Process process)
    {
        try
        {
            if (!process.HasExited)
            {
                process.Kill(entireProcessTree: true);
            }
        }
        catch (Exception ex) when (ex is InvalidOperationException or Win32Exception or NotSupportedException)
        {
            // Already gone or not killable; the caller reports the timeout either way.
        }
    }
}

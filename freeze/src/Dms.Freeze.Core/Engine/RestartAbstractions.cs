using System.Text;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Engine;

/// <summary>Outcome of asking the OS to schedule a restart.</summary>
public sealed record RestartExecution(bool Scheduled, bool AlreadyScheduled, string? Error);

/// <summary>Schedules and cancels an OS restart. The real one runs <c>shutdown.exe</c> through the process abstraction.</summary>
public interface IRestartExecutor
{
    Task<RestartExecution> ScheduleAsync(int delaySeconds, string message, CancellationToken cancellationToken);

    /// <summary>Aborts a pending shutdown. Returns false when none was pending.</summary>
    Task<bool> CancelAsync(CancellationToken cancellationToken);
}

/// <summary>Connection state of a Windows session.</summary>
public enum SessionConnectState
{
    Active,
    Connected,
    Disconnected,
    Other,
}

/// <summary>A signed-in (or signing in) interactive session.</summary>
public sealed record UserSession(int SessionId, string? UserName, string? Domain, SessionConnectState State, bool IsInteractive);

/// <summary>Enumerates interactive sessions. The real one uses the WTS APIs; tests use a fake.</summary>
public interface ISessionEnumerator
{
    IReadOnlyList<UserSession> GetSessions();
}

/// <summary>
/// <c>shutdown.exe /r /t N /c "message"</c> behind <see cref="IProcessRunner"/>. Arguments are passed as a list (the message cannot
/// inject switches), the message is sanitised and capped at 512 characters (the shutdown.exe limit), and "already scheduled"
/// (exit code 1190) is reported as such instead of an error.
/// </summary>
public sealed class ShutdownRestartExecutor : IRestartExecutor
{
    public const int MaxMessageLength = 512;
    private const int AlreadyScheduledExitCode = 1190;
    private const int NoShutdownInProgressExitCode = 1116;

    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public ShutdownRestartExecutor(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    private string ShutdownPath => Path.Combine(_platform.SystemDirectory, "shutdown.exe");

    public async Task<RestartExecution> ScheduleAsync(int delaySeconds, string message, CancellationToken cancellationToken)
    {
        int delay = Math.Clamp(delaySeconds, 0, 3600);
        string safeMessage = Sanitize(message);

        ProcessResult result = await _runner.RunAsync(
            new ProcessRequest(ShutdownPath, ["/r", "/t", delay.ToString(System.Globalization.CultureInfo.InvariantCulture), "/c", safeMessage],
                TimeSpan.FromSeconds(30)),
            cancellationToken).ConfigureAwait(false);

        if (!result.Started)
        {
            return new RestartExecution(false, false, $"shutdown.exe could not be started: {result.StartError}");
        }

        if (result.TimedOut)
        {
            return new RestartExecution(false, false, "shutdown.exe timed out");
        }

        if (result.ExitCode == 0)
        {
            return new RestartExecution(true, false, null);
        }

        if (result.ExitCode == AlreadyScheduledExitCode)
        {
            return new RestartExecution(true, true, null);
        }

        string detail = (result.StandardError + " " + result.StandardOutput).Trim();
        return new RestartExecution(false, false, $"shutdown.exe failed with exit code {result.ExitCode}: {detail}");
    }

    public async Task<bool> CancelAsync(CancellationToken cancellationToken)
    {
        ProcessResult result = await _runner.RunAsync(
            new ProcessRequest(ShutdownPath, ["/a"], TimeSpan.FromSeconds(30)), cancellationToken).ConfigureAwait(false);
        return result.Started && !result.TimedOut && result.ExitCode == 0 && result.ExitCode != NoShutdownInProgressExitCode;
    }

    /// <summary>Removes control characters and caps the length.</summary>
    internal static string Sanitize(string? message)
    {
        string text = string.IsNullOrWhiteSpace(message) ? "DMS Freeze: this computer will restart." : message;
        var builder = new StringBuilder(text.Length);
        foreach (char c in text)
        {
            builder.Append(char.IsControl(c) ? ' ' : c);
        }

        string cleaned = builder.ToString().Trim();
        return cleaned.Length <= MaxMessageLength ? cleaned : cleaned[..MaxMessageLength];
    }
}

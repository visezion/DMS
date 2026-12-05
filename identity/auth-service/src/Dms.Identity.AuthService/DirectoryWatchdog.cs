using Dms.Identity.AuthService.Directory;

namespace Dms.Identity.AuthService;

/// <summary>
/// Restarts the process when a directory call has been stuck inside the LDAP library for too long. Such a call cannot be
/// cancelled, and while it is stuck the library can block every new connection too: sign-ins and health probes then fail
/// until someone restarts the service. Exiting with code 75 (EX_TEMPFAIL) lets the supervisor do that instead: systemd
/// (<c>Restart=always</c>), Supervisor (<c>autorestart=unexpected</c>) and the Windows service recovery actions all restart it.
/// </summary>
public sealed class DirectoryWatchdog(StuckCallTracker stuck, ILogger<DirectoryWatchdog> log) : BackgroundService
{
    public const int ExitCode = 75;

    /// <summary>Well past any configured timeout (at most 60 s connect + 120 s operation would still be inside it).</summary>
    public static readonly TimeSpan MaxStuck = TimeSpan.FromMinutes(5);

    private static readonly TimeSpan Interval = TimeSpan.FromSeconds(15);

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        int reported = 0;
        while (!stoppingToken.IsCancellationRequested)
        {
            try
            {
                await Task.Delay(Interval, stoppingToken);
            }
            catch (OperationCanceledException)
            {
                return;
            }

            int count = stuck.Count;
            if (count > reported)
            {
                log.LogWarning("{Count} directory call(s) are stuck in the LDAP library (oldest {Seconds:F0} s); new calls are refused at {Limit}.",
                    count, stuck.OldestAge.TotalSeconds, stuck.Limit);
            }

            reported = count;
            if (stuck.IsWedged(MaxStuck))
            {
                log.LogCritical("A directory call has been stuck for more than {Minutes:F0} minutes; exiting with code {Code} so the service is restarted.",
                    MaxStuck.TotalMinutes, ExitCode);
                // From its own thread: Environment.Exit waits for the host to stop, and the host waits for this method to return.
                new Thread(() => Environment.Exit(ExitCode)) { IsBackground = true, Name = "watchdog-exit" }.Start();
                return;
            }
        }
    }
}

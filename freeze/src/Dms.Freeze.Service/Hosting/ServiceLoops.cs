using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Microsoft.Extensions.Logging;

namespace Dms.Freeze.Service.Hosting;

/// <summary>How often the background jobs run. The defaults are the production values.</summary>
internal sealed class ServiceTimings
{
    /// <summary>How often the loop looks for jobs that are due.</summary>
    public TimeSpan Tick { get; init; } = TimeSpan.FromSeconds(5);

    /// <summary>Maintenance deadline enforcement (the engine, not the server, ends a maintenance window).</summary>
    public TimeSpan DeadlineInterval { get; init; } = TimeSpan.FromSeconds(30);

    /// <summary>Overlay consumption monitoring (warning/critical events, safe restart when exhausted).</summary>
    public TimeSpan OverlayInterval { get; init; } = TimeSpan.FromSeconds(60);

    /// <summary>Drift detection: provider state against the requested mode, durability of the engine's own directories.</summary>
    public TimeSpan VerifyInterval { get; init; } = TimeSpan.FromMinutes(5);

    /// <summary>Restarts waiting for the last user to sign out.</summary>
    public TimeSpan PendingRestartInterval { get; init; } = TimeSpan.FromSeconds(15);
}

/// <summary>
/// The engine's background jobs: maintenance deadline, overlay monitor, state verification and pending restarts. A job that throws is
/// logged (at most every ten minutes per job) and tried again at its next interval; nothing here can stop the service. Timing uses the
/// engine's <see cref="IClock"/>, and a clock that jumps backwards makes jobs due again instead of waiting for the old time.
/// </summary>
internal sealed class ServiceLoops
{
    private static readonly TimeSpan LogThrottle = TimeSpan.FromMinutes(10);

    private readonly IClock _clock;
    private readonly ServiceTimings _timings;
    private readonly ILogger _logger;
    private readonly List<Job> _jobs;

    public ServiceLoops(FreezeEngine engine, IClock clock, ServiceTimings timings, ILogger logger)
    {
        _clock = clock;
        _timings = timings;
        _logger = logger;
        DateTimeOffset now = clock.UtcNow;
        _jobs =
        [
            new Job("maintenance_deadline", timings.DeadlineInterval, async ct => await engine.EnforceMaintenanceDeadlineAsync(ct).ConfigureAwait(false), now),
            new Job("overlay_monitor", timings.OverlayInterval, async ct => await engine.MonitorOverlayAsync(ct).ConfigureAwait(false), now),
            new Job("state_verification", timings.VerifyInterval, async ct => await engine.VerifyStateAsync(ct).ConfigureAwait(false), now),
            new Job("pending_restart", timings.PendingRestartInterval, ct => engine.ProcessPendingRestartAsync(ct), now),
        ];
    }

    /// <summary>Names of the jobs, in the order they are checked.</summary>
    public IReadOnlyList<string> JobNames => _jobs.Select(j => j.Name).ToList();

    /// <summary>How many times each job has run (for tests and diagnostics).</summary>
    public IReadOnlyDictionary<string, int> RunCounts => _jobs.ToDictionary(j => j.Name, j => j.Runs);

    /// <summary>Runs every job that is due. Exceptions are contained; only cancellation propagates.</summary>
    public async Task TickAsync(CancellationToken cancellationToken)
    {
        foreach (Job job in _jobs)
        {
            DateTimeOffset now = _clock.UtcNow;
            bool due = now >= job.NextDue || job.NextDue - now > job.Interval * 2;
            if (!due)
            {
                continue;
            }

            // Scheduled before the run so a slow job does not fire again the moment it finishes.
            job.NextDue = now + job.Interval;
            try
            {
                await job.Run(cancellationToken).ConfigureAwait(false);
                job.Runs++;
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch (Exception ex)
            {
                job.Failures++;
                if (job.LastLogged is null || now - job.LastLogged >= LogThrottle)
                {
                    job.LastLogged = now;
                    _logger.LogError(ex, "Background job {Job} failed ({Failures} failures so far); it will be tried again in {Seconds} seconds.",
                        job.Name, job.Failures, (int)job.Interval.TotalSeconds);
                }
            }
        }
    }

    /// <summary>Runs <see cref="TickAsync"/> every tick until cancelled.</summary>
    public async Task RunAsync(CancellationToken cancellationToken)
    {
        using var timer = new PeriodicTimer(_timings.Tick);
        try
        {
            while (await timer.WaitForNextTickAsync(cancellationToken).ConfigureAwait(false))
            {
                await TickAsync(cancellationToken).ConfigureAwait(false);
            }
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            // Stopping.
        }
    }

    private sealed class Job
    {
        public Job(string name, TimeSpan interval, Func<CancellationToken, Task> run, DateTimeOffset now)
        {
            Name = name;
            Interval = interval;
            Run = run;
            NextDue = now + interval;
        }

        public string Name { get; }

        public TimeSpan Interval { get; }

        public Func<CancellationToken, Task> Run { get; }

        public DateTimeOffset NextDue { get; set; }

        public DateTimeOffset? LastLogged { get; set; }

        public int Runs { get; set; }

        public int Failures { get; set; }
    }
}

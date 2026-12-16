using System.ServiceProcess;
using Dms.Agent.Core.Protection.Platform;
using Dms.Freeze.Core.Models;

namespace Dms.Agent.Core.Protection;

/// <summary>What the agent can see of the engine's Windows service.</summary>
/// <param name="Exists">The service <c>DmsFreeze</c> is registered.</param>
/// <param name="Status">One of <c>stopped</c>, <c>start_pending</c>, <c>running</c>, <c>other</c>.</param>
/// <param name="StartType">One of <c>automatic</c>, <c>manual</c>, <c>disabled</c>, <c>other</c>.</param>
public sealed record EngineServiceInfo(bool Exists, string Status, string StartType);

/// <summary>Reads and starts the engine's service. Only ever starts it: there is no stop, no restart and no change of its configuration.</summary>
public interface IEngineServiceControl
{
    EngineServiceInfo Query();

    /// <summary>Starts the service and waits up to <paramref name="timeout"/> for it to report running. Returns <c>null</c> on success, the reason otherwise.</summary>
    string? Start(TimeSpan timeout);
}

/// <summary>The real service control (the service control manager through <see cref="ServiceController"/>).</summary>
public sealed class WindowsEngineServiceControl : IEngineServiceControl
{
    public const string ServiceName = "DmsFreeze";

    public EngineServiceInfo Query()
    {
        try
        {
            using var service = new ServiceController(ServiceName);
            string status = service.Status switch
            {
                ServiceControllerStatus.Stopped => "stopped",
                ServiceControllerStatus.StartPending => "start_pending",
                ServiceControllerStatus.Running => "running",
                _ => "other",
            };
            string startType = service.StartType switch
            {
                ServiceStartMode.Automatic => "automatic",
                ServiceStartMode.Manual => "manual",
                ServiceStartMode.Disabled => "disabled",
                _ => "other",
            };
            return new EngineServiceInfo(true, status, startType);
        }
        catch (Exception ex) when (ex is InvalidOperationException or System.ComponentModel.Win32Exception)
        {
            // "Service not found" is an InvalidOperationException (the inner exception is the Win32 error 1060).
            return new EngineServiceInfo(false, "missing", "other");
        }
    }

    public string? Start(TimeSpan timeout)
    {
        try
        {
            using var service = new ServiceController(ServiceName);
            service.Start();
            service.WaitForStatus(ServiceControllerStatus.Running, timeout);
            return null;
        }
        catch (System.ServiceProcess.TimeoutException)
        {
            return $"the service did not report running within {(int)timeout.TotalSeconds} seconds";
        }
        catch (Exception ex) when (ex is InvalidOperationException or System.ComponentModel.Win32Exception)
        {
            return ex.InnerException?.Message ?? ex.Message;
        }
    }
}

/// <summary>Tunables of <see cref="EngineServiceStarter"/> (the defaults are the production values).</summary>
public sealed class EngineServiceStarterOptions
{
    /// <summary>The least time between two looks at the service (a look is cheap, but a check-in can come every few seconds).</summary>
    public TimeSpan LookInterval { get; init; } = TimeSpan.FromSeconds(20);

    /// <summary>How long the service must have been seen stopped before the agent starts it (an engine upgrade stops it for a moment on purpose).</summary>
    public TimeSpan StoppedGrace { get; init; } = TimeSpan.FromSeconds(90);

    /// <summary>How long a running service may have no pipe before the agent calls it a problem (the pipe opens after the engine's boot reconciliation).</summary>
    public TimeSpan RunningWithoutPipeGrace { get; init; } = TimeSpan.FromMinutes(3);

    /// <summary>The least time between two start attempts.</summary>
    public TimeSpan MinInterval { get; init; } = TimeSpan.FromMinutes(10);

    /// <summary>The most start attempts per agent run (the agent restarts with the PC, so this is per boot).</summary>
    public int MaxAttempts { get; init; } = 3;

    public TimeSpan StartTimeout { get; init; } = TimeSpan.FromSeconds(20);

    /// <summary>How long to wait for the pipe after a successful start.</summary>
    public TimeSpan PipeWait { get; init; } = TimeSpan.FromSeconds(15);

    public Func<DateTimeOffset> Clock { get; init; } = () => DateTimeOffset.UtcNow;

    public Func<TimeSpan, CancellationToken, Task> Delay { get; init; } = (time, token) => Task.Delay(time, token);

    public Func<bool> PipeExists { get; init; } = () => EnginePipe.Exists();
}

/// <summary>What the last look at a stopped engine led to.</summary>
/// <param name="At">When.</param>
/// <param name="Result"><c>started</c>, <c>started_pipe_missing</c>, <c>start_failed</c>, <c>not_installed</c>, <c>not_automatic</c>, <c>running_without_pipe</c> or <c>start_pending</c>.</param>
/// <param name="Detail">A short plain description (no secrets).</param>
/// <param name="Attempt">The number of the start attempt (0 when nothing was started).</param>
public sealed record EngineStartOutcome(DateTimeOffset At, string Result, string Detail, int Attempt)
{
    /// <summary>True when the engine was started by this attempt (whether or not the pipe is up yet).</summary>
    public bool Started => Result is "started" or "started_pipe_missing";
}

/// <summary>
/// Second line of defence for the engine's service. The Windows service control manager does not restart a service that timed out while starting
/// (its failure actions do not fire for that), so a PC could stay without its engine for a whole session. When the engine is installed with an automatic
/// start, the service is stopped and its pipe is missing, the agent starts it: at most once per <see cref="EngineServiceStarterOptions.MinInterval"/> and
/// <see cref="EngineServiceStarterOptions.MaxAttempts"/> times per run. It never stops, restarts or reconfigures the engine; a service that is manual or
/// disabled was set that way on purpose and is left alone.
/// </summary>
public sealed class EngineServiceStarter
{
    private static readonly TimeSpan ReportFor = TimeSpan.FromHours(1);

    private static int _suspensions;

    private readonly IEngineServiceControl _service;
    private readonly IProtectionLogger _log;
    private readonly EngineServiceStarterOptions _options;
    private readonly Action<string, string>? _securityEvent;
    private readonly object _gate = new();
    private DateTimeOffset? _lastLookAt;
    private DateTimeOffset? _lastAttemptAt;
    private DateTimeOffset? _stoppedSince;
    private DateTimeOffset? _runningWithoutPipeSince;
    private DateTimeOffset? _lastReportedAt;
    private int _attempts;
    private EngineStartOutcome? _last;

    public EngineServiceStarter(IEngineServiceControl service, IProtectionLogger? log = null, EngineServiceStarterOptions? options = null, Action<string, string>? securityEvent = null)
    {
        _service = service;
        _log = log ?? NullProtectionLogger.Instance;
        _options = options ?? new EngineServiceStarterOptions();
        _securityEvent = securityEvent;
    }

    /// <summary>
    /// Holds every starter back while the agent itself installs, upgrades or removes the engine (those scripts stop the service on purpose and may need longer
    /// than the grace period). Dispose the result when the script has finished.
    /// </summary>
    public static IDisposable Suspend()
    {
        Interlocked.Increment(ref _suspensions);
        return new Resume();
    }

    /// <summary>True while an engine install, upgrade or removal run by the agent is under way.</summary>
    public static bool IsSuspended => Volatile.Read(ref _suspensions) > 0;

    private sealed class Resume : IDisposable
    {
        private int _done;

        public void Dispose()
        {
            if (Interlocked.Exchange(ref _done, 1) == 0)
            {
                Interlocked.Decrement(ref _suspensions);
            }
        }
    }

    /// <summary>The outcome of the last look that did something or found something worth reporting; <c>null</c> when the pipe was always there.</summary>
    public EngineStartOutcome? LastOutcome
    {
        get
        {
            lock (_gate)
            {
                return _last;
            }
        }
    }

    /// <summary>
    /// Does nothing when the pipe exists. Otherwise (and at most once per interval) looks at the service and starts it when that is safe.
    /// Returns the outcome of this call, or <c>null</c> when nothing was done (pipe present, too soon, or no attempts left).
    /// </summary>
    public async Task<EngineStartOutcome?> EnsureRunningAsync(CancellationToken cancellationToken)
    {
        if (IsSuspended)
        {
            lock (_gate)
            {
                _stoppedSince = null; // the stop is the script's doing: the grace period starts again when it is over
                _runningWithoutPipeSince = null;
                _lastLookAt = null;
            }

            return null;
        }

        if (SafePipeExists())
        {
            lock (_gate)
            {
                _stoppedSince = null;
                _runningWithoutPipeSince = null;
                if (_last is not null && _last.Result != "started")
                {
                    _last = null; // resolved: the engine is reachable again (a start the agent made stays reported for its hour)
                }
            }

            return null;
        }

        DateTimeOffset now = _options.Clock();
        lock (_gate)
        {
            if (_lastLookAt is { } look && now - look < _options.LookInterval)
            {
                return null;
            }

            _lastLookAt = now;
        }

        EngineServiceInfo info = await Task.Run(() => SafeQuery(), cancellationToken).ConfigureAwait(false);
        if (!info.Exists)
        {
            return Remember(now, "not_installed", "the DmsFreeze service is not installed", 0, report: false);
        }

        if (info.StartType != "automatic")
        {
            return Remember(now, "not_automatic", $"the DmsFreeze service is stopped and its start type is {info.StartType}: left alone", 0, report: false);
        }

        if (info.Status != "stopped")
        {
            lock (_gate)
            {
                _stoppedSince = null;
            }

            if (info.Status != "running")
            {
                return Remember(now, "start_pending", $"the DmsFreeze service is {info.Status}: not touched", 0, report: false);
            }

            // At every normal boot the engine runs for a while before its pipe opens (the pipe opens after the boot reconciliation): only a pipe that stays
            // missing for several minutes is a finding.
            lock (_gate)
            {
                _runningWithoutPipeSince ??= now;
                if (now - _runningWithoutPipeSince.Value < _options.RunningWithoutPipeGrace)
                {
                    return null;
                }
            }

            return Remember(now, "running_without_pipe", "the DmsFreeze service has been running for more than "
                + (int)_options.RunningWithoutPipeGrace.TotalMinutes + " minutes but its pipe is missing", 0, report: true);
        }

        int attempt;
        lock (_gate)
        {
            // An engine upgrade or uninstall stops the service for a short while on purpose: only a service that STAYS stopped is started.
            _stoppedSince ??= now;
            if (now - _stoppedSince.Value < _options.StoppedGrace
                || _attempts >= _options.MaxAttempts
                || (_lastAttemptAt is { } lastAttempt && now - lastAttempt < _options.MinInterval))
            {
                return null;
            }

            _attempts++;
            attempt = _attempts;
            _lastAttemptAt = now;
        }

        _log.Warning($"The DMS Freeze engine service is installed (automatic) but stopped and its pipe is missing; starting it (attempt {attempt} of {_options.MaxAttempts}).");
        string? error = await Task.Run(() => SafeStart(), cancellationToken).ConfigureAwait(false);
        if (error is not null)
        {
            return Remember(now, "start_failed", "the DmsFreeze service could not be started: " + error, attempt, report: true);
        }

        DateTimeOffset deadline = _options.Clock() + _options.PipeWait;
        while (!SafePipeExists() && _options.Clock() < deadline)
        {
            await _options.Delay(TimeSpan.FromSeconds(1), cancellationToken).ConfigureAwait(false);
        }

        return SafePipeExists()
            ? Remember(now, "started", "the DmsFreeze service was stopped; the agent started it and its pipe is up", attempt, report: true)
            : Remember(now, "started_pipe_missing", "the agent started the DmsFreeze service but its pipe is not up yet", attempt, report: true);
    }

    /// <summary>Adds the last outcome to a protection report as a <c>engine_service_start</c> entry of <c>errors[]</c> (replacing an older one).</summary>
    public void AddTo(ProtectionReport report)
    {
        EngineStartOutcome? outcome = LastOutcome;
        report.Errors.RemoveAll(e => e.Code == "engine_service_start");
        bool worthReporting = outcome is { Result: "started" or "started_pipe_missing" or "start_failed" or "running_without_pipe" }
            && _options.Clock() - outcome.At < ReportFor;
        if (!worthReporting)
        {
            return;
        }

        report.Errors.Add(new ReportError
        {
            Code = "engine_service_start",
            Message = $"{outcome!.Detail} ({outcome.At:u}, result {outcome.Result}, attempt {outcome.Attempt})",
            Severity = outcome!.Result == "started" ? EventSeverity.Info : EventSeverity.Warning,
        });
    }

    private EngineStartOutcome Remember(DateTimeOffset at, string result, string detail, int attempt, bool report)
    {
        var outcome = new EngineStartOutcome(at, result, detail, attempt);
        bool announce;
        lock (_gate)
        {
            announce = report && (_last?.Result != result || _lastReportedAt is not { } reported || at - reported >= _options.MinInterval);
            _last = outcome;
            if (announce)
            {
                _lastReportedAt = at;
            }
        }

        if (announce)
        {
            _log.Warning("Engine service check: " + detail);
            try
            {
                _securityEvent?.Invoke("engine_service_start", $"{result}: {detail}");
            }
            catch (Exception)
            {
                // The security event log must never break the report.
            }
        }

        return outcome;
    }

    private bool SafePipeExists()
    {
        try
        {
            return _options.PipeExists();
        }
        catch (Exception)
        {
            return true; // cannot tell: do nothing
        }
    }

    private EngineServiceInfo SafeQuery()
    {
        try
        {
            return _service.Query();
        }
        catch (Exception ex)
        {
            _log.Warning("The engine service could not be queried.", ex);
            return new EngineServiceInfo(false, "unknown", "other");
        }
    }

    private string? SafeStart()
    {
        try
        {
            return _service.Start(_options.StartTimeout);
        }
        catch (Exception ex)
        {
            return ex.Message;
        }
    }
}

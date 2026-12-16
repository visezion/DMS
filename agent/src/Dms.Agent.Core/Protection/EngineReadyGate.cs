using Dms.Agent.Core.Protection.Platform;
using Dms.Freeze.Core.Platform;

namespace Dms.Agent.Core.Protection;

/// <summary>How the agent's start-up wait for the engine ended.</summary>
/// <param name="Result"><c>no_engine</c>, <c>not_automatic</c>, <c>engine_stopped</c>, <c>ready</c>, <c>stopped_while_waiting</c> or <c>timed_out</c>.</param>
public sealed record EngineReadyOutcome(DateTimeOffset At, string Result, TimeSpan Waited, string Detail)
{
    /// <summary>True when the agent went on without the engine being ready (it must say so in its next protection report).</summary>
    public bool Problem => Result is "timed_out" or "stopped_while_waiting";
}

/// <summary>Tunables of <see cref="EngineReadyGate"/> (the defaults are the production values).</summary>
public sealed class EngineReadyGateOptions
{
    /// <summary>The longest wait. Then the agent goes on, logs a warning and reports it.</summary>
    public TimeSpan Timeout { get; init; } = TimeSpan.FromSeconds(120);

    public TimeSpan PollInterval { get; init; } = TimeSpan.FromSeconds(1);

    public Func<DateTimeOffset> Clock { get; init; } = () => DateTimeOffset.UtcNow;

    public Func<TimeSpan, CancellationToken, Task> Delay { get; init; } = (time, token) => Task.Delay(time, token);

    /// <summary>The engine says it is ready: its start-up signal is set, or its pipe answers.</summary>
    public Func<bool> EngineReady { get; init; } = () => EngineReadySignal.IsSet() || EnginePipe.Exists();
}

/// <summary>
/// The engine's service reports "started" before it has attached its state space and switched the state junctions (it must, or the service manager
/// times it out). The agent's state directory can be one of those junctions, so the agent waits for the engine before it opens or creates anything under it.
/// It waits only when the engine's service exists, starts automatically and is not stopped; never longer than <see cref="EngineReadyGateOptions.Timeout"/>.
/// </summary>
public sealed class EngineReadyGate
{
    private static EngineReadyOutcome? _last;

    private readonly IEngineServiceControl _service;
    private readonly Action<string>? _warn;
    private readonly EngineReadyGateOptions _options;

    public EngineReadyGate(IEngineServiceControl service, Action<string>? warn = null, EngineReadyGateOptions? options = null)
    {
        _service = service;
        _warn = warn;
        _options = options ?? new EngineReadyGateOptions();
    }

    /// <summary>The outcome of this run's wait (the protection report reads it); <c>null</c> before the wait ran.</summary>
    public static EngineReadyOutcome? Last
    {
        get => Volatile.Read(ref _last);
        private set => Volatile.Write(ref _last, value);
    }

    public async Task<EngineReadyOutcome> WaitAsync(CancellationToken cancellationToken)
    {
        DateTimeOffset start = _options.Clock();
        EngineReadyOutcome outcome = await RunAsync(start, cancellationToken).ConfigureAwait(false);
        Last = outcome;
        if (outcome.Problem)
        {
            _warn?.Invoke(outcome.Detail);
        }

        return outcome;
    }

    private async Task<EngineReadyOutcome> RunAsync(DateTimeOffset start, CancellationToken cancellationToken)
    {
        EngineServiceInfo info = Query();
        if (!info.Exists)
        {
            return Done(start, "no_engine", "the DmsFreeze service is not installed: nothing to wait for");
        }

        if (info.StartType != "automatic")
        {
            return Done(start, "not_automatic", $"the DmsFreeze service start type is {info.StartType}: nothing to wait for");
        }

        if (info.Status == "stopped")
        {
            return Done(start, "engine_stopped", "the DmsFreeze service is stopped: nothing to wait for");
        }

        while (true)
        {
            if (SafeReady())
            {
                return Done(start, "ready", "the engine was ready");
            }

            if (_options.Clock() - start >= _options.Timeout)
            {
                return Done(start, "timed_out", $"the DMS Freeze engine was not ready after {(int)_options.Timeout.TotalSeconds} seconds; the agent went on without it");
            }

            await _options.Delay(_options.PollInterval, cancellationToken).ConfigureAwait(false);
            if (Query() is { Exists: true, Status: "stopped" })
            {
                return Done(start, "stopped_while_waiting", "the DMS Freeze engine service stopped while the agent waited for it; the agent went on without it");
            }
        }
    }

    private EngineReadyOutcome Done(DateTimeOffset start, string result, string detail) => new(_options.Clock(), result, _options.Clock() - start, detail);

    private bool SafeReady()
    {
        try
        {
            return _options.EngineReady();
        }
        catch (Exception)
        {
            return true; // cannot tell: do not hold the agent back
        }
    }

    private EngineServiceInfo Query()
    {
        try
        {
            return _service.Query();
        }
        catch (Exception)
        {
            return new EngineServiceInfo(false, "unknown", "other");
        }
    }
}

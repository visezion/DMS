using System.Text.Json;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Models;
using Dms.Agent.Core.Protection.Platform;

namespace Dms.Agent.Core.Protection;

/// <summary>Produces protection reports. The production source is <see cref="ProtectionReportCollector"/>: the engine first, the read-only probe as fallback.</summary>
public interface IProtectionReportSource
{
    Task<ProtectionReport> CollectAsync(ReportCollectionOptions options, CancellationToken cancellationToken);
}

/// <summary><see cref="IProtectionReportSource"/> over the engine SDK's <see cref="ProtectionReportCollector"/>.</summary>
public sealed class FreezeProtectionReportSource(ProtectionReportCollector collector) : IProtectionReportSource
{
    public Task<ProtectionReport> CollectAsync(ReportCollectionOptions options, CancellationToken cancellationToken) =>
        collector.CollectAsync(options, cancellationToken);
}

/// <summary>Tunables of <see cref="ProtectionReportService"/> (the defaults are the production values).</summary>
public sealed class ProtectionReportServiceOptions
{
    /// <summary>How long a probe-sourced report is reused (the CIM based probe takes seconds). Engine reports are never cached.</summary>
    public TimeSpan ProbeCacheDuration { get; init; } = TimeSpan.FromMinutes(5);

    /// <summary>Upper bound for one collection, so that a hung engine or probe cannot stall a check-in indefinitely.</summary>
    public TimeSpan CollectionBudget { get; init; } = TimeSpan.FromSeconds(75);

    public int MaxEvents { get; init; } = 100;

    public Func<DateTimeOffset> Clock { get; init; } = () => DateTimeOffset.UtcNow;

    /// <summary>Whether the engine's named pipe exists. A missing pipe means the cached probe report is still the best answer.</summary>
    public Func<bool> EnginePipeExists { get; init; } = () => EnginePipe.Exists();
}

/// <summary>
/// The agent's view of protection: builds the <c>protection</c> object of check-ins and job results, caches what is expensive to
/// collect, hands out decision-sized snapshots and forwards the server's acknowledgements to the engine.
/// <para>
/// Secrets: the engine's recovery key is only ever part of a report on its way to the server. It is never logged, never written to a
/// file and never kept: probe reports (the only ones cached) have it removed, engine reports are not cached at all, and the snapshot
/// that is kept has no field for it.
/// </para>
/// </summary>
public sealed class ProtectionReportService : IProtectionReporter, IProtectionStateSource
{
    private readonly Dms.Freeze.Client.IFreezeEngineClient _engine;
    private readonly IProtectionReportSource _source;
    private readonly IProtectionLogger _log;
    private readonly ProtectionReportServiceOptions _options;
    private readonly SemaphoreSlim _collectLock = new(1, 1);
    private readonly object _gate = new();
    private ProtectionReport? _probeCache;
    private DateTimeOffset _probeCachedAt;
    private ProtectionSnapshot? _snapshot;
    private IReadOnlyList<string>? _durablePaths;
    private DateTimeOffset? _probeFailedAt;
    private static readonly TimeSpan ProbeFailureBackoff = TimeSpan.FromMinutes(1);

    /// <summary>The <c>native_install</c> object of a running or just finished native install (agent job <c>protection_native_install</c>); <c>null</c> = nothing to report.</summary>
    public Func<System.Text.Json.Nodes.JsonObject?>? NativeInstallReport { get; set; }

    /// <summary>Starts the engine's service when it is installed (automatic) but stopped and its pipe is missing (bounded; never stops or reconfigures it). <c>null</c> = off.</summary>
    public EngineServiceStarter? EngineStarter { get; set; }

    /// <summary>How the agent's start-up wait for the engine ended. Default: the run's <see cref="EngineReadyGate.Last"/>.</summary>
    public Func<EngineReadyOutcome?> EngineReady { get; set; } = () => EngineReadyGate.Last;

    /// <summary>The agent's own <c>native_install_progress</c> events (the engine does not run the install, so they do not come from its event log).</summary>
    public Func<IReadOnlyList<Native.NativeProgressEvent>>? NativeInstallEvents { get; set; }

    /// <summary>Told which agent-made event ids the server acknowledged (they must not be sent to the engine).</summary>
    public Action<IEnumerable<string>>? NativeInstallEventsAcknowledged { get; set; }

    /// <summary>Whether an event id was made by the agent (not by the engine); such acknowledgements are not forwarded to the engine.</summary>
    public Func<string, bool>? IsAgentEventId { get; set; }

    public ProtectionReportService(
        Dms.Freeze.Client.IFreezeEngineClient engine,
        IProtectionReportSource source,
        IProtectionLogger? log = null,
        ProtectionReportServiceOptions? options = null)
    {
        _engine = engine;
        _source = source;
        _log = log ?? NullProtectionLogger.Instance;
        _options = options ?? new ProtectionReportServiceOptions();
    }

    /// <summary>
    /// Collects a full report (recovery key and events included). Returns <c>null</c> when the collection failed unexpectedly.
    /// While the engine's pipe does not exist, a probe report younger than <see cref="ProtectionReportServiceOptions.ProbeCacheDuration"/> is reused.
    /// </summary>
    public async Task<ProtectionReport?> TryCollectAsync(CancellationToken cancellationToken, bool forceFresh = false)
    {
        await _collectLock.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            await TryStartEngineAsync(cancellationToken).ConfigureAwait(false);

            // A cached probe report is a good answer while the engine's pipe is absent, but not for a caller that has just changed something
            // (an installer or an uninstaller ran): it asks for a fresh one.
            ProtectionReport? cached = forceFresh ? null : GetFreshProbeReport();
            if (cached is not null && !SafePipeExists())
            {
                DecorateReport(cached);
                return cached;
            }

            // A probe that failed is not run again at every check-in: wait a minute (the engine, when it is there, is asked every time).
            if (!forceFresh && _probeFailedAt is { } failedAt && _options.Clock() - failedAt < ProbeFailureBackoff && !SafePipeExists())
            {
                return null;
            }

            using var budget = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
            budget.CancelAfter(_options.CollectionBudget);
            ProtectionReport report;
            try
            {
                report = await _source.CollectAsync(
                    new ReportCollectionOptions
                    {
                        IncludeRecoveryKey = true,
                        IncludeEvents = true,
                        MaxEvents = _options.MaxEvents,
                    },
                    budget.Token).ConfigureAwait(false);
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch (OperationCanceledException)
            {
                _log.Warning("Collecting the protection report exceeded its time budget.");
                RememberFailure();
                return null;
            }
            catch (Exception ex)
            {
                _log.Warning("Collecting the protection report failed.", ex);
                RememberFailure();
                return null;
            }

            lock (_gate)
            {
                _probeFailedAt = null;
            }

            DecorateReport(report);
            Remember(report);
            return report;
        }
        finally
        {
            _collectLock.Release();
        }
    }

    /// <inheritdoc/>
    public async Task<JsonElement?> CollectForCheckinAsync(CancellationToken cancellationToken)
    {
        ProtectionReport? report = await TryCollectAsync(cancellationToken).ConfigureAwait(false);
        return ToJson(report);
    }

    /// <summary>The report as JSON for a job result, or a minimal "unknown" report when nothing could be collected.</summary>
    public async Task<JsonElement> CollectJsonAsync(CancellationToken cancellationToken)
    {
        ProtectionReport? report = await TryCollectAsync(cancellationToken).ConfigureAwait(false);
        return ToJson(report);
    }

    /// <summary>
    /// Adds <c>protection</c> (the post-operation report) to a job result. Collection problems are logged, never raised: a result
    /// without a report is better than a lost result.
    /// </summary>
    public async Task AttachAsync(IDictionary<string, object?> result, CancellationToken cancellationToken)
    {
        try
        {
            result["protection"] = await CollectJsonAsync(cancellationToken).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            _log.Warning("The protection report could not be attached to a job result.", ex);
        }
    }

    /// <inheritdoc/>
    public async Task<ProtectionSnapshot> GetSnapshotAsync(TimeSpan maxAge, CancellationToken cancellationToken)
    {
        DateTimeOffset now = _options.Clock();
        lock (_gate)
        {
            if (_snapshot is not null)
            {
                // A probe is slow and cached for minutes; do not run it again just because a caller wants a fresh engine state.
                TimeSpan allowed = _snapshot.Source == ReportSource.AgentProbe && !_snapshot.EngineReachable
                    ? (maxAge > _options.ProbeCacheDuration ? maxAge : _options.ProbeCacheDuration)
                    : maxAge;
                if (now - _snapshot.CapturedAt < allowed)
                {
                    return _snapshot; // a maxAge of zero therefore always refreshes
                }
            }
        }

        ProtectionReport? report = await TryCollectAsync(cancellationToken, forceFresh: maxAge == TimeSpan.Zero).ConfigureAwait(false);
        if (report is not null)
        {
            lock (_gate)
            {
                return _snapshot!;
            }
        }

        return new ProtectionSnapshot(
            EffectiveState.Unknown, ReportSource.AgentProbe, false, false, null, false, null, null, false, _options.Clock());
    }

    /// <inheritdoc/>
    public async Task AcknowledgeAsync(ProtectionAckDto? acknowledgement, CancellationToken cancellationToken)
    {
        if (acknowledgement is null)
        {
            return;
        }

        if (!string.IsNullOrWhiteSpace(acknowledgement.RecoveryKeyId))
        {
            try
            {
                await _engine.AckRecoveryKeyAsync(acknowledgement.RecoveryKeyId, cancellationToken).ConfigureAwait(false);
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch (Exception ex)
            {
                // The engine keeps the key and sends it again; the server stores it idempotently.
                _log.Warning($"The recovery key acknowledgement ({acknowledgement.RecoveryKeyId}) was not accepted by the engine.", ex);
            }
        }

        string[] allIds = (acknowledgement.EventIds ?? [])
            .Where(id => !string.IsNullOrWhiteSpace(id))
            .Distinct(StringComparer.Ordinal)
            .ToArray();
        string[] agentIds = allIds.Where(id => IsAgentEventId?.Invoke(id) == true).ToArray();
        if (agentIds.Length > 0)
        {
            NativeInstallEventsAcknowledged?.Invoke(agentIds);
        }

        string[] eventIds = allIds.Except(agentIds).ToArray();
        for (int offset = 0; offset < eventIds.Length; offset += 1000)
        {
            string[] chunk = eventIds.Skip(offset).Take(1000).ToArray();
            try
            {
                await _engine.AckEventsAsync(chunk, cancellationToken).ConfigureAwait(false);
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch (Exception ex)
            {
                _log.Warning($"The acknowledgement of {chunk.Length} engine event(s) was not accepted by the engine.", ex);
                break;
            }
        }
    }

    /// <summary>The report as JSON; a minimal "unknown" report (only keys that are known to be true) when there is none.</summary>
    public JsonElement ToJson(ProtectionReport? report)
    {
        if (report is not null)
        {
            try
            {
                return WithNativeInstall(ProtectionJson.ToElement(report));
            }
            catch (Exception ex) when (ex is JsonException or NotSupportedException)
            {
                _log.Warning("The protection report could not be serialized.", ex);
            }
        }

        // The server only applies keys that are present, so this says "I cannot tell" without erasing what it knows about the device.
        return JsonSerializer.SerializeToElement(new Dictionary<string, object?>
        {
            ["schema"] = ProtectionReport.SchemaId,
            ["collected_at"] = Dms.Freeze.Core.FreezeJson.FormatTimestamp(_options.Clock()),
            ["source"] = "agent_probe",
            ["effective_state"] = "unknown",
            ["errors"] = new object[]
            {
                new Dictionary<string, object?>
                {
                    ["code"] = "internal_error",
                    ["message"] = "The protection state could not be collected on this check-in.",
                    ["severity"] = "warning",
                },
            },
        });
    }

    /// <summary>Adds <c>native_install</c> and the agent's <c>native_install_progress</c> events to a report (additive keys; nothing else changes).</summary>
    private JsonElement WithNativeInstall(JsonElement element)
    {
        try
        {
            System.Text.Json.Nodes.JsonObject? native = NativeInstallReport?.Invoke();
            IReadOnlyList<Native.NativeProgressEvent> events = NativeInstallEvents?.Invoke() ?? [];
            if ((native is null && events.Count == 0) || element.ValueKind != JsonValueKind.Object)
            {
                return element;
            }

            if (System.Text.Json.Nodes.JsonNode.Parse(element.GetRawText()) is not System.Text.Json.Nodes.JsonObject root)
            {
                return element;
            }

            if (native is not null)
            {
                root["native_install"] = native;
            }

            if (events.Count > 0)
            {
                var array = root["events"] as System.Text.Json.Nodes.JsonArray ?? new System.Text.Json.Nodes.JsonArray();
                foreach (Native.NativeProgressEvent e in events)
                {
                    var details = new System.Text.Json.Nodes.JsonObject { ["phase"] = e.Phase, ["percent"] = e.Percent };
                    if (e.Message is not null)
                    {
                        details["message"] = e.Message;
                    }

                    array.Add(new System.Text.Json.Nodes.JsonObject
                    {
                        ["id"] = e.Id,
                        ["type"] = "native_install_progress",
                        ["severity"] = e.Severity,
                        ["occurred_at"] = Dms.Freeze.Core.FreezeJson.FormatTimestamp(e.At),
                        ["details"] = details,
                    });
                }

                root["events"] = array;
            }

            return JsonSerializer.SerializeToElement(root);
        }
        catch (Exception ex) when (ex is JsonException or InvalidOperationException)
        {
            _log.Warning("The native install progress could not be added to the report.", ex);
            return element;
        }
    }

    private ProtectionReport? GetFreshProbeReport()
    {
        lock (_gate)
        {
            if (_probeCache is not null && _options.Clock() - _probeCachedAt < _options.ProbeCacheDuration)
            {
                return _probeCache;
            }

            return null;
        }
    }

    private void RememberFailure()
    {
        lock (_gate)
        {
            _probeFailedAt = _options.Clock();
        }
    }

    /// <summary>Adds the agent's own findings about the engine's service (the start it did, the start-up wait that timed out) to a report.</summary>
    private void DecorateReport(ProtectionReport report)
    {
        EngineStarter?.AddTo(report);
        report.Errors.RemoveAll(e => e.Code == "engine_not_ready_at_agent_start");
        EngineReadyOutcome? gate = EngineReady();
        if (gate is { Problem: true } && _options.Clock() - gate.At < TimeSpan.FromHours(1))
        {
            report.Errors.Add(new ReportError { Code = "engine_not_ready_at_agent_start", Message = gate.Detail, Severity = EventSeverity.Warning });
        }
    }

    private async Task TryStartEngineAsync(CancellationToken cancellationToken)
    {
        if (EngineStarter is null)
        {
            return;
        }

        try
        {
            await EngineStarter.EnsureRunningAsync(cancellationToken).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            _log.Warning("Checking the engine service failed.", ex);
        }
    }

    private bool SafePipeExists()
    {
        try
        {
            return _options.EnginePipeExists();
        }
        catch (Exception)
        {
            return true;
        }
    }

    /// <summary>
    /// The engine's <c>exclusions.durable_paths_current</c> from the latest report that was collected; <c>null</c> when the latest report was
    /// the agent's own probe, came from an engine that does not report it, or there is none yet (unknown is never treated as durable).
    /// </summary>
    public IReadOnlyList<string>? DurablePathsCurrent
    {
        get
        {
            lock (_gate)
            {
                return _durablePaths;
            }
        }
    }

    private void Remember(ProtectionReport report)
    {
        DateTimeOffset now = _options.Clock();
        lock (_gate)
        {
            _durablePaths = report.Source == ReportSource.AgentProbe ? null : report.Exclusions?.DurablePathsCurrent?.ToArray();
            _snapshot = ProtectionSnapshot.From(report, now);
            if (report.Source == ReportSource.AgentProbe)
            {
                // The probe never has a recovery key; make sure a cached report cannot hold one.
                report.RecoveryKey = null;
                _probeCache = report;
                _probeCachedAt = now;
            }
            else
            {
                _probeCache = null;
            }
        }
    }
}

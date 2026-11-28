using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Reporting;

namespace Dms.Freeze.Client;

/// <summary>What <see cref="ProtectionReportCollector"/> asks for.</summary>
public sealed class ReportCollectionOptions
{
    /// <summary>
    /// Ask the engine to include the recovery key (only until the server acknowledges it). The DMS agent runs as SYSTEM and sets this;
    /// an interactive administrator would additionally need the local password.
    /// </summary>
    public bool IncludeRecoveryKey { get; init; } = true;

    /// <summary>Include undelivered events (at most <see cref="MaxEvents"/>).</summary>
    public bool IncludeEvents { get; init; } = true;

    /// <summary>Largest number of events to include (the engine caps it at 100).</summary>
    public int MaxEvents { get; init; } = 100;

    /// <summary>Overall time budget of the read-only probe used when the engine is unreachable.</summary>
    public TimeSpan ProbeTimeout { get; init; } = TimeSpan.FromSeconds(30);
}

/// <summary>
/// Produces the protection report for a check-in: the engine's report when the engine answers (<c>source: engine</c>), otherwise
/// the read-only probe's (<c>source: agent_probe</c>) with a <c>engine_unavailable</c> (or the engine's own) error attached when the
/// engine is installed but could not be used. The probe never changes anything and reports <c>unknown</c>, never "unprotected",
/// whatever it cannot determine. A failed call never throws from here: the agent always gets a report to send.
/// </summary>
public sealed class ProtectionReportCollector
{
    private readonly IFreezeEngineClient _client;
    private readonly ProtectionProbe _probe;

    /// <summary>Creates a collector with explicit parts (tests substitute a fake client and a probe over fake services).</summary>
    public ProtectionReportCollector(IFreezeEngineClient client, ProtectionProbe probe)
    {
        _client = client;
        _probe = probe;
    }

    /// <summary>The production collector: the engine over its pipe, the real read-only probe as fallback.</summary>
    public static ProtectionReportCollector CreateDefault(FreezeClientOptions? options = null) =>
        new(new FreezeEngineClient(options), ProtectionProbe.CreateDefault());

    /// <summary>Collects the report: from the engine when it answers, otherwise from the read-only probe.</summary>
    /// <param name="options">What to ask for; <c>null</c> uses the agent defaults (recovery key and events included).</param>
    /// <param name="cancellationToken">Cancels the collection (throws <see cref="OperationCanceledException"/>).</param>
    public async Task<ProtectionReport> CollectAsync(ReportCollectionOptions? options = null, CancellationToken cancellationToken = default)
    {
        options ??= new ReportCollectionOptions();
        FreezeClientException failure;
        try
        {
            return await _client.GetStatusAsync(
                new StatusRequest
                {
                    IncludeRecoveryKey = options.IncludeRecoveryKey,
                    IncludeEvents = options.IncludeEvents,
                    MaxEvents = options.MaxEvents,
                },
                cancellationToken).ConfigureAwait(false);
        }
        catch (FreezeClientException ex)
        {
            failure = ex;
        }

        ProtectionReport report = await _probe.CollectAsync(new ProbeOptions { Timeout = options.ProbeTimeout }, cancellationToken).ConfigureAwait(false);

        // Worth reporting only when there is an engine that should have answered.
        if (report.Engine.Installed)
        {
            report.Errors.Add(new ReportError
            {
                Code = failure is FreezeEngineUnavailableException or FreezeNotElevatedException or FreezeProtocolException ? ErrorCodes.EngineUnavailable : failure.Code,
                Message = $"The protection engine is installed but could not be used: {failure.Message}",
                Severity = EventSeverity.Warning,
            });
        }

        return report;
    }
}

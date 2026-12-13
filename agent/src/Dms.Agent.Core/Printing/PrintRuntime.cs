using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;

namespace Dms.Agent.Core.Printing;

public sealed record PrintBootResult(bool Applied, string Reason, PrintSyncOutcome? Outcome);

/// <summary>
/// Owns the printing parts of the agent and re-applies the stored signed desired state at service start (frozen PCs lose printers at every
/// restart). A stored state that is missing, unsigned, tampered, for another device or older than the maximum age changes nothing.
/// </summary>
public sealed class PrintRuntime
{
    private readonly PrintLedger _ledger;
    private readonly CommandEnvelopeVerifier? _verifier;
    private readonly Func<string?> _deviceId;
    private readonly Func<DateTimeOffset> _clock;
    private readonly TimeSpan _maxAge;
    private int _started;

    public PrintRuntime(PrintReconciler reconciler, PrintLedger ledger, CommandEnvelopeVerifier? verifier = null, Func<string?>? deviceId = null, Func<DateTimeOffset>? clock = null, TimeSpan? maxAge = null)
    {
        Reconciler = reconciler;
        _ledger = ledger;
        _verifier = verifier;
        _deviceId = deviceId ?? SignedStateFile.ResolveEnrolledDeviceId;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _maxAge = maxAge ?? DefaultMaxAge();
    }

    public PrintReconciler Reconciler { get; }

    public PrintLedger Ledger => _ledger;

    /// <summary>The production wiring: real platform, the agent's state folder (hardened to SYSTEM and administrators).</summary>
    public static PrintRuntime CreateDefault(string agentStateDirectory, Action<string>? harden)
    {
        var ledger = new PrintLedger(Path.Combine(agentStateDirectory, "printing"), harden);
        var platform = new SystemPrintPlatform();
        var defaultPrinter = new DefaultPrinterTask(platform, ledger, DefaultPrinterTask.DefaultDirectory(), DefaultPrinterTask.SecureDirectory);
        var reconciler = new PrintReconciler(platform, ledger, new SystemWppState(), new PaperCutClientConfigurator(new SystemPaperCutHost(), ledger), defaultPrinter);
        return new PrintRuntime(reconciler, ledger);
    }

    /// <summary>Starts the boot-time re-apply once per process, in the background (it never blocks a check-in).</summary>
    public void Start(CancellationToken lifetime)
    {
        if (Interlocked.Exchange(ref _started, 1) == 1 || !_ledger.HasDesired())
        {
            return;
        }

        _ = Task.Run(async () =>
        {
            try
            {
                await RunOnceAsync(lifetime).ConfigureAwait(false);
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                // Best effort: the next print_sync applies the state again.
            }
        }, CancellationToken.None);
    }

    public async Task<PrintBootResult> RunOnceAsync(CancellationToken ct)
    {
        if (!_ledger.HasDesired())
        {
            return new PrintBootResult(false, "no_state", null);
        }

        CommandEnvelopeVerifier verifier = _verifier ?? NewTrustedVerifier();
        string failure = string.Empty;
        PrintSyncOutcome? outcome = await Reconciler.ReconcileExclusiveAsync(() =>
        {
            // Read and verify inside the reconciler gate: a print_sync that ran meanwhile has already replaced the stored state.
            SignedStateReadResult read = _ledger.ReadDesired(verifier, _deviceId() ?? string.Empty, _maxAge, _clock());
            if (!read.Ok || read.Command is null)
            {
                failure = read.ErrorCode ?? "invalid_state";
                return null;
            }

            if (!string.Equals(read.Command.Envelope.Type, PrintSyncHandler.Type, StringComparison.Ordinal))
            {
                failure = "wrong_type";
                return null;
            }

            try
            {
                return PrintPayload.Parse(PayloadReader.From(read.Command.Envelope));
            }
            catch (PayloadException)
            {
                failure = "invalid_payload";
                return null;
            }
        }, ct).ConfigureAwait(false);

        return outcome is null ? new PrintBootResult(false, failure, null) : new PrintBootResult(true, "applied", outcome);
    }

    private static CommandEnvelopeVerifier NewTrustedVerifier()
    {
        var verifier = new CommandEnvelopeVerifier(new ReplayProtector());
        verifier.UpdateKeys(SignedStateFile.TrustedCommandKeys());
        return verifier;
    }

    private static TimeSpan DefaultMaxAge()
    {
        // The 15 minute command TTL covers delivery only; stored printer state stays valid this long after issue.
        if (double.TryParse(Environment.GetEnvironmentVariable("DMS_PRINT_STATE_MAX_AGE_HOURS"), out double hours) && hours >= 1)
        {
            return TimeSpan.FromHours(Math.Min(hours, 24 * 365));
        }

        return TimeSpan.FromDays(30);
    }
}
